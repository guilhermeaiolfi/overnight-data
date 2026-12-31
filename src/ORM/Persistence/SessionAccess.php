<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use LogicException;
use ON\Data\Database\Query\SelectTranslator;
use ON\Data\Database\StorageValues;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\Hook\Metadata;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Operation\Action;
use ON\Data\Operation\Execution;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\NestedCreation;
use ON\Data\ORM\Support\FieldValues;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\FieldRef;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\ORM\Write\RelationUnlink;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use ON\Database\Database;
use ON\Database\Query\Condition\ComparisonCondition;
use ON\Database\Query\Condition\ConditionInterface;
use ON\Database\Query\Condition\ConditionItem;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Condition\ExistsCondition;
use ON\Database\Query\Condition\InCondition;
use ON\Database\Query\Condition\LogicalCondition;
use ON\Database\Query\Condition\NotCondition;
use ON\Database\Query\Condition\NullCondition;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Expression\LiteralExpr;
use ON\Database\Query\Expression\ValueExpressionInterface;
use ON\Database\Query\ExprRewriter;
use ON\Database\Query\SelectBuilder;
use ON\Database\Schema\SchemaNaming;
use UnitEnum;

/** Applies logical authorization and scope to session operations. */
final class SessionAccess
{
	private readonly StorageValues $storage;
	private ?Metadata $metadata = null;

	/** @internal Link scope planning and permission checks to the active flush. */
	public function bind(?Metadata $metadata): void
	{
		$this->metadata = $metadata;
	}

	public function __construct(
		private readonly Database $database,
		private readonly ScopeContext $base,
		private readonly ?Execution $execution,
		private readonly ConversionGateway $gateway,
	) {
		$this->storage = new StorageValues($gateway);
	}

	/**
	 * @internal Builds the identity-anchored source used by a write guard after relation authorization.
	 * @param list<string> $columns
	 */
	public function ownershipSource(Record $record, array $columns): SelectBuilder
	{
		$key = $record->getKey()?->getValues() ?? throw new LogicException('An identified owner is required.');
		$table = $this->database->table($record->collection->getTable());
		$query = $table->select(...array_map(static fn (string $name) => $table->field($record->collection->getFields()->get($name)->getColumn())->as($name), $columns))->limit(1);
		foreach ($this->storage->encode($record->collection, $key) as $column => $value) {
			$query->where($table->field($column)->eq($value));
		}

		return $query;
	}

	public function deny(): never
	{
		throw AccessDeniedException::forUser($this->execution?->user);
	}

	public function operationFor(CollectionInterface $collection, UnitEnum $permission): ChangeOperation
	{
		return match ($this->execution?->behaviors->operationFor($collection, $permission, $this->metadata, $this->execution->user)) {
			Action::Update => ChangeOperation::Update,
			Action::Delete => ChangeOperation::Delete,
			default => $this->deny(),
		};
	}

	private function context(
		CollectionInterface $col,
		Action $action,
		array $data = [],
		?array $identity = null,
	): ScopeContext {
		if ($this->execution === null) {
			return $this->base;
		}

		return $this->authorizeAndPlan($this->operation($col, $action, $identity, $data));
	}

	private function operation(
		CollectionInterface $col,
		Action $action,
		?array $identity,
		array $data,
		?OperationContext $parent = null,
		?string $relation = null,
		?UnitEnum $permission = null,
		bool $checkingWriteResult = false,
		array $fields = [],
	): OperationContext {
		return new OperationContext(
			$col,
			$action,
			$this->execution?->user,
			$identity === null ? null : $col->getKeyFromRecord(FieldValues::toPhp($col, $identity, $this->gateway)),
			data: $data,
			fields: $fields,
			parent: $parent,
			relation: $relation,
			permission: $permission,
			checkingWriteResult: $checkingWriteResult,
			metadata: $this->metadata,
		);
	}

	private function authorizeAndPlan(OperationContext $operation): ScopeContext
	{
		$exec = $this->execution;
		$exec->authorize($operation);

		return $exec->planner->plan($this->base, [$operation->collection], $exec->user, $operation, $exec->authorize);
	}

