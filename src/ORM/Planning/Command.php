<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use function array_key_exists;
use function array_values;
use function in_array;
use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use function ON\Data\ORM\Support\assertConditionBelongsToCollection;
use function ON\Data\ORM\Support\collectionFieldRef;
use ON\Data\ORM\Support\FieldValues;
use ON\Data\ORM\Support\ReturningFields;
use ON\Data\ORM\Support\WhereArguments;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Query\Condition\ConditionTag;
use function ON\Data\Record\collectionFieldColumn;
use function ON\Data\Record\collectionPrimaryKey;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Tag\TagSet;
use function sprintf;
use UnitEnum;

/**
 * 3/5 — Command
 *
 * Ação física no armazenamento (INSERT, UPDATE ou DELETE) sobre um Record ou CollectionInterface.
 * Usa diretamente ON\Data\Query\Condition\ConditionList com tags, metadados e operações nativas.
 *
 * Garantias no freeze():
 * - Rejeita condições de coleção estrangeira (inclusive se injetadas na ConditionList).
 * - Preserva restrições obrigatórias (ConditionTag::POLICY e âncora estrutural do dono):
 *   removê-las via removeByTag()/removeWhere() falha no freeze().
 * - Tags organizam, nunca provam alcance por si só: Update/Delete coletivo exige filtro
 *   explícito original do ChangeSet (ainda presente), âncora estrutural em derivado, ou all().
 * - Isola a ConditionList congelada mesmo que o chamador tenha retido referência anterior.
 */
final class Command
{
	public readonly FieldValues $values;
	public readonly ReturningFields $returning;

	private ConditionList $conditions;
	private ?ConditionList $frozenConditions = null;
	private ExpectedAffectedRows $expectedRows;
	private bool $allowAll = false;
	private bool $frozen = false;

	/** @var list<ConditionInterface> Condições explícitas do usuário herdadas do ChangeSet. */
	private array $explicitUserConditions = [];

	/** @var list<ConditionInterface> Restrições obrigatórias (policies e âncora estrutural do dono) que não podem ser removidas. */
	private array $mandatoryConditions = [];

	/** @var list<ConditionInterface> Âncoras estruturais de comando derivado (ex.: post_id = dono). */
	private array $structuralAnchorConditions = [];

	/** @var list<Command> Comandos que devem executar antes deste (deduplicados por identidade). */
	private array $after = [];

	/** @var list<ChangeSet|RelationLink|RelationReplace> */
	private array $realizes = [];

	/** @var list<ChangeSet|RelationLink> */
	private array $observes = [];

	private bool $ignoreIfExists = false;

	/** @var list<array{0: string, 1: mixed}> Acordos de valor em colunas compartilhadas (validados após resolver ValueRefs). */
	private array $agreements = [];

