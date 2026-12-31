<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use function array_key_exists;
use function array_values;
use function in_array;
use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Support\FieldValues;
use ON\Data\ORM\Support\ReturningFields;
use ON\Data\ORM\Support\WhereArguments;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\FieldRef;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Tag\TagSet;
use RuntimeException;
use function sprintf;
use UnitEnum;

/**
 * 3/5 — Command
 *
 * Physical storage action (INSERT, UPDATE, or DELETE) on a Record or CollectionInterface.
 * Directly uses ON\Database\Query\Condition\ConditionList with tags, metadata, and native operations.
 *
 * Guarantees at freeze():
 * - Rejects conditions targeting a foreign collection (even if injected into ConditionList).
 * - Preserves mandatory restrictions (ConditionTag::POLICY and structural owner anchor):
 *   removing them via removeByTag()/removeWhere() fails at freeze().
 * - Tags organize; they never prove scope by themselves: collective Update/Delete requires an
 *   explicit original ChangeSet filter (still present), a derived structural anchor, or all().
 * - Isolates the frozen ConditionList even if the caller retained an earlier reference.
 */
final class Command
{
	public readonly FieldValues $values;
	public readonly ReturningFields $returning;

	private ConditionList $conditions;
	private ExpectedAffectedRows $expectedRows;
	private bool $allowAll = false;
	private bool $frozen = false;

	/** @var list<ConditionInterface> Explicit user conditions inherited from the ChangeSet. */
	private array $explicitUserConditions = [];

	/** @var list<ConditionInterface> Mandatory restrictions (policies and structural owner anchor) that cannot be removed. */
	private array $mandatoryConditions = [];

	/** @var list<ConditionInterface> Structural anchors on derived commands (e.g. post_id = owner). */
	private array $structuralAnchorConditions = [];

	/** @var list<Command> Commands that must execute before this one (deduplicated by identity). */
	private array $after = [];

	/** @var list<ChangeSet|RelationLink|RelationReplace> */
	private array $realizes = [];

	/** @var list<ChangeSet|RelationLink> */
	private array $observes = [];

	/** @var list<string> Logical endpoints of a requested membership. */
	private array $endpoints = [];

	/** @var list<array{0: string, 1: mixed}> Shared-column value agreements (validated after resolving ValueRefs). */
	private array $agreements = [];

	/** @var array<string, mixed> User/Inferred fields preserved for authorization. */
	private array $authorizedValues = [];

	public readonly ChangeOperation $logicalOperation;
	public readonly ?UnitEnum $permission;

	private function __construct(
		public readonly ChangeOperation $kind,
		public readonly Record|CollectionInterface $target,
		public readonly ChangeSet $source,
		?ChangeOperation $logicalOperation = null,
		?UnitEnum $permission = null,
	) {
		$this->logicalOperation = $logicalOperation ?? $kind;
		$this->permission = $permission;
		$this->values = new FieldValues(Origin::Behavior, $this->getCollection());
		$this->returning = new ReturningFields();
		$this->conditions = new ConditionList();
		$this->expectedRows = $source->getExpectedRows();
		$this->allowAll = $source->allowsAll();
	}

	/** Create a primary command from a ChangeSet (freezes $change before copying). */
	public static function fromChangeSet(ChangeSet $change, ?ChangeOperation $kindOverride = null): self
	{
		$kind = $kindOverride ?? $change->operation
			?? throw new InvalidArgumentException('Cannot build primary Command from relational-only ChangeSet without kind.');
		$logicalOperation = $change->operation ?? $kind;

		$change->freeze();

		$cmd = new self($kind, $change->target, $change, $logicalOperation, $change->permission);
		foreach ($change->values->getAll() as $field => $value) {
			$origin = $change->values->getOrigin($field) ?? $change->origin;
			$cmd->values->set($field, $value, $origin);
			if ($origin->requiresAuthorization()) {
				$cmd->authorizedValues[$field] = $value;
			}
		}
		foreach ($change->returning->getAll() as $field) {
			$cmd->returning->add($field);
		}

		$activeSourceConditions = $change->getConditions()->getAll();
		foreach ($change->getConditions()->getItems() as $item) {
			$cmd->conditions->addItem($item);
			if ($item->hasTagPrefix(ConditionTag::POLICY)) {
				$cmd->mandatoryConditions[] = $item->getCondition();
			}
		}

		// Inherit as explicit filters only original user conditions still present on the ChangeSet.
		foreach ($change->getExplicitUserConditions() as $userCondition) {
			if (in_array($userCondition, $activeSourceConditions, true)) {
				$cmd->explicitUserConditions[] = $userCondition;
			}
		}

		$cmd->realizes($change);

		return $cmd;
	}