	public function relation(RelationInterface $relation, RelationMutationInterface $mutation, ?Attempt $attempt = null): void
	{
		$owner = $mutation->getOwner();
		$ownerKey = $this->recordIdentity($owner, $attempt);
		if ($attempt !== null && $mutation instanceof RelationLink && ($source = $attempt->nestedOwnerFor($mutation)) !== null) {
			$parent = $this->nestedParentOperation($source, $mutation, $attempt);
			$this->verifyEndpoint($owner, $this->authorizeAndPlan($parent), $ownerKey);

			// The INSERT authorizes the child with its resolved payload under every origin.
			return;
		}
		$ownerScope = $this->context(
			$owner->collection,
			$ownerKey !== null ? Action::Update : Action::Create,
			[$relation->getName() => match (true) {
				$mutation instanceof RelationLink => 'link',
				$mutation instanceof RelationUnlink => 'unlink',
				$mutation instanceof RelationReplace => 'replace',
			}],
			$ownerKey
		);
		$this->verifyEndpoint($owner, $ownerScope, $ownerKey);
		$target = RelationTarget::requireFixed($relation)->getCollection();
		foreach ($mutation->getTargets() as $member) {
			$memberKey = $this->recordIdentity($member, $attempt);
			$scope = $this->context($target, $memberKey !== null ? Action::Get : Action::Create, identity: $memberKey);
			$this->verifyEndpoint($member, $scope, $memberKey);
		}
		if ($mutation instanceof RelationReplace) {
			$this->verifyReplacement($relation);
		}
	}

	/** @param list<array{RelationInterface, RelationMutationInterface}> $mutations */
	public function relations(array $mutations, Attempt $attempt): void
	{
		if ($this->execution !== null) {
			foreach ($mutations as [$relation, $mutation]) {
				$this->relation($relation, $mutation, $attempt);
			}

			return;
		}

		$groups = [];
		$scoped = [];
		foreach ($mutations as [$relation, $mutation]) {
			if ($mutation instanceof RelationReplace) {
				$this->verifyReplacement($relation);
			}
			foreach ([$mutation->getOwner(), ...$mutation->getTargets()] as $endpoint) {
				$col = $endpoint->collection;
				$collectionId = spl_object_id($col);
				$scoped[$collectionId] ??= $this->base->activeForRoot($col) !== [];
				if (! $scoped[$collectionId] || ($identity = $this->recordIdentity($endpoint, $attempt)) === null) {
					continue;
				}
				$tuple = [];
				foreach ($col->getPrimaryKey() as $pk) {
					if (! isset($identity[$pk])) {
						$this->deny();
					}
					$tuple[] = $identity[$pk];
				}
				$groups[$collectionId] ??= [$col, []];
				$groups[$collectionId][1][KeyTuple::encode($tuple)] = $identity;
			}
		}
		foreach ($groups as [$col, $identities]) {
			$this->verifyRelationEndpoints($col, $identities);
		}
	}

	private function verifyReplacement(RelationInterface $relation): void
	{
		// A partial view cannot authorize the complement of a replacement.
		foreach ($relation->getRelationPath()->membershipCollections() as $col) {
			$scope = $this->context($col, Action::List);
			if ($scope->activeForRoot($col) !== [] || $scope->hasActiveFor($col)) {
				$this->deny();
			}
		}
	}

	private function recordIdentity(Record $row, ?Attempt $attempt): ?array
	{
		return ($attempt?->getResult($row) ?? $row)->getKey()?->getValues();
	}

	private function verifyEndpoint(Record $row, ScopeContext $scope, ?array $identity = null): void
	{
		$identity ??= $row->getKey()?->getValues();
		if ($identity !== null && $scope->activeForRoot($row->collection) !== []) {
			$this->verifyRows($row->collection, $scope, [$this->storage->encode($row->collection, $identity)]);
		}
	}