	/** @var array<string, mixed> Colunas físicas sob origem User/Inferred preservadas para autorização. */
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
		$this->values = new FieldValues(Origin::Behavior);
		$this->returning = new ReturningFields();
		$this->conditions = new ConditionList();
		$this->expectedRows = $source->expectedRows();
		$this->allowAll = $source->allowsAll();
	}

	/** Cria comando primário a partir de um ChangeSet (congela $change antes de copiar). */
	public static function fromChangeSet(ChangeSet $change, ?ChangeOperation $kindOverride = null): self
	{
		$kind = $kindOverride ?? $change->operation
			?? throw new InvalidArgumentException('Cannot build primary Command from relational-only ChangeSet without kind.');
		$logicalOperation = $change->operation ?? $kind;

		$change->freeze();

		$cmd = new self($kind, $change->target, $change, $logicalOperation, $change->permission);
		foreach ($change->values->all() as $field => $value) {
			$origin = $change->values->originOf($field) ?? $change->origin;
			$cmd->values->set($field, $value, $origin);
			if (self::requiresFieldAuthorization($origin)) {
				$cmd->recordAuthorizedValue($field, $value);
			}
		}
		foreach ($change->returning->all() as $field) {
			$cmd->returning->add($field);
		}

		$activeSourceConditions = $change->conditions()->getAll();
		foreach ($change->conditions()->getItems() as $item) {
			$cmd->conditions->addItem($item);
			if ($item->hasTag(ConditionTag::POLICY) || $item->hasTagPrefix(ConditionTag::POLICY)) {
				$cmd->mandatoryConditions[] = $item->getCondition();
			}
		}

		// Só herda como filtro explícito as condições originais do usuário que permaneceram na lista do ChangeSet.
		foreach ($change->explicitUserConditions() as $userCondition) {
			if (in_array($userCondition, $activeSourceConditions, true)) {
				$cmd->explicitUserConditions[] = $userCondition;
			}
		}

		$cmd->realizes($change);

		return $cmd;
	}

	/**
	 * Cria comando derivado (congela $source antes de vincular; ex.: lote em tabela pivô post_tag).
	 * Condições estruturais do dono são vinculadas apenas na criação ($ownerConditions) sob ConditionTag::CORRELATION
	 * e protegidas contra remoção silenciosa no freeze().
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
		$cmd->allowAll = false; // derivado nunca herda all() acidentalmente
		$cmd->expectedRows = $expectedRows ?? ($target instanceof Record ? ExpectedAffectedRows::exactly(1) : ExpectedAffectedRows::any());

		if ($ownerConditions !== []) {
			$cmd->assertWritableWhere($ownerConditions);
			foreach ($ownerConditions as $condition) {
				$cmd->assertConditionTarget($condition);
				$cmd->structuralAnchorConditions[] = $condition;
				$cmd->mandatoryConditions[] = $condition;
			}
			$cmd->conditions->addAll(array_values($ownerConditions), ConditionTag::CORRELATION);
		}

		return $cmd;
	}

	public function collection(): CollectionInterface
	{
		return $this->target instanceof Record ? $this->target->collection : $this->target;
	}

	public function record(): ?Record
	{
		return $this->target instanceof Record ? $this->target : null;
	}

	public function field(string $name): ColumnExpr
	{
		return collectionFieldRef($this->collection(), $name);
	}

	/**
	 * Adiciona condição/guard com parser unificado:
	 * where($cond), where($a, $b), where($a, $b, 'scope.soft_delete'), where($a, $b, tag: ConditionTag::POLICY).
	 * Padrão sem tag: ConditionTag::SCOPE. Condições com ConditionTag::POLICY (ou prefixo) são obrigatórias no freeze().
	 * Escopos automáticos nunca provam alcance explícito de escrita coletiva.
	 */
	public function where(mixed ...$args): self
	{
		$this->assertMutable();
		$parsed = WhereArguments::parse($args, 'Command::where');
		$conditions = $parsed['conditions'];
		$this->assertWritableWhere($conditions);

		$tagSet = $parsed['tags'] ?? TagSet::of(ConditionTag::SCOPE);
		$isPolicy = $tagSet->hasTag(ConditionTag::POLICY) || $tagSet->hasPrefix(ConditionTag::POLICY);

		foreach ($conditions as $condition) {
			$this->assertConditionTarget($condition);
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
	 * Expõe a ConditionList real com tags, metadados e operações nativas.
	 * Após freeze(), devolve sempre cópia desacoplada (mutação em referência retida não altera o comando).
	 */
	public function conditions(): ConditionList
	{
		if ($this->frozenConditions !== null) {
			return self::cloneConditionList($this->frozenConditions);
		}

		return $this->conditions;
	}

	public function expect(ExpectedAffectedRows $expectedRows): self
	{
		$this->assertMutable();
		$this->expectedRows = $expectedRows;

		return $this;
	}

	public function expectedRows(): ExpectedAffectedRows
	{
		return $this->expectedRows;
	}

	public function allowsAll(): bool
	{
		return $this->allowAll;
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
	public function dependencies(): array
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
	public function realizedItems(): array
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
	public function observedItems(): array
	{
		return $this->observes;
	}

	public function ignoreIfExists(bool $ignore = true): self
	{
		$this->assertMutable();
		$this->ignoreIfExists = $ignore;

		return $this;
	}

	public function ignoresIfExists(): bool
	{
		return $this->ignoreIfExists;
	}

	public function requireSame(string $field, mixed $value): self
	{
		$this->assertMutable();
		$this->agreements[] = [$field, $value];

		return $this;
	}

	/** @return list<array{0: string, 1: mixed}> */
	public function agreements(): array
	{
		return $this->agreements;
	}

	/**
	 * Captura campos com origem User/Inferred presentes em $this->values antes do enriquecimento
	 * por behaviors (ou no freeze), sem nunca remover nem mascarar campos já registrados.
	 *
	 * @internal
	 */
	public function captureAuthorizedValues(): void
	{
		foreach ($this->values->all() as $field => $value) {
			$origin = $this->values->originOf($field);
			if ($origin !== null && self::requiresFieldAuthorization($origin)) {
				$this->recordAuthorizedValue($field, $value);
			}
		}
	}

	/**
	 * Preserva campos User/Inferred do ChangeSet original ao substituir um comando primário.
	 *
	 * @internal
	 */
	public function inheritAuthorizedValuesFrom(ChangeSet $source): void
	{
		foreach ($source->values->all() as $field => $value) {
			$origin = $source->values->originOf($field) ?? $source->origin;
			if (self::requiresFieldAuthorization($origin)) {
				$col = collectionFieldColumn($this->collection(), $field);
				if (! array_key_exists($col, $this->authorizedValues)) {
					$this->authorizedValues[$col] = $value;
				}
			}
		}
	}

	/**
	 * Mapa de colunas físicas que exigem autorização de escrita (origem User ou Inferred),
	 * preservando campos do usuário mesmo que um behavior os sobrescreva posteriormente.
	 *
	 * @return array<string, mixed>
	 */
	public function authorizedValues(): array
	{
		return $this->authorizedValues;
	}

	public function isFrozen(): bool
	{
		return $this->frozen;
	}

	/**
	 * Valida alvo das condições, preservação de restrições obrigatórias/estruturais e
	 * escopo explícito (inclusive após substituições como SoftDeletes), e congela o comando.
	 */
	public function freeze(): void
	{
		if ($this->frozen) {
			return;
		}

		$activeConditions = $this->conditions->getAll();

		if ($this->kind === ChangeOperation::Create && $activeConditions !== []) {
			throw new LogicException("Insert command on '{$this->collection()->getName()}' cannot carry WHERE conditions.");
		}

		foreach ($activeConditions as $condition) {
			$this->assertConditionTarget($condition);
		}

		// Nenhuma restrição obrigatória (POLICY ou âncora estrutural do dono) pode desaparecer silenciosamente.
		foreach ($this->mandatoryConditions as $required) {
			if (! in_array($required, $activeConditions, true)) {
				throw new LogicException(sprintf(
					"Mandatory policy or structural condition was removed from %s command on '%s'.",
					$this->kind->value,
					$this->collection()->getName(),
				));
			}
		}

		if ($this->kind !== ChangeOperation::Create && $this->target instanceof CollectionInterface) {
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
					$this->collection()->getName(),
				));
			}
		}

		if ($this->kind === ChangeOperation::Update && $this->values->isEmpty()) {
			throw new LogicException("Update command on '{$this->collection()->getName()}' cannot have empty values.");
		}

		if ($this->kind === ChangeOperation::Update && $this->target instanceof Record && $this->target->hasKey()) {
			$confirmedPk = $this->target->key()->getColumnValues();
			foreach (collectionPrimaryKey($this->target->collection) as $pkCol) {
				if ($this->values->has($pkCol)) {
					$val = $this->values->get($pkCol);
					if (! $val instanceof ValueRef && $val !== $confirmedPk[$pkCol]) {
						throw new LogicException(sprintf(
							"Cannot modify primary key column '%s.%s' on an existing Record.",
							$this->collection()->getName(),
							$pkCol,
						));
					}
				}
			}
		}

		$this->captureAuthorizedValues();
		$this->frozenConditions = self::cloneConditionList($this->conditions);
		$this->frozen = true;
		$this->values->freeze();
		$this->returning->freeze();
	}

	private function recordAuthorizedValue(string $field, mixed $value): void
	{
		$col = collectionFieldColumn($this->collection(), $field);
		$this->authorizedValues[$col] = $value;
	}

	private static function requiresFieldAuthorization(Origin $origin): bool
	{
		return $origin === Origin::User || $origin === Origin::Inferred;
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

	private function assertConditionTarget(ConditionInterface $condition): void
	{
		assertConditionBelongsToCollection($condition, $this->collection());
	}

	private static function cloneConditionList(ConditionList $list): ConditionList
	{
		return $list->cloneList();
	}

	private function assertMutable(): void
	{
		if ($this->frozen) {
			throw new LogicException("Cannot modify frozen {$this->kind->value} Command on '{$this->collection()->getName()}'.");
		}
	}
}