	/**
	 * Create a derived command (freezes $source before linking; e.g. batch write on pivot table post_tag).
	 * Structural owner conditions are bound only at creation ($ownerConditions) under ConditionTag::CORRELATION
	 * and protected against silent removal at freeze().
	 *
	 * @param list<ConditionInterface> $ownerConditions
	 */
	public static function derived(
		ChangeOperation $kind,
		Record|CollectionInterface $target,
		ChangeSet $source,
		array $ownerConditions = [],
		?ExpectedAffectedRows $expectedRows = null,
		?ChangeOperation $logicalOperation = null,
	): self {
		$source->freeze();

		$cmd = new self($kind, $target, $source, $logicalOperation ?? $kind);
		$cmd->allowAll = false; // Derived commands never accidentally inherit all().
		$cmd->expectedRows = $expectedRows ?? ($target instanceof Record ? ExpectedAffectedRows::exactly(1) : ExpectedAffectedRows::any());

		if ($ownerConditions !== []) {
			$cmd->assertWritableWhere($ownerConditions);
			foreach ($ownerConditions as $condition) {
				FieldRef::assertConditionBelongsTo($condition, $cmd->getCollection());
				$cmd->structuralAnchorConditions[] = $condition;
				$cmd->mandatoryConditions[] = $condition;
			}
			$cmd->conditions->addAll(array_values($ownerConditions), ConditionTag::CORRELATION);
		}

		return $cmd;
	}

	public function getCollection(): CollectionInterface
	{
		return $this->target instanceof Record ? $this->target->collection : $this->target;
	}

	public function isCollective(): bool
	{
		return $this->target instanceof CollectionInterface;
	}

	public function getRecord(): ?Record
	{
		return $this->target instanceof Record ? $this->target : null;
	}

	public function field(string $name): ColumnExpr
	{
		return FieldRef::forCollection($this->getCollection(), $name);
	}

	/**
	 * Add a condition/guard with the unified parser:
	 * where($cond), where($a, $b), where($a, $b, 'scope.soft_delete'), where($a, $b, tag: ConditionTag::POLICY).
	 * Default tag: ConditionTag::SCOPE. Conditions with ConditionTag::POLICY (or prefix) are mandatory at freeze().
	 * Automatic scopes never prove explicit scope for a collective write.
	 */
	public function where(mixed ...$args): self
	{
		$this->assertMutable();
		$parsed = WhereArguments::parse($args, 'Command::where');
		$conditions = $parsed['conditions'];
		$this->assertWritableWhere($conditions);

		$tagSet = $parsed['tags'] ?? TagSet::of(ConditionTag::SCOPE);
		$isPolicy = $tagSet->hasPrefix(ConditionTag::POLICY);

		foreach ($conditions as $condition) {
			FieldRef::assertConditionBelongsTo($condition, $this->getCollection());
		}

		if ($isPolicy) {
			foreach ($conditions as $condition) {
				$this->mandatoryConditions[] = $condition;
			}
		}

		$this->conditions->addAll($conditions, $tagSet);

		return $this;
	}

	/**
	 * Expose the real ConditionList with tags, metadata, and native operations.
	 * After freeze(), always returns a detached copy (mutating a retained reference cannot affect the command).
	 */
	public function getConditions(): ConditionList
	{
		if ($this->frozen) {
			return $this->conditions->cloneList();
		}

		return $this->conditions;
	}

	public function expect(ExpectedAffectedRows $expectedRows): self
	{
		$this->assertMutable();
		$this->expectedRows = $expectedRows;

		return $this;
	}

	public function getExpectedRows(): ExpectedAffectedRows
	{
		return $this->expectedRows;
	}

	public function allowsAll(): bool
	{
		return $this->allowAll;
	}

