<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ForeignKeySpec;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\BeforeExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Hooks;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ValueRef;
use function ON\Data\ORM\Support\collectionFieldColumn;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use WeakMap;

/**
 * Enforces multi-tenant isolation through a required `tenant_id` scope, server-owned
 * tenant stamping, forged `tenant_id` rejection, and relation-owned cross-tenant
 * reference validation derived from {@see ForeignKeySpec}s.
 */
final class TenantScoped extends Behavior implements WriteBehavior
{
	private const REFERENCES = 'data.tenantReferences';

	public function __construct(private readonly TenantResolverInterface $tenants)
	{
	}

	public function define(Collection $collection, array $options): void
	{
		$type = $options['type'] ?? 'int';
		if (! is_string($type) || trim($type) === '') {
			throw new InvalidArgumentException('TenantScoped type must be a non-empty string.');
		}

		$collection->field('tenant_id', $type)->indexed(true);
		$collection->getDefinitions()->removeMetadata(self::REFERENCES);
	}

	public function validate(Collection $collection, array $options): void
	{
		// Index both directions once after key generation, without hydrating unrelated
		// collections in a cached registry on every write.
		$definitions = $collection->getDefinitions();
		if ($definitions->hasMetadata(self::REFERENCES)) {
			return;
		}

		$references = [];
		foreach ($definitions->getCollections() as $source) {
			foreach ($source->getRelations() as $relation) {
				foreach ($relation->getForeignKeySpecs() as $spec) {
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

	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		$tenant = $this->tenant($user);

		return new Scope(
			'tenant',
			static fn (FieldSourceInterface $row) => x()->eq($row->field('tenant_id'), $tenant),
			required: true,
		);
	}

	public function register(Hooks $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$tenantColumn = collectionFieldColumn($collection, 'tenant_id');
		$key = $collection->hasPrimaryKey() ? $collection->getPrimaryKey() : [];
		$references = $this->references($collection);
		$prepared = new WeakMap();
		$hasWriteToValidate = false;
		$fields = ['tenant_id' => true];
		foreach ($references as $reference) {
			$fields += $reference['fields'];
		}

		$hooks->on(CommandHook::Enrich, function (Command $command) use ($user, $tenantColumn, $key, $prepared, &$hasWriteToValidate): void {
			$tenant = $this->tenant($user);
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
			$hasWriteToValidate = $hasWriteToValidate || $command->kind !== ChangeOperation::Delete;
			if ($hasWriteToValidate && $key !== []) {
				$command->returning->add(...$key);
			}
			$prepared[$command] = true;
		});

		$hooks->on(CommandHook::BeforeExecute, function (Command $command, BeforeExecution $before) use ($user, $tenantColumn, $key, $prepared): void {
			if (! isset($prepared[$command]) || ($command->kind !== ChangeOperation::Delete && $key === [])) {
				throw AccessDeniedException::forUser($user);
			}

			$tenant = $this->tenant($user);
			$submitted = array_intersect_key($command->authorizedValues(), [$tenantColumn => true]);
			foreach ([...$submitted, ...$this->tenantValues($command, $tenantColumn)] as $incoming) {
				if ($incoming instanceof ValueRef) {
					$field = collectionFieldColumn($incoming->record->collection, $incoming->fieldName());
					$found = false;
					$value = $before->provisionalField($incoming->record, $field, $found);
					$incoming = $found ? $value : ($incoming->record->has($field) ? $incoming->record->get($field) : null);
				}
				if ($incoming !== $tenant) {
					throw AccessDeniedException::forUser($user);
				}
			}
		});

		$hooks->on(ReportHook::BeforeCommit, function (array $outcomes) use ($collection, $user, $runtime, $key, $references, $fields): void {
			$tenant = $this->tenant($user);
			$keyFields = array_fill_keys($key, true);
			$seen = [];
			// Validate the final state of each row after every scheduled round has run.
			/** @var Outcome $outcome */
			foreach (array_reverse($outcomes) as $outcome) {
				$command = $outcome->command;
				if ($command->collection() !== $collection || ! $outcome->applied()) {
					continue;
				}
				if ($command->kind === ChangeOperation::Delete && $key === []) {
					continue;
				}
				if (count($outcome->rows) !== ($outcome->matchedRows ?? $outcome->affectedRows)) {
					if ($command->kind === ChangeOperation::Delete) {
						continue;
					}

					throw AccessDeniedException::forUser($user);
				}
				foreach ($outcome->rows as $row) {
					$identity = array_intersect_key($collection->mapRowFromColumns($row), $keyFields);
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
					$query = $this->tenantQuery($runtime, $collection, $tenant);
					$query->select(...array_map($query->field(...), array_keys($fields)));
					$values = $query->fetchOne($identity);
					if (! is_array($values)) {
						throw AccessDeniedException::forUser($user);
					}
					foreach ($references as $reference) {
						$this->validateReference($runtime, $reference['target'], $reference['fields'], $values, $tenant, $user);
					}
				}
			}
		});
	}

	/** @return list<mixed> */
	private function tenantValues(Command $command, string $tenantColumn): array
	{
		$values = [];
		foreach ($command->values->all() as $field => $value) {
			if (collectionFieldColumn($command->collection(), $field) === $tenantColumn) {
				$values[] = $value;
			}
		}

		return $values;
	}

	/** @return list<array{target: CollectionInterface, fields: array<string, string>}> */
	private function references(CollectionInterface $collection): array
	{
		$registry = $collection->getRegistry();
		$references = [];
		foreach ($registry->getMetadata(self::REFERENCES, [])[$collection->getName()] ?? [] as $reference) {
			$target = $registry->getCollection($reference['collection']);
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

	/** @param array<string, string> $fields @param array<string, mixed> $values */
	private function validateReference(DataRuntime $runtime, CollectionInterface $target, array $fields, array $values, int|string $tenant, mixed $user): void
	{
		if (in_array(null, array_intersect_key($values, $fields), true)) {
			return;
		}

		$query = $this->tenantQuery($runtime, $target, $tenant);
		$query->select($query->field('tenant_id'));
		foreach ($fields as $owner => $referenced) {
			$query->where(x()->eq($query->field($referenced), $values[$owner]));
		}
		if ($query->fetchOne() === null) {
			throw AccessDeniedException::forUser($user);
		}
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
