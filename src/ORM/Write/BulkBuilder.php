<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use function array_map;
use function assert;
use function count;
use InvalidArgumentException;
use LogicException;
use ON\Data\Database\Query\SelectTranslator;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Support\FieldValues;
use ON\Data\ORM\Support\WhereArguments;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Expression\FieldRef as LogicalFieldRef;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Condition\InCondition;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\TupleExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\ExprRewriter;
use ON\Database\Query\SelectBuilder;
use ON\Database\Query\Tag\TagSet;
use ON\Database\Schema\SchemaNaming;

/**
 * Fluent builder for collective writes without SQL compilation inside ORM:
 * - CollectionInterface: stores ON\Database\Query\Condition\ConditionList directly;
 * - SelectQuery (ON\Data): translates via SelectTranslator into native ON\Database conditions
 *   or InCondition(FieldRef|TupleExpr, SelectBuilder) when JOINs are present (explicit, implicit, or scoped),
 *   preserving snapshots, scopes, conversions, policies, and protection against unfiltered global writes.
 */
final class BulkBuilder
{
	private ?SelectQuery $logicalQuery = null;
	private ?SourceMap $masterRebindMap = null;
	private ?ConditionList $directConditions = null;

	/** @var list<ConditionInterface> */
	private array $explicitDirectConditions = [];

	private bool $queryDetached = false;
	private readonly CollectionInterface $collection;
	private readonly ConversionGateway $gateway;
	private bool $allowAll = false;

	public function __construct(
		private readonly Session $session,
		CollectionInterface|SelectQuery $target,
		?ConversionGateway $gateway = null,
	) {
		$this->gateway = $gateway ?? ConversionGateway::createDefault();

		if ($target instanceof SelectQuery) {
			$from = $target->getFrom();
			if (! $from instanceof CollectionInterface) {
				throw new InvalidArgumentException('Bulk operations do not support DerivedSelectQuery sources.');
			}
			$this->logicalQuery = $target;
			$this->collection = $from;
		} else {
			$this->collection = $target;
			$this->directConditions = new ConditionList();
			$this->queryDetached = true;
		}
	}

	/**
	 * Reference to a logical field on the target collection:
	 * - CollectionInterface: returns ON\Database\Query\Expression\ColumnExpr (FieldRef);
	 * - SelectQuery: returns ON\Data\Query\Expression\FieldRef.
	 */
	public function field(string $name): ColumnExpr|LogicalFieldRef
	{
		if ($this->logicalQuery !== null) {
			return $this->logicalQuery->field($name);
		}

		$this->assertKnownField($name);
		$qualifier = SchemaNaming::tableName($this->session->getDatabase()->table($this->collection->getTable())->qualifiedName());

		return FieldRef::forCollection($this->collection, $name, $qualifier);
	}

	/** Magic field access ($bulk->id->eq(10)). */
	public function __get(string $name): ColumnExpr|LogicalFieldRef
	{
		return $this->field($name);
	}