	/** @param array<string, string> $fields @return array<string, string> */
	public function getUpdatedInputs(array $fields): array
	{
		if ($this->kind !== ChangeOperation::Update) {
			return [];
		}

		return array_filter($fields, fn (string $field): bool => $this->values->has($field)
			|| $this->getCollection()->getField($field)->isGeneratedWhen(When::UPDATE));
	}

	public function after(Command ...$dependencies): self
	{
		$this->assertMutable();
		foreach ($dependencies as $dependency) {
			if ($dependency === $this) {
				throw new InvalidArgumentException('Command cannot depend on itself.');
			}
			if (! in_array($dependency, $this->after, true)) {
				$this->after[] = $dependency;
			}
		}

		return $this;
	}

	/** @return list<Command> */
	public function getDependencies(): array
	{
		return $this->after;
	}

	public function realizes(ChangeSet|RelationLink|RelationReplace ...$items): self
	{
		$this->assertMutable();
		foreach ($items as $item) {
			if (! in_array($item, $this->realizes, true)) {
				$this->realizes[] = $item;
			}
		}

		return $this;
	}

	/** @return list<ChangeSet|RelationLink|RelationReplace> */
	public function getRealizedItems(): array
	{
		return $this->realizes;
	}

	/** @internal Records inverse observations for a relation effect this command realizes. */
	public function observes(ChangeSet $change, RelationLink $link): void
	{
		$this->assertMutable();
		foreach ([$change, $link] as $item) {
			if (! in_array($item, $this->observes, true)) {
				$this->observes[] = $item;
			}
		}
	}

	/** @return list<ChangeSet|RelationLink> */
	public function getObservedItems(): array
	{
		return $this->observes;
	}

	/**
	 * @internal A relation requests membership. Defaults apply only to new links.
	 * @param array<string, mixed> $endpoints
	 * @param array<string, mixed> $defaults
	 */
	public static function link(Record $pivot, array $endpoints, array $defaults = []): self
	{
		$command = self::fromChangeSet(ChangeSet::create($pivot)->set($endpoints + $defaults));
		$command->endpoints = array_keys($endpoints);

		return $command;
	}

	/** @internal @return list<string> */
	public function getEndpoints(): array
	{
		return $this->endpoints;
	}

	public function requireSame(string $field, mixed $value): self
	{
		$this->assertMutable();
		if (! $value instanceof ValueRef) {
			Record::assertValue($field, $value);
		}
		$this->agreements[] = [$field, $value];

		return $this;
	}

	/** @return list<array{0: string, 1: mixed}> */
	public function getAgreements(): array
	{
		return $this->agreements;
	}

	/**
	 * Capture User/Inferred fields present in $this->values before behavior enrichment
	 * (or at freeze), without removing or masking previously recorded fields.
	 *
	 * @internal
	 */
	public function captureAuthorizedValues(): void
	{
		$this->assertMutable();
		foreach ($this->values->getAll() as $field => $value) {
			$origin = $this->values->getOrigin($field);
			if ($origin !== null && $origin->requiresAuthorization()) {
				$this->authorizedValues[$field] = $value;
			}
		}
	}

	/**
	 * Preserves User/Inferred fields from the original ChangeSet when replacing a primary command.
	 *
	 * @internal
	 */
	public function inheritAuthorizedValuesFrom(ChangeSet $source): void
	{
		$this->assertMutable();
		foreach ($source->values->getAll() as $field => $value) {
			$origin = $source->values->getOrigin($field) ?? $source->origin;
			if ($origin->requiresAuthorization()) {
				if (! array_key_exists($field, $this->authorizedValues)) {
					$this->authorizedValues[$field] = $value;
				}
			}
		}
	}

	/**
	 * Fields requiring authorization retain their pre-enrichment values.
	 *
	 * @return array<string, mixed>
	 */
	public function getAuthorizedValues(): array
	{
		return $this->authorizedValues;
	}

	public function isFrozen(): bool
	{
		return $this->frozen;
	}

