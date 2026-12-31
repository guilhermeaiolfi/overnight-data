<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use ON\Data\ORM\Support\FieldValues;
use ON\Data\ORM\Support\ReturningFields;
use ON\Data\ORM\Support\WhereArguments;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Record\Record;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Tag\TagSet;
use UnitEnum;

/**
 * 2/5 — ChangeSet
 *
 * Intent bundle targeting a Record (individual) or CollectionInterface (collective).
 * Directly uses ON\Database\Query\Condition\ConditionList with tags and native metadata.
 *
 * - Fluent while mutable; frozen via freeze() when entering Planning/schedule().
 * - Freezing isolates the internal list even if the caller retained an earlier reference to getConditions().
 * - Tracks explicit user conditions by reference (tags organize; they never prove scope alone).
 */
final class ChangeSet
{
	public readonly FieldValues $values;
	public readonly ReturningFields $returning;

	private ConditionList $conditions;
	private ExpectedAffectedRows $expectedRows;
	private bool $allowAll = false;
	private bool $frozen = false;
	private ?int $submissionPhase = null;

	/** @var list<ConditionInterface> Conditions explicitly provided via where()/whereTagged(). */
	private array $explicitUserConditions = [];

	/** @var list<RelationMutationInterface> */
	private array $relations = [];

	private function __construct(
		public readonly Record|CollectionInterface $target,
		public readonly ?ChangeOperation $operation,
		public readonly Origin $origin,
		public readonly ?Outcome $causedBy = null,
		public readonly ?UnitEnum $permission = null,
	) {
		if ($operation === ChangeOperation::Create && $target instanceof CollectionInterface) {
			throw new InvalidArgumentException('ChangeOperation::Create requires a Record target, not a CollectionInterface.');
		}

		$this->values = new FieldValues($origin, $this->getCollection());
		$this->returning = new ReturningFields();
		$this->conditions = new ConditionList();
		$this->expectedRows = $target instanceof Record
			? ExpectedAffectedRows::exactly(1)
			: ExpectedAffectedRows::any();
	}

	public static function create(Record $record, Origin $origin = Origin::User, ?Outcome $causedBy = null): self
	{
		return new self($record, ChangeOperation::Create, $origin, $causedBy);
	}

	public static function update(Record|CollectionInterface $target, Origin $origin = Origin::User, ?Outcome $causedBy = null): self
	{
		return new self($target, ChangeOperation::Update, $origin, $causedBy);
	}

	public static function delete(Record|CollectionInterface $target, Origin $origin = Origin::User, ?Outcome $causedBy = null): self
	{
		return new self($target, ChangeOperation::Delete, $origin, $causedBy);
	}

	/** @internal */
	public static function forPermission(Record $record, ChangeOperation $operation, UnitEnum $permission): self
	{
		return new self($record, $operation, Origin::User, permission: $permission);
	}

	/** Purely relational ChangeSet (no default scalar write on the owner; operation === null). */
	public static function relational(Record $owner, Origin $origin = Origin::User): self
	{
		return new self($owner, null, $origin);
	}

	public function getCollection(): CollectionInterface
	{
		return $this->target instanceof Record ? $this->target->collection : $this->target;
	}

	public function getRecord(): ?Record
	{
		return $this->target instanceof Record ? $this->target : null;
	}

	public function isCollective(): bool
	{
		return $this->target instanceof CollectionInterface;
	}

	/** @internal Batch position relative to submitted replacements and bulk writes. */
	public function atSubmissionPhase(int $phase): self
	{
		$this->assertMutable();
		$this->submissionPhase = $phase;

		return $this;
	}

	/** @internal */
	public function getSubmissionPhase(): ?int
	{
		return $this->submissionPhase;
	}

	public function field(string $name): ColumnExpr
	{
		return FieldRef::forCollection($this->getCollection(), $name);
	}

	/**
	 * Fluent shortcut for $this->values->set(...).
	 *
	 * @param string|array<string, mixed> $fieldOrMap
	 */
	public function set(string|array $fieldOrMap, mixed $value = null): self
	{
		$this->assertMutable();
		$this->values->set($fieldOrMap, $value, $this->origin);

		return $this;
	}