	/** Reject a forbidden request before any strategy hook. The executor checks
	 * the final contribution, including inferred fields and resolved keys, in the transaction. */
	public function authorizeIntent(Command $cmd, Attempt $attempt): void
	{
		if ($cmd->permission !== null && $this->operationFor($cmd->getCollection(), $cmd->permission) !== $cmd->logicalOperation) {
			$this->deny();
		}
		if (! $this->execution?->authorize) {
			return;
		}
		$record = $cmd->getRecord();
		$key = $record === null ? null : $this->recordIdentity($record, $attempt);
		$creation = $attempt->nestedCreationFor($cmd);
		if ($creation === null) {
			$this->execution->authorize($this->commandOperation($cmd, $cmd->getAuthorizedValues(), $key));

			return;
		}
		foreach ($creation->origins as $origin) {
			$link = $origin['link'];
			$parent = $this->nestedParentOperation($origin['owner'], $link, $attempt);
			$this->execution->authorize($parent);
			$this->execution->authorize($this->commandOperation($cmd, $creation->values, $key, $parent, $link->relation));
		}
	}

	private function commandOperation(
		Command $cmd,
		array $authorizedFields,
		?array $identity,
		?OperationContext $parent = null,
		?string $relation = null,
		bool $checkingWriteResult = false,
	): OperationContext {
		$col = $cmd->getCollection();
		$action = match ($cmd->logicalOperation) {
			ChangeOperation::Create => Action::Create,
			ChangeOperation::Update => Action::Update,
			ChangeOperation::Delete => Action::Delete,
		};

		foreach ($authorizedFields as $name => $value) {
			$field = $col->getField($name);
			if ($field !== null && ! $value instanceof ValueRef) {
				$authorizedFields[$name] = $this->gateway->to(
					StorageRepresentation::class,
					$value,
					PhpRepresentation::class,
					LeafNodeResolution::fromField($field),
				);
			}
		}

		return $this->operation($col, $action, $identity, $authorizedFields, $parent, $relation, $cmd->permission, $checkingWriteResult);
	}

	/** Recovery reads an existing row, including fields the INSERT did not supply. */
	public function authorizeRecovery(Record $row): void
	{
		if ($this->execution === null) {
			return;
		}
		$identity = $row->getKey()?->getValues();
		$operation = $this->operation(
			$row->collection,
			$identity === null ? Action::List : Action::Get,
			$identity,
			[],
			fields: array_keys($row->getFields()),
		);
		$scope = $this->authorizeAndPlan($operation);
		$this->verifyRows($row->collection, $scope, [$this->storage->encode($row->collection, $identity ?? [])]);
	}

	public function forCommand(Command $cmd, array $authorizedFields, ?array $identity = null, bool $checkingWriteResult = false): ScopeContext
	{
		if ($cmd->permission !== null && $this->operationFor($cmd->getCollection(), $cmd->permission) !== $cmd->logicalOperation) {
			$this->deny();
		}
		if ($this->execution === null) {
			return $this->base;
		}
		$identity ??= $cmd->getRecord()?->getKey()?->getValues();
		$operation = $this->commandOperation($cmd, $authorizedFields, $identity, checkingWriteResult: $checkingWriteResult);
		if ($checkingWriteResult) {
			return $this->execution->planner->plan($this->base, [$cmd->getCollection()], $this->execution->user, $operation, $this->execution->authorize);
		}

		return $this->authorizeAndPlan($operation);
	}

	/**
	 * @param non-empty-list<array<string, mixed>> $payloads
	 * @param array<string, mixed> $values Resolved values that will be sent to storage.
	 * @return array{scopes: non-empty-list<ScopeContext>, keys: array<string, mixed>}
	 */
	public function forNestedCreate(
		Command $cmd,
		NestedCreation $creation,
		Attempt $attempt,
		array $payloads,
		array $values,
	): array {
		$sources = $attempt->plan->getSubmittedMutations($cmd);
		if ($cmd->getEndpoints() !== [] || count($creation->origins) !== count($sources)) {
			$this->deny();
		}
		$scopes = [];
		$keys = [];
		foreach ($creation->origins as $origin) {
			$link = $origin['link'];
			if (! in_array($link, $sources, true)) {
				$this->deny();
			}
			$parent = $this->nestedParentOperation($origin['owner'], $link, $attempt);
			$owner = $origin['owner']->getRecord();
			$identity = $owner === null ? null : $this->recordIdentity($owner, $attempt);
			if ($identity === null) {
				$this->deny();
			}
			$parentScope = $this->authorizeAndPlan($parent);
			$this->verifyNestedRow($parent->collection, $parentScope, $identity);

			foreach ($origin['keys'] as $childColumn => $parentColumn) {
				$expected = $identity[$parentColumn] ?? null;
				if ($expected === null || ($values[$childColumn] ?? null) !== $expected) {
					$this->deny();
				}
				$keys[$childColumn] = $expected;
			}

			foreach ($payloads as $payload) {
				$operation = $this->commandOperation($cmd, $payload, null, $parent, $link->relation);
				$scopes[] = $this->authorizeAndPlan($operation);
			}
		}

		return ['scopes' => $scopes, 'keys' => $keys];
	}

