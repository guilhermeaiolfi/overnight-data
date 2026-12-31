<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use LogicException;
use ON\Data\Database\Query\SelectExecutor;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Relation\ForeignKeySpec;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Operation\OperationHook;
use ON\Data\Operation\Scoping;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\BeforeCommit;
use ON\Data\ORM\Hook\BeforeExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Expression\RecordLiteral;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Record\ValueRef;
use ON\Database\Query\Write\WriteReadback;

/**
 * Enforces multi-tenant isolation through a required `tenant_id` scope, server-owned
 * tenant stamping, forged `tenant_id` rejection, and relation-owned cross-tenant
 * reference validation derived from {@see ForeignKeySpec}s.
 */
final class TenantScoped extends Behavior
{
	use AppliesToCollections;

	private const LOOKUP_PARAMETER_BUDGET = 900;
	private const LOOKUP_TUPLE_LIMIT = 400;

	private const REFERENCES = 'data.tenantReferences';

	public function __construct(private readonly TenantResolverInterface $tenants)
	{
	}

	private static function defineCollection(Collection $collection, array $options): void
	{
		$type = $options['type'] ?? 'int';
		if (! is_string($type) || trim($type) === '') {
			throw new InvalidArgumentException('TenantScoped type must be a non-empty string.');
		}

		$collection->field('tenant_id', $type)->indexed(true);
		$collection->getDefinitions()->removeMetadata(self::REFERENCES);
	}

	public static function validate(Definitions $definitions, ?Collection $collection, array $options): void
	{
		// Index both directions once after key generation, without hydrating unrelated
		// collections in a cached registry on every write.
		if ($definitions->hasMetadata(self::REFERENCES)) {
			return;
		}

		$references = [];
		foreach ($definitions->getCollections() as $source) {
			foreach ($source->getRelations() as $relation) {
				// Behavior validation runs before the final relation validation pass.
				try {
					$specs = $relation->getForeignKeySpecs();
				} catch (InvalidArgumentException $error) {
					throw new InvalidArgumentException("Invalid foreign key specification for {$source->getName()}.{$relation->getName()}.", 0, $error);
				} catch (LogicException $error) {
					throw new RelationException("Relation '{$source->getName()}.{$relation->getName()}': {$error->getMessage()}", 0, $error);
				}
				foreach ($specs as $spec) {
					if ($spec->owningFields === [] || count($spec->owningFields) !== count($spec->referencedFields)) {
						throw new InvalidArgumentException("Invalid foreign key specification for {$spec->sourceLabel}.");
					}
					$reference = [
						'collection' => $spec->referencedCollection,
						'fields' => array_combine($spec->owningFields, $spec->referencedFields),
					];
					if (! in_array($reference, $references[$spec->owningCollection] ?? [], true)) {
						$references[$spec->owningCollection][] = $reference;
					}
				}
			}
		}
		$definitions->metadata(self::REFERENCES, $references);
	}

	#[On(OperationHook::Scope)]
	public function filter(CollectionInterface $collection, Scoping $scope): Scope
	{
		$tenant = $this->tenant($scope->getUser());

		return new Scope(
			'tenant',
			static fn (FieldSourceInterface $row) => x()->eq($row->field('tenant_id'), $tenant),
			required: true,
		);
	}

	#[On(CommandHook::Enrich)]
	public function enrich(Command $command, Enrichment $scope): void
	{
		$runtime = $scope->getRuntime();
		$user = $scope->getUser();
		$collection = $command->getCollection();
		$tenantColumn = 'tenant_id';
		$key = $collection->hasPrimaryKey() ? $collection->getPrimaryKey() : [];
		$tenant = $runtime->getGateway()->to(
			PhpRepresentation::class,
			$this->tenant($user),
			StorageRepresentation::class,
			LeafNodeResolution::fromField(
				$collection->getFields()->get($tenantColumn),
			)
		);
		$incomingValues = $this->tenantValues($command, $tenantColumn);
		foreach ($incomingValues as $incoming) {
			if (! $incoming instanceof ValueRef && $incoming !== $tenant) {
				throw AccessDeniedException::forUser($user);
			}
		}

		if ($command->kind === ChangeOperation::Create) {
			// Keep a relation's ValueRef intact so its dependency is still visible to planning.
			if ($incomingValues === []) {
				$command->values->set($tenantColumn, $tenant);
			}
		}

		// Request DELETE keys only after seeing a write that may need final-state validation.
		if ($command->kind !== ChangeOperation::Delete) {
			$scope->metadata(self::class, true, $collection);
		}
		if ($scope->getMetadata(self::class, false, $collection) && $key !== []) {
			$command->returning->add(...$key);
		}
		$scope->metadata(self::class, [], $command);
	}