	/**
	 * Same unified where() parser: where($cond), where($a, $b), where($a, $b, 'tag'), where($a, $b, tag: 'tag').
	 */
	public function where(mixed ...$args): self
	{
		if ($this->directConditions !== null) {
			$parsed = WhereArguments::parse($args, 'BulkBuilder::where');
			$rawTable = $this->collection->getTable();
			$qualifiedTable = $this->session->getDatabase()->table($rawTable)->qualifiedName();
			$qualifier = SchemaNaming::tableName($qualifiedTable);
			// Keep plain target columns in the collection's namespace for ChangeSet validation.
			$normalize = new ExprRewriter(function (ValueExpressionInterface $expr) use ($rawTable, $qualifiedTable, $qualifier): ValueExpressionInterface {
				if (! $expr instanceof FieldRef && $expr instanceof ColumnExpr && in_array($expr->qualifier, [$qualifiedTable, $qualifier], true)) {
					return $expr->qualifier === $rawTable ? $expr : new ColumnExpr($expr->name, $rawTable);
				}
				FieldRef::assertLeafBelongsTo($expr, $this->collection, null);

				return $expr;
			});
			$conditions = array_map($normalize->condition(...), $parsed['conditions']);

			$tags = $parsed['tags'] ?? TagSet::of(ConditionTag::USER);
			foreach ($conditions as $condition) {
				$this->explicitDirectConditions[] = $condition;
			}
			$this->directConditions->addAll($conditions, $tags);

			return $this;
		}

		assert($this->logicalQuery !== null);
		$parsed = WhereArguments::parseLogical($args, 'BulkBuilder::where');
		$tags = $parsed['tags'] ?? TagSet::of(ConditionTag::USER);

		if (! $this->queryDetached) {
			$original = $this->logicalQuery;
			$detached = $original->copy();
			$map = SourceMap::of($original, $detached);
			foreach ($original->getJoins() as $idx => $origJoin) {
				$map = $map->with($origJoin, $detached->getJoins()[$idx]);
			}
			$this->logicalQuery = $detached;
			$this->masterRebindMap = $map;
			$this->queryDetached = true;
		}

		$conditions = $parsed['conditions'];
		if ($this->masterRebindMap !== null) {
			$map = $this->masterRebindMap;
			$conditions = array_map(
				static fn ($condition) => $condition->rebind($map),
				$conditions,
			);
		}
		$this->logicalQuery->getConditionList()->addAll($conditions, $tags);

		return $this;
	}

	/** Explicit opt-in for collective update/delete without an explicit user filter. */
	public function all(): self
	{
		$this->allowAll = true;

		return $this;
	}

	/**
	 * Queue a collective UPDATE for flush() (captures criteria immutably at call time).
	 *
	 * @param array<string, mixed> $values
	 */
	public function update(array $values): void
	{
		if ($values === []) {
			throw new InvalidArgumentException('BulkBuilder::update() requires at least one field value.');
		}

		foreach (array_keys($values) as $name) {
			$this->assertKnownField($name);
		}
		$captured = $this->captureCriteria(ChangeOperation::Update);
		$this->session->addPendingBulk(new PendingBulkWrite(
			ChangeOperation::Update,
			$this->collection,
			FieldValues::fromPhp($this->collection, $values, $this->gateway),
			$captured['conditions'],
			$captured['allowAll'],
		));
	}

	/**
	 * Queue a collective DELETE for flush() (captures criteria immutably; respects SoftDeletesBehavior).
	 */
	public function delete(): void
	{
		$captured = $this->captureCriteria(ChangeOperation::Delete);
		$this->session->addPendingBulk(new PendingBulkWrite(
			ChangeOperation::Delete,
			$this->collection,
			[],
			$captured['conditions'],
			$captured['allowAll'],
		));
	}

	/**
	 * @return array{conditions: list<array{condition: ConditionInterface, tags: TagSet, explicit: bool, meta: array<string, mixed>}>, allowAll: bool}
	 */
	private function captureCriteria(ChangeOperation $operation): array
	{
		if ($this->directConditions !== null) {
			return $this->capturePhysicalCriteria($this->directConditions, $this->explicitDirectConditions, $operation);
		}

		assert($this->logicalQuery !== null);

		return $this->captureLogicalCriteria($this->logicalQuery, $operation);
	}

	/** @param list<ConditionInterface> $explicit */
	private function capturePhysicalCriteria(
		ConditionList $conditions,
		array $explicit,
		ChangeOperation $operation,
	): array {
		if (! $explicit && ! $this->allowAll) {
			throw new LogicException(
				sprintf("Collective write on '%s' requires explicit where() filter or all() (scopes/tags alone never authorize bulk writes).", $this->collection->getName()),
			);
		}
		if (! $conditions->isEmpty()) {
			$this->session->assertPhysicalFilterAllowed();
		}
		if (! $this->allowAll && ! ConditionList::hasEffectiveFilter($explicit)) {
			throw UnsafeWriteException::missingFilter($operation->value, $this->collection->getTable());
		}
		$snapshot = new ExprRewriter(
			subquery: static fn (SelectBuilder $query) => $query->copy(),
		);
		$captured = [];
		foreach ($conditions->getItems() as $item) {
			$cond = $item->getCondition();
			$captured[] = [
				'condition' => $snapshot->condition($cond),
				'tags' => $item->getTagSet(),
				'explicit' => in_array($cond, $explicit, true),
				'meta' => $item->getMeta(),
			];
		}

		return ['conditions' => $captured, 'allowAll' => $this->allowAll];
	}