	private function nestedParentOperation(ChangeSet $source, RelationLink $link, Attempt $attempt): OperationContext
	{
		$owner = $source->getRecord();
		if ($owner === null) {
			$this->deny();
		}

		return $this->operation(
			$owner->collection,
			$source->operation === ChangeOperation::Create ? Action::Create : Action::Update,
			$this->recordIdentity($owner, $attempt),
			[$link->relation => 'link'],
		);
	}

	/**
	 * Verify both identity and the relationship on the persisted row. This also
	 * catches a database trigger that rewrites a foreign key during INSERT.
	 *
	 * @param array<string, mixed> $columns Canonical key or correlation values by logical field.
	 */
	public function verifyNestedRow(CollectionInterface $collection, ScopeContext $scope, array $columns): void
	{
		$query = $this->visible($collection, $scope);
		foreach ($this->storage->encode($collection, $columns) as $name => $value) {
			$query->where((new ColumnExpr($name, $query->getAlias()))->eq($value));
		}
		if ($query->count() !== 1) {
			$this->deny();
		}
	}

	/** A mismatch under an operation-specific scope should follow the access denial contract. */
	public function hidesWriteTarget(CollectionInterface $collection, ScopeContext $scope): bool
	{
		$base = $this->base->activeForRoot($collection);
		foreach ($scope->activeForRoot($collection) as $predicate) {
			if (! in_array($predicate, $base, true)) {
				return true;
			}
		}

		return false;
	}

	/** Append the required row visibility predicates to a write or readback. */
	public function guard(
		CollectionInterface $col,
		?ScopeContext $scope,
		ConditionList $where,
	): bool {
		if ($scope === null || $scope->activeForRoot($col) === []) {
			return false;
		}
		if (! $col->hasPrimaryKey()) {
			$this->deny();
		}
		$visible = $this->visible($col, $scope);
		$guards = $this->localGuards($visible) ?? [$this->membershipGuard($col, $visible)];
		foreach ($guards as $guard) {
			if (! $where->isEmpty()) {
				$guard = $this->mergeCapturedFilter($col, $where, $guard);
			}
			$where->addItem($guard);
		}

		return true;
	}

	/** Read and write scopes may share a name but differ by operation. Keep the write guard. */
	private function mergeCapturedFilter(CollectionInterface $col, ConditionList $where, ConditionItem $guard): ConditionItem
	{
		$required = $guard->getCondition();
		if (! $required instanceof ComparisonCondition
			|| ! $required->left instanceof ColumnExpr
			|| ! $required->right instanceof LiteralExpr
		) {
			return $guard;
		}

		foreach ($where->getItems() as $item) {
			$filter = $item->getCondition();
			if (! $filter instanceof ComparisonCondition
				|| ! $filter->left instanceof FieldRef
				|| ! $filter->right instanceof LiteralExpr
				|| $filter->operator !== $required->operator
				|| $filter->left->name !== $required->left->name
				|| $filter->right->value !== $required->right->value
				|| $filter->left->qualifier !== SchemaNaming::tableName($this->database->table($col->getTable())->qualifiedName())
			) {
				continue;
			}

			$where->removeWhere(static fn (ConditionItem $entry): bool => $entry === $item);
			$guard = new ConditionItem(
				$required,
				[...$item->getTagSet()->all(), ...$guard->getTagSet()->all()],
				$guard->getMeta() + $item->getMeta(),
			);
		}

		return $guard;
	}