	#[On(CommandHook::BeforeExecute)]
	public function check(Command $command, BeforeExecution $scope): void
	{
		$runtime = $scope->getRuntime();
		$user = $scope->getUser();
		$collection = $command->getCollection();
		$tenantColumn = 'tenant_id';
		$key = $collection->hasPrimaryKey() ? $collection->getPrimaryKey() : [];
		if ($scope->getMetadata(self::class, null, $command) === null || ($command->kind !== ChangeOperation::Delete && $key === [])) {
			throw AccessDeniedException::forUser($user);
		}

		// Execution order can differ from enrichment order. An individual DELETE
		// already targets one exact key, including keys generated in this flush.
		if ($command->kind === ChangeOperation::Delete && ($record = $command->getRecord()) !== null) {
			$scope->metadata(self::class, $scope->getResult($record)->getKey()?->getValues() ?? [], $command);
		}

		$tenant = $runtime->getGateway()->to(
			PhpRepresentation::class,
			$this->tenant($user),
			StorageRepresentation::class,
			LeafNodeResolution::fromField(
				$collection->getFields()->get($tenantColumn),
			)
		);
		$submitted = array_intersect_key($command->getAuthorizedValues(), [$tenantColumn => true]);
		foreach ([...$submitted, ...$this->tenantValues($command, $tenantColumn)] as $incoming) {
			if ($incoming instanceof ValueRef) {
				$incoming = $scope->resolve($incoming);
			}
			if ($incoming !== $tenant) {
				throw AccessDeniedException::forUser($user);
			}
		}
	}

	/** @param list<Outcome> $outcomes */
	#[On(ReportHook::BeforeCommit)]
	public function checkReferences(array $outcomes, BeforeCommit $scope): void
	{
		$runtime = $scope->getRuntime();
		$user = $scope->getUser();
		$collection = $scope->getCollection();
		$key = $collection->hasPrimaryKey() ? $collection->getPrimaryKey() : [];
		$references = $this->references($collection);
		$fields = [];
		foreach ($references as $reference) {
			$fields += $reference['fields'];
		}
		$tenant = $this->tenant($user);
		$keyFields = array_fill_keys($key, true);
		$seen = [];
		$pending = [];
		$readback = WriteReadback::Standard;
		// Validate the final state of each row after every scheduled round has run.
		/** @var Outcome $outcome */
		foreach (array_reverse($outcomes) as $outcome) {
			$command = $outcome->command;
			if ($command->getCollection() !== $collection || ! $outcome->applied()) {
				continue;
			}
			if ($command->kind === ChangeOperation::Delete && $key === []) {
				continue;
			}
			if ($command->kind === ChangeOperation::Update && $command->getRecord() === null) {
				$readback = $runtime->database()->dialect()->getWriteReadback();
			}
			$rows = $outcome->getRows();
			$prepared = $scope->getMetadata(self::class, [], $command);
			if ($command->kind === ChangeOperation::Delete && $outcome->affectedRows === 1 && ! empty($prepared)) {
				$rows = [($rows[0] ?? []) + $prepared];
			}
			if (count($rows) !== ($outcome->matchedRows ?? $outcome->affectedRows)) {
				if ($command->kind === ChangeOperation::Delete) {
					continue;
				}

				throw AccessDeniedException::forUser($user);
			}
			foreach ($rows as $row) {
				$identity = array_intersect_key($row, $keyFields);
				if (count($identity) !== count($key) || in_array(null, $identity, true)) {
					throw AccessDeniedException::forUser($user);
				}
				$identity = array_replace($keyFields, $identity);
				$token = serialize($identity);
				if (isset($seen[$token])) {
					continue;
				}
				$seen[$token] = true;
				if ($command->kind === ChangeOperation::Delete) {
					continue;
				}
				$pending[] = $identity;
			}
		}

		if ($pending === []) {
			return;
		}
		$targets = [];
		foreach ($this->validateTuples($readback, $runtime, $collection, $pending, array_keys($fields), $tenant, $user) as $values) {
			foreach ($references as $reference) {
				$referenceValues = array_intersect_key($values, $reference['fields']);
				if (count($referenceValues) !== count($reference['fields'])) {
					throw AccessDeniedException::forUser($user);
				}
				if (in_array(null, $referenceValues, true)) {
					continue;
				}

				$tuple = [];
				foreach ($reference['fields'] as $owner => $referenced) {
					$tuple[$referenced] = $referenceValues[$owner];
				}
				$target = $reference['target'];
				if (count($tuple) !== count($referenceValues)) {
					// A custom spec can require several owner fields to match the same target field.
					$query = $this->tenantQuery($runtime, $target, $tenant);
					$query->select($query->field('tenant_id'));
					foreach ($reference['fields'] as $owner => $referenced) {
						$query->where(x()->eq($query->field($referenced), new RecordLiteral($referenceValues[$owner])));
					}
					$executor = new SelectExecutor($runtime->database(), $runtime->getGateway());
					if ($executor->fetchForVerification($query->limit(1), $readback) === []) {
						throw AccessDeniedException::forUser($user);
					}

					continue;
				}
				ksort($tuple);
				$group = serialize([$target->getName(), array_keys($tuple)]);
				$targets[$group]['collection'] = $target;
				$targets[$group]['tuples'][serialize($tuple)] = $tuple;
			}
		}

		foreach ($targets as $target) {
			$this->validateTuples($readback, $runtime, $target['collection'], array_values($target['tuples']), [], $tenant, $user);
		}
	}