	/**
	 * Add explicit user conditions with the unified parser:
	 * where($cond), where($a, $b), where($a, $b, 'tenant'), where($a, $b, tag: 'tenant'),
	 * supporting BackedEnum, tag lists, and TagSet. Validates everything before mutating.
	 */
	public function where(mixed ...$args): self
	{
		$parsed = WhereArguments::parse($args, 'ChangeSet::where');

		return $this->addExplicitConditions($parsed['conditions'], $parsed['tags'] ?? TagSet::of(ConditionTag::USER));
	}

	/** @internal Preserve metadata from a captured filter while validating the write target. */
	public function addExplicitConditions(array $conditions, TagSet $tags, array $meta = []): self
	{
		$this->assertMutable();
		if ($this->operation === ChangeOperation::Create) {
			throw new InvalidArgumentException('ChangeSet::create() cannot carry WHERE conditions.');
		}
		foreach ($conditions as $condition) {
			FieldRef::assertConditionBelongsTo($condition, $this->getCollection());
		}
		foreach ($conditions as $condition) {
			$this->explicitUserConditions[] = $condition;
			$this->conditions->add($condition, $tags, $meta);
		}

		return $this;
	}

	/**
	 * Expose the real ConditionList with tags, metadata, and native operations.
	 * After freeze(), always returns a detached copy (external mutation cannot affect the frozen ChangeSet).
	 */
	public function getConditions(): ConditionList
	{
		if ($this->frozen) {
			return $this->conditions->cloneList();
		}

		return $this->conditions;
	}

	/**
	 * @internal
	 * @return list<ConditionInterface>
	 */
	public function getExplicitUserConditions(): array
	{
		return $this->explicitUserConditions;
	}

	/** Explicit opt-in for collective Update/Delete without a user filter. */
	public function all(): self
	{
		$this->assertMutable();
		if (! $this->isCollective()) {
			throw new LogicException('ChangeSet::all() is only meaningful for collective targets.');
		}

		$this->allowAll = true;

		return $this;
	}

	public function allowsAll(): bool
	{
		return $this->allowAll;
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

	public function link(string $relation, Record $target, ?Origin $origin = null): RelationLink
	{
		return $this->relations[] = new RelationLink($this->relationOwner(), $relation, $target, $origin ?? $this->origin);
	}

	public function unlink(string $relation, Record $target, ?Origin $origin = null, ?Record $occurrence = null): RelationUnlink
	{
		return $this->relations[] = new RelationUnlink($this->relationOwner(), $relation, $target, $origin ?? $this->origin, $occurrence);
	}

	/** @param list<Record> $targets */
	public function replace(string $relation, array $targets, ?Origin $origin = null, ?int $submissionPhase = null): RelationReplace
	{
		return $this->relations[] = new RelationReplace($this->relationOwner(), $relation, $targets, $origin ?? $this->origin, $submissionPhase);
	}

	private function relationOwner(): Record
	{
		$this->assertMutable();

		return $this->getRecord() ?? throw new LogicException('A relation requires an individual owner.');
	}

	/** @internal Preserve the exact submission when merging synchronized changes. */
	public function addRelation(RelationMutationInterface $mutation): void
	{
		if ($this->relationOwner()->getIdentity() !== $mutation->getOwner()->getIdentity()) {
			throw new InvalidArgumentException('Relation owner does not match the change set.');
		}
		$this->relations[] = $mutation;
	}

	/** @return list<RelationMutationInterface> */
	public function getRelations(): array
	{
		return $this->relations;
	}

	public function isFrozen(): bool
	{
		return $this->frozen;
	}

	/** Freeze the ChangeSet and all internal collections, isolating retained references to ConditionList. */
	public function freeze(): void
	{
		if ($this->frozen) {
			return;
		}

		if ($this->operation === ChangeOperation::Create && $this->conditions->count() > 0) {
			throw new LogicException('ChangeSet::create() cannot carry WHERE conditions.');
		}

		foreach ($this->conditions->getAll() as $condition) {
			FieldRef::assertConditionBelongsTo($condition, $this->getCollection());
		}

		$this->conditions = $this->conditions->cloneList();
		$this->frozen = true;
		$this->values->freeze();
		$this->returning->freeze();
	}

	private function assertMutable(): void
	{
		if ($this->frozen) {
			throw new LogicException('Cannot modify a frozen ChangeSet.');
		}
	}
}