	/** @return ?list<ConditionItem> */
	private function localGuards(SelectBuilder $visible): ?array
	{
		$alias = $visible->getAlias();
		if ($visible->getDerivedSource() !== null || $visible->getJoins() !== [] || $visible->getGroupBy() !== []
			|| ! $visible->havingConditions()->isEmpty() || $visible->getLimit() !== null || $visible->getOffset() !== null
			|| $visible->conditions()->isEmpty()
		) {
			return null;
		}
		$rewrite = new ExprRewriter(
			static fn (ValueExpressionInterface $expression) => $expression instanceof ColumnExpr
				&& $expression->qualifier === $alias
					? new ColumnExpr($expression->name)
					: $expression,
		);
		$guards = [];
		foreach ($visible->conditions()->getItems() as $item) {
			if (! $this->isRowLocal($item->getCondition(), $alias)) {
				return null;
			}
			$item = $rewrite->item($item);
			$guards[] = new ConditionItem($item->getCondition(), [...$item->getTagSet()->all(), 'policy.session'], $item->getMeta());
		}

		return $guards;
	}

	private function membershipGuard(CollectionInterface $col, SelectBuilder $visible): ConditionItem
	{
		$root = $this->database->table($col->getTable());
		$qualifier = SchemaNaming::tableName($root->qualifiedName());
		$alias = strcasecmp($qualifier, 'visible_write_keys') === 0 ? 'visible_write_keys_1' : 'visible_write_keys';
		// DISTINCT keeps the derived source materialized on MySQL when the write targets its underlying table.
		$membership = $visible->asSource($alias)->selectRaw('1');
		foreach ($col->getPrimaryKeyFields() as $field) {
			$membership->where($root->field($field->getColumn())->eq(new ColumnExpr($field->getName(), $alias)));
		}

		return new ConditionItem(new ExistsCondition($membership), 'policy.session');
	}

	private function isRowLocal(ConditionInterface $condition, ?string $qualifier): bool
	{
		$local = static fn (ValueExpressionInterface $value): bool => match (true) {
			$value instanceof ColumnExpr => $value->qualifier === null || $value->qualifier === $qualifier,
			$value instanceof LiteralExpr => $value->value === null || is_scalar($value->value),
			default => false,
		};

		return match (true) {
			$condition instanceof ComparisonCondition => $local($condition->left) && $local($condition->right),
			$condition instanceof NullCondition => $local($condition->expression),
			$condition instanceof InCondition => is_array($condition->values) && $local($condition->expression)
				&& ! in_array(false, array_map($local, $condition->values), true),
			$condition instanceof LogicalCondition => ! in_array(false, array_map(
				fn (ConditionInterface $part): bool => $this->isRowLocal($part, $qualifier),
				$condition->conditions,
			), true),
			$condition instanceof NotCondition => $this->isRowLocal($condition->condition, $qualifier),
			default => false,
		};
	}

	public function requiresDeleteKeys(Command $command): bool
	{
		return $command->getRecord() === null && $this->execution?->authorize === true;
	}

	/** @param list<string> $fields */
	public function authorizeDeleteFields(CollectionInterface $collection, array $fields, ConditionList $where): void
	{
		$scope = $this->execution === null ? $this->base : $this->authorizeAndPlan(
			new OperationContext($collection, Action::List, $this->execution->user, fields: $fields, metadata: $this->metadata),
		);
		// Never narrow a write to satisfy a reader. Require each visibility predicate
		// to already be enforced by the DELETE itself, including its bound values.
		$required = new ConditionList();
		if (! $this->guard($collection, $scope, $required)) {
			return;
		}
		$table = $this->database->table($collection->getTable());
		foreach ($required as $item) {
			$read = $table->select()->where($item->getCondition())->toSql();
			foreach ($where as $candidate) {
				$write = $table->select()->where($candidate->getCondition())->toSql();
				if ($read->sql() === $write->sql() && $read->parameters() === $write->parameters()) {
					continue 2;
				}
			}
			$this->deny();
		}
	}