	/**
	 * Native translation from ON\Data\Query\SelectQuery to ON\Database conditions/SelectBuilder
	 * (no SQL compilation in ORM; preserves scopes, conversions, policies, composite PKs, and subqueries).
	 *
	 * @return array{conditions: list<array{condition: ConditionInterface, tags: TagSet, explicit: bool, meta: array<string, mixed>}>, allowAll: bool}
	 */
	private function captureLogicalCriteria(SelectQuery $query, ChangeOperation $operation): array
	{
		$this->assertSafeSelectQuery($query);

		$snapshot = $this->session->snapshotBulkFilter($query);
		$hasExplicitFilter = $snapshot->getConditionList()->count() > 0;

		if (! $hasExplicitFilter && ! $this->allowAll) {
			throw new LogicException(
				\sprintf("Collective write on '%s' requires explicit where() filter or all() (scopes/tags alone never authorize bulk writes).", $this->collection->getName()),
			);
		}

		$translator = new SelectTranslator($this->session->getDatabase(), $this->gateway);
		$translated = $translator->translateBulk(
			$snapshot,
			static fn (CollectionInterface $collection, FieldInterface $field, string $qualifier): FieldRef =>
				FieldRef::forCollection($collection, $field->getName(), $qualifier),
		);

		if (! $this->allowAll && ! ConditionList::hasEffectiveFilter($translated['userConditions'])) {
			throw UnsafeWriteException::missingFilter($operation->value, $this->collection->getTable());
		}

		if ($translated['mode'] === 'direct') {
			$captured = [];
			foreach ($translated['conditions'] as $entry) {
				$captured[] = [
					'condition' => $entry['condition'],
					'tags' => $entry['tags'],
					'explicit' => $entry['explicit'],
					'meta' => $entry['meta'],
				];
			}

			return ['conditions' => $captured, 'allowAll' => $this->allowAll];
		}

		$qualifier = SchemaNaming::tableName($this->session->getDatabase()->table($this->collection->getTable())->qualifiedName());
		$pkRefs = [];
		foreach ($this->collection->getPrimaryKey() as $pkField) {
			$pkRefs[] = FieldRef::forCollection($this->collection, $pkField, $qualifier);
		}

		$lhs = count($pkRefs) === 1 ? $pkRefs[0] : new TupleExpr($pkRefs);
		$inCondition = new InCondition($lhs, $translated['builder']);

		$tags = [$hasExplicitFilter ? ConditionTag::USER : ConditionTag::SCOPE, ...$translated['policyTags']];

		return [
			'conditions' => [[
				'condition' => $inCondition,
				'tags' => TagSet::of($tags),
				'explicit' => $hasExplicitFilter,
				'meta' => [],
			]],
			'allowAll' => $this->allowAll,
		];
	}

	private function assertSafeSelectQuery(SelectQuery $query): void
	{
		if (! $query->getFrom() instanceof CollectionInterface) {
			throw new InvalidArgumentException('Bulk operations do not support DerivedSelectQuery sources.');
		}
		if ($query->getLimit() !== null || $query->getOffset() !== null) {
			throw new InvalidArgumentException('Bulk operations do not support limit() or offset() on SelectQuery.');
		}
		if ($query->getGroups() !== [] || $query->getHavingConditions() !== []) {
			throw new InvalidArgumentException('Bulk operations do not support groupBy() or having() on SelectQuery.');
		}
		if ($query->getJoins() !== [] && ! $this->collection->hasPrimaryKey()) {
			throw new InvalidArgumentException('Bulk operations with joins require a primary key on the target collection.');
		}
	}

	private function assertKnownField(string $name): void
	{
		if ($this->collection->hasField($name)) {
			return;
		}

		throw new InvalidArgumentException(\sprintf(
			"Unknown field '%s' on collection '%s'.",
			$name,
			$this->collection->getName(),
		));
	}
}