	/**
	 * Validate condition targets, preservation of mandatory/structural restrictions, and
	 * explicit scope (including after replacements such as SoftDeletes), then freeze the command.
	 */
	public function freeze(): void
	{
		if ($this->frozen) {
			return;
		}

		$activeConditions = $this->conditions->getAll();

		if ($this->kind === ChangeOperation::Create && $activeConditions !== []) {
			throw new LogicException("Insert command on '{$this->getCollection()->getName()}' cannot carry WHERE conditions.");
		}

		foreach ($activeConditions as $condition) {
			FieldRef::assertConditionBelongsTo($condition, $this->getCollection());
		}

		// No mandatory restriction (POLICY or structural owner anchor) may disappear silently.
		foreach ($this->mandatoryConditions as $required) {
			if (! in_array($required, $activeConditions, true)) {
				throw new LogicException(sprintf(
					"Mandatory policy or structural condition was removed from %s command on '%s'.",
					$this->kind->value,
					$this->getCollection()->getName(),
				));
			}
		}

		if ($this->kind !== ChangeOperation::Create && $this->isCollective()) {
			$hasActiveUserFilter = false;
			foreach ($this->explicitUserConditions as $userCond) {
				if (in_array($userCond, $activeConditions, true)) {
					$hasActiveUserFilter = true;

					break;
				}
			}

			$hasActiveStructural = false;
			foreach ($this->structuralAnchorConditions as $structCond) {
				if (in_array($structCond, $activeConditions, true)) {
					$hasActiveStructural = true;

					break;
				}
			}

			if (! $this->allowAll && ! $hasActiveUserFilter && ! $hasActiveStructural) {
				throw new LogicException(sprintf(
					"Refusing unfiltered collective %s on '%s': provide an explicit where() or all() (tags and automatic scopes do not prove scope).",
					$this->kind->value,
					$this->getCollection()->getName(),
				));
			}
		}

		if ($this->kind === ChangeOperation::Update && $this->values->isEmpty()) {
			throw new LogicException("Update command on '{$this->getCollection()->getName()}' cannot have empty values.");
		}

		if ($this->kind === ChangeOperation::Update && $this->target instanceof Record && $this->target->hasKey()) {
			$confirmedPk = $this->target->getKey()->getValues();
			foreach ($this->target->collection->getPrimaryKey() as $pkCol) {
				if ($this->values->has($pkCol)) {
					$val = $this->values->get($pkCol);
					if (! $val instanceof ValueRef && $val !== $confirmedPk[$pkCol]) {
						throw new LogicException(sprintf(
							"Cannot modify primary key column '%s.%s' on an existing Record.",
							$this->getCollection()->getName(),
							$pkCol,
						));
					}
				}
			}
		}

		// An inferred self-reference uses this assignment, including a PHP-generated
		// value. A second UPDATE would run the generator again.
		$target = $this->getRecord();
		if ($target !== null && $this->kind === ChangeOperation::Update) {
			foreach ($this->values->getAll() as $name => $value) {
				if (! $value instanceof ValueRef || $this->values->getOrigin($name) !== Origin::Inferred
					|| $target->getIdentity() !== $value->record->getIdentity()) {
					continue;
				}
				$source = $value->getFieldName();
				$field = $target->collection->getField($source);
				if ($field->isGeneratedWhen(When::UPDATE) && $field->isDatabaseGenerated()) {
					throw new RuntimeException("Cannot assign '{$name}' from database-generated '{$source}' in the same UPDATE.");
				}
				if ($this->values->has($source)) {
					$this->values->set($name, $this->values->get($source), Origin::Inferred);
				}
			}
		}
		$this->captureAuthorizedValues();
		$this->conditions = $this->conditions->cloneList();
		$this->frozen = true;
		$this->values->freeze();
		$this->returning->freeze();
	}

	/** @param list<ConditionInterface> $conditions */
	private function assertWritableWhere(array $conditions): void
	{
		if ($this->kind === ChangeOperation::Create) {
			throw new InvalidArgumentException('Insert command cannot carry WHERE conditions.');
		}

		if ($conditions === []) {
			throw new InvalidArgumentException('Command::where() requires at least one condition.');
		}
	}

	private function assertMutable(): void
	{
		if ($this->frozen) {
			throw new LogicException("Cannot modify frozen {$this->kind->value} Command on '{$this->getCollection()->getName()}'.");
		}
	}
}