	/** Validate the actual deleted keys before dispatch or publication.
	 * @param list<array<string, mixed>> $rows
	 */
	public function authorizeDeletedKeys(Command $command, array $rows, Attempt $attempt): void
	{
		if (! $this->requiresDeleteKeys($command)) {
			return;
		}
		$owner = $command->source->getRecord();
		$parent = null;
		$relation = null;
		foreach ($attempt->plan->getSubmittedMutations($command) as $item) {
			if ($owner !== null && $item instanceof RelationReplace) {
				$parent = $this->operation($owner->collection, Action::Update, $this->recordIdentity($owner, $attempt), []);
				$relation = $item->relation;

				break;
			}
		}
		foreach ($rows as $row) {
			$this->execution->authorize($this->commandOperation($command, [], $row, $parent, $relation));
		}
	}

	private function visible(CollectionInterface $col, ScopeContext $scope): SelectBuilder
	{
		$q = new SelectQuery($col, scopeContext: $scope);
		foreach ($col->getPrimaryKey() as $pk) {
			$q->select($q->field($pk));
		}
		$translator = new SelectTranslator($this->database, $this->gateway);

		// Many joined records can represent the same authorized identity.
		return $translator->translate($q)[0]->distinct();
	}

	/** @param non-empty-array<string, array<string, int|string>> $identities */
	private function verifyRelationEndpoints(CollectionInterface $col, array $identities): void
	{
		if (! $col->hasPrimaryKey()) {
			$this->deny();
		}
		$visible = $this->visible($col, $this->base);
		$keyColumns = array_map(
			fn (string $pk) => new ColumnExpr($pk, $visible->getAlias()),
			$col->getPrimaryKeyColumns(),
		);
		foreach (array_chunk($identities, 100, true) as $batch) {
			$matches = [];
			foreach ($batch as $encoded => $identity) {
				$identity = $this->storage->encode($col, $identity);
				$parts = [];
				foreach ($keyColumns as $column) {
					$parts[] = $column->eq($identity[$column->name]);
				}
				$matches[$encoded] = Expr::and(...$parts);
			}
			$probe = $visible->copy()->where(Expr::or(...array_values($matches)));
			if (count($batch) === 1) {
				if ($probe->count() !== 1) {
					$this->deny();
				}

				continue;
			}
			$rows = $probe->select(...$keyColumns)->limit(count($batch) + 1)->fetchAll();
			if ($rows === []) {
				$this->deny();
			}

			$unchecked = $matches;
			foreach ($rows as $row) {
				$decoded = $this->storage->decode($col, $row);
				$tuple = array_map(static fn (string $field) => $decoded[$field] ?? null, $col->getPrimaryKey());
				foreach ($tuple as $value) {
					if (! is_int($value) && ! is_string($value)) {
						$unchecked = $matches;

						break 2;
					}
				}
				$encoded = KeyTuple::encode($tuple);
				if (! isset($unchecked[$encoded])) {
					// A result without an exact identity may belong to any of the predicates.
					$unchecked = $matches;

					break;
				}
				unset($unchecked[$encoded]);
			}
			// Database equality can recognize keys with different collations or scalar types.
			foreach ($unchecked as $match) {
				if ($visible->copy()->where($match)->count() !== 1) {
					$this->deny();
				}
			}
		}
	}

	/** Verify rows using physical columns and storage values. */
	public function verifyRows(CollectionInterface $col, ScopeContext $scope, array $rows): void
	{
		if ($scope->activeForRoot($col) === []) {
			return;
		}
		if (! $rows || ! $col->hasPrimaryKey()) {
			$this->deny();
		}
		$visible = $this->visible($col, $scope);
		foreach (array_chunk($rows, 100) as $batch) {
			$matches = [];
			foreach ($batch as $row) {
				$tuple = [];
				foreach ($col->getPrimaryKeyColumns() as $pk) {
					if (! isset($row[$pk])) {
						$this->deny();
					}
					$tuple[] = (new ColumnExpr($pk, $visible->getAlias()))->eq($row[$pk]);
				}
				$matches[] = Expr::and(...$tuple);
			}
			$probe = $visible->copy()->where(Expr::or(...$matches));
			if ($probe->count() !== count($batch)) {
				$this->deny();
			}
		}
	}
}