	/** @return list<mixed> */
	private function tenantValues(Command $command, string $tenantColumn): array
	{
		return $command->values->has($tenantColumn) ? [$command->values->get($tenantColumn)] : [];
	}

	/** @return list<array{target: CollectionInterface, fields: array<string, string>}> */
	private function references(CollectionInterface $collection): array
	{
		$registry = $collection->getRegistry();
		$references = [];
		foreach ($registry->getMetadata(self::REFERENCES, [])[$collection->getName()] ?? [] as $reference) {
			$target = $registry->resolveCollection($reference['collection']);
			if ($target !== null && BehaviorResolver::has($target, self::class)) {
				$references[] = ['target' => $target, 'fields' => $reference['fields']];
			}
		}

		return $references;
	}

	private function tenantQuery(DataRuntime $runtime, CollectionInterface $collection, int|string $tenant): SelectQuery
	{
		$query = $runtime->query($collection);

		return $query->where(x()->eq($query->field('tenant_id'), $tenant));
	}

	/**
	 * @param list<array<string, mixed>> $tuples
	 * @param list<string> $fields Additional logical fields to read from the matching rows.
	 * @return list<array<string, mixed>>
	 */
	private function validateTuples(
		WriteReadback $readback,
		DataRuntime $runtime,
		CollectionInterface $collection,
		array $tuples,
		array $fields,
		int|string $tenant,
		mixed $user,
	): array {
		if ($tuples === []) {
			return [];
		}

		$keys = array_keys($tuples[0]);
		// Leave one parameter for the tenant and limit the depth of composite predicates.
		$batchSize = min(self::LOOKUP_TUPLE_LIMIT, intdiv(self::LOOKUP_PARAMETER_BUDGET - 1, count($keys)));
		if ($batchSize === 0) {
			throw AccessDeniedException::forUser($user);
		}

		$executor = new SelectExecutor($runtime->database(), $runtime->getGateway());
		$validated = [];
		foreach (array_chunk($tuples, $batchSize) as $batch) {
			$query = $this->tenantQuery($runtime, $collection, $tenant);
			if ($fields !== []) {
				$query->select(...array_map($query->field(...), $fields));
			}

			$aliases = [];

			foreach ($keys as $key) {
				$field = $query->field($key);
				$alias = '__tenant_lookup_' . count($aliases);
				while (in_array($alias, $fields, true) || in_array($alias, $aliases, true)) {
					$alias .= '_';
				}
				$aliases[$key] = $alias;

				// Keep the database value for matching. Decoding may collapse distinct storage values.
				$query->select($field->as($alias));
			}

			if (count($keys) === 1) {
				$query->where(x()->in($query->field($keys[0]), array_map(static fn (mixed $key) => new RecordLiteral($key), array_column($batch, $keys[0]))));
			} else {
				$query->where(x()->or(...array_map(fn (array $tuple) => $this->tupleCondition($query, $tuple), $batch)));
			}

			$matches = [];
			foreach ($executor->fetchForVerification($query, $readback, array_values($aliases)) as $row) {
				$stored = array_intersect_key($row, array_flip($aliases));
				if (count($stored) !== count($keys)) {
					throw AccessDeniedException::forUser($user);
				}
				$matches[serialize(array_map(static fn (string $alias) => $stored[$alias], $aliases))] = $row;
			}
			if ($matches === []) {
				throw AccessDeniedException::forUser($user);
			}

			foreach ($batch as $tuple) {
				$row = $matches[serialize($tuple)] ?? null;
				if ($row === null) {
					// Collations and driver types can match in SQL without strict PHP equality.
					$query = $this->tenantQuery($runtime, $collection, $tenant);
					$query->select(...array_map($query->field(...), $fields ?: ['tenant_id']));
					$query->where($this->tupleCondition($query, $tuple))->limit(1);
					$row = $executor->fetchForVerification($query, $readback)[0] ?? null;
					if (! is_array($row)) {
						throw AccessDeniedException::forUser($user);
					}
				}
				if ($fields !== []) {
					$validated[] = $row;
				}
			}
		}

		return $validated;
	}

	/** @param array<string, mixed> $tuple */
	private function tupleCondition(SelectQuery $query, array $tuple): ConditionInterface
	{
		$conditions = [];
		foreach ($tuple as $field => $value) {
			$conditions[] = x()->eq($query->field($field), new RecordLiteral($value));
		}

		return x()->and(...$conditions);
	}

	private function tenant(mixed $user): int|string
	{
		$tenant = $this->tenants->resolve($user);
		if ($tenant === null || $tenant === '') {
			throw AccessDeniedException::forUser($user);
		}

		return $tenant;
	}
}
