<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ForeignKeySpec;
use ON\Data\Key;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;

/**
 * Enforces multi-tenant isolation through a required `tenant_id` scope, server-owned
 * tenant stamping, forged `tenant_id` rejection, and relation-owned cross-tenant
 * reference validation derived from {@see ForeignKeySpec}s.
 */
final class TenantScoped extends Behavior
{
	public function __construct(
		private readonly TenantResolverInterface $tenants,
		private readonly DataRuntimeProvider $runtime,
	) {
	}

	public function define(Collection $collection, array $options): void
	{
		$type = $options['type'] ?? 'int';
		if (! is_string($type) || trim($type) === '') {
			throw new InvalidArgumentException('TenantScoped type must be a non-empty string.');
		}

		$collection->field('tenant_id', $type)->indexed(true);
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

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		$tenant = $this->tenant($context->user);
		$replaceTenant = false;

		if (array_key_exists('tenant_id', $effect->values)) {
			$incoming = $effect->values['tenant_id'];
			if ($incoming instanceof ValueRef) {
				if (! $this->valueRefResolvesToTenant($incoming, $draft, $tenant)) {
					throw AccessDeniedException::forUser($context->user);
				}
				$replaceTenant = true;
			} elseif ($incoming !== $tenant) {
				throw AccessDeniedException::forUser($context->user);
			}
		}

		$stamped = $effect;
		if ($effect->operation === RowEffectOperation::Insert || $replaceTenant) {
			$stamped = $effect->withValue('tenant_id', $tenant);
			$draft->replace($id, $stamped);
		}

		if ($effect->operation !== RowEffectOperation::Delete) {
			$this->checkReferences($draft, $effect, $stamped, $tenant, $context->user);
		}
	}

	private function checkReferences(
		FlushDraft $draft,
		RowEffect $originalEffect,
		RowEffect $stampedEffect,
		int|string $tenant,
		mixed $user,
	): void {
		$collection = $originalEffect->collection;
		$registry = $collection->getRegistry();
		$existingRowCache = null;

		foreach ($this->referenceSpecsFor($collection) as $spec) {
			$target = $registry->getCollection($spec->referencedCollection);
			if ($target === null || ! BehaviorResolver::has($target, self::class)) {
				continue;
			}

			if (! $this->specTriggered($spec, $originalEffect, $stampedEffect)) {
				continue;
			}

			$resolvedValues = $this->resolveOwningValues(
				$spec,
				$originalEffect,
				$stampedEffect,
				$tenant,
				$user,
				$existingRowCache,
			);
			if ($resolvedValues === null) {
				continue;
			}

			$newTargetRecord = $this->findNewReferencedRecord($resolvedValues);
			if ($newTargetRecord !== null) {
				$this->assertInDraftNewTarget($draft, $spec, $target, $newTargetRecord, $resolvedValues, $tenant, $user);

				continue;
			}

			$concreteValues = $this->resolveConcreteValues($resolvedValues, $draft, $tenant, $user);
			if ($concreteValues === null) {
				continue;
			}

			if ($this->existsInDatabase($target, $spec->referencedFields, $concreteValues, $tenant)) {
				continue;
			}

			if ($this->existsInDraft($draft, $target, $spec->referencedFields, $concreteValues, $tenant)) {
				continue;
			}

			throw AccessDeniedException::forUser($user);
		}
	}

	/**
	 * Collect all deduplicated relation-owned {@see ForeignKeySpec}s whose owning collection
	 * is the given collection, regardless of which side declared the relation or whether
	 * DDL foreign-key constraints are enabled.
	 *
	 * @return list<ForeignKeySpec>
	 */
	private function referenceSpecsFor(CollectionInterface $collection): array
	{
		$collectionName = $collection->getName();
		$registry = $collection->getRegistry();
		$specs = [];
		$seen = [];

		foreach ($registry->getCollections() as $candidate) {
			foreach ($candidate->getRelations() as $relation) {
				foreach ($relation->getForeignKeySpecs() as $spec) {
					if ($spec->owningCollection !== $collectionName) {
						continue;
					}
					if ($spec->owningFields === [] || count($spec->owningFields) !== count($spec->referencedFields)) {
						continue;
					}

					$signature = implode(',', $spec->owningFields)
						. '->'
						. $spec->referencedCollection
						. '('
						. implode(',', $spec->referencedFields)
						. ')';
					if (isset($seen[$signature])) {
						continue;
					}

					$seen[$signature] = true;
					$specs[] = $spec;
				}
			}
		}

		return $specs;
	}

	private function specTriggered(ForeignKeySpec $spec, RowEffect $originalEffect, RowEffect $stampedEffect): bool
	{
		$nonTenantFields = array_values(array_filter(
			$spec->owningFields,
			static fn (string $field): bool => $field !== 'tenant_id',
		));

		if ($nonTenantFields !== []) {
			return array_intersect($nonTenantFields, array_keys($originalEffect->values)) !== [];
		}

		return array_key_exists('tenant_id', $stampedEffect->values);
	}

	/**
	 * Resolve every owning field value for a triggered {@see ForeignKeySpec}.
	 * Returns null when the reference is unlinked (at least one owning field is null).
	 *
	 * @param array<string, mixed>|null $existingRowCache
	 * @return list<mixed>|null
	 */
	private function resolveOwningValues(
		ForeignKeySpec $spec,
		RowEffect $originalEffect,
		RowEffect $stampedEffect,
		int|string $tenant,
		mixed $user,
		?array &$existingRowCache,
	): ?array {
		$values = $stampedEffect->values + ['tenant_id' => $tenant];
		$missing = [];
		foreach ($spec->owningFields as $field) {
			if (array_key_exists($field, $values)) {
				continue;
			}
			if ($originalEffect->record !== null && $originalEffect->record->hasValue($field)) {
				$values[$field] = $originalEffect->record->getValue($field);

				continue;
			}
			if (array_key_exists($field, $originalEffect->uniqueIdentity)) {
				$values[$field] = $originalEffect->uniqueIdentity[$field];

				continue;
			}
			$missing[] = $field;
		}

		if ($missing !== []) {
			if ($originalEffect->operation === RowEffectOperation::Update && $originalEffect->record?->hasKey()) {
				if ($existingRowCache === null) {
					$existingRowCache = $this->loadExistingRow(
						$originalEffect->collection,
						$originalEffect->record->getKey(),
						$tenant,
					);
				}
				if ($existingRowCache === null) {
					throw AccessDeniedException::forUser($user);
				}
				foreach ($missing as $field) {
					if (! array_key_exists($field, $existingRowCache)) {
						throw AccessDeniedException::forUser($user);
					}
					$values[$field] = $existingRowCache[$field];
				}
			} else {
				foreach ($missing as $field) {
					$definition = $originalEffect->collection->getField($field);
					if ($definition !== null && $definition->isNullable()) {
						$values[$field] = null;

						continue;
					}

					throw AccessDeniedException::forUser($user);
				}
			}
		}

		$resolved = [];
		foreach ($spec->owningFields as $field) {
			$value = $values[$field];
			if ($value === null) {
				return null;
			}
			$resolved[] = $value;
		}

		return $resolved;
	}

	/**
	 * @param list<mixed> $resolvedValues
	 */
	private function findNewReferencedRecord(array $resolvedValues): ?RecordSnapshot
	{
		foreach ($resolvedValues as $value) {
			if ($value instanceof ValueRef && $value->getRecord()->isNew()) {
				return $value->getRecord();
			}
		}

		return null;
	}

	/**
	 * Validate a reference whose key(s) point to a brand-new record being inserted in the same draft.
	 *
	 * @param list<mixed> $resolvedValues
	 */
	private function assertInDraftNewTarget(
		FlushDraft $draft,
		ForeignKeySpec $spec,
		CollectionInterface $target,
		RecordSnapshot $newTargetRecord,
		array $resolvedValues,
		int|string $tenant,
		mixed $user,
	): void {
		if ($newTargetRecord->getCollection() !== $target) {
			throw AccessDeniedException::forUser($user);
		}

		$targetEffect = $this->findRecordEffect($draft, $newTargetRecord);
		if ($targetEffect === null || $targetEffect->operation !== RowEffectOperation::Insert) {
			throw AccessDeniedException::forUser($user);
		}

		if (array_key_exists('tenant_id', $targetEffect->values)) {
			$targetTenant = $targetEffect->values['tenant_id'];
			if ($targetTenant instanceof ValueRef) {
				if (! $this->valueRefResolvesToTenant($targetTenant, $draft, $tenant)) {
					throw AccessDeniedException::forUser($user);
				}
			} elseif ($targetTenant !== $tenant) {
				throw AccessDeniedException::forUser($user);
			}
		}

		foreach ($spec->referencedFields as $index => $refField) {
			$value = $resolvedValues[$index];
			if ($value instanceof ValueRef) {
				if ($value->getRecord() === $newTargetRecord && $value->getField() === $refField) {
					continue;
				}
				if ($value->getRecord()->isNew()) {
					throw AccessDeniedException::forUser($user);
				}
				[$resolved, $concrete] = $this->resolveExistingValueRef($value, $draft, $tenant);
				if (! $resolved) {
					throw AccessDeniedException::forUser($user);
				}
				$value = $concrete;
			}

			if (! $this->targetEffectMatchesField($targetEffect, $newTargetRecord, $refField, $value, $draft, $tenant)) {
				throw AccessDeniedException::forUser($user);
			}
		}
	}

	private function targetEffectMatchesField(
		RowEffect $targetEffect,
		RecordSnapshot $targetRecord,
		string $field,
		mixed $expected,
		FlushDraft $draft,
		int|string $tenant,
	): bool {
		if ($field === 'tenant_id') {
			return $expected === $tenant;
		}

		if (array_key_exists($field, $targetEffect->values)) {
			$actual = $targetEffect->values[$field];
			if ($actual instanceof ValueRef) {
				if ($actual->getRecord()->isNew()) {
					return false;
				}
				[$resolved, $concrete] = $this->resolveExistingValueRef($actual, $draft, $tenant);

				return $resolved && $concrete === $expected;
			}

			return $actual === $expected;
		}

		if ($targetRecord->hasValue($field)) {
			return $targetRecord->getValue($field) === $expected;
		}

		return false;
	}

	/**
	 * Resolve all non-new values (including ValueRefs pointing to existing records) to concrete scalars.
	 * Returns null when a referenced existing value resolves to null.
	 *
	 * @param list<mixed> $resolvedValues
	 * @return list<mixed>|null
	 */
	private function resolveConcreteValues(array $resolvedValues, FlushDraft $draft, int|string $tenant, mixed $user): ?array
	{
		$concrete = [];
		foreach ($resolvedValues as $value) {
			if (! $value instanceof ValueRef) {
				$concrete[] = $value;

				continue;
			}

			[$resolved, $resolvedScalar] = $this->resolveExistingValueRef($value, $draft, $tenant);
			if (! $resolved) {
				throw AccessDeniedException::forUser($user);
			}
			if ($resolvedScalar === null) {
				return null;
			}
			$concrete[] = $resolvedScalar;
		}

		return $concrete;
	}

	/**
	 * @param array<string, true> $seen
	 * @return array{0: bool, 1: mixed}
	 */
	private function resolveExistingValueRef(
		ValueRef $ref,
		FlushDraft $draft,
		int|string $tenant,
		array $seen = [],
	): array {
		$record = $ref->getRecord();
		$visitKey = $record->getStateHash() . ':' . $ref->getField();
		if (isset($seen[$visitKey])) {
			return [false, null];
		}
		$seen[$visitKey] = true;

		$effect = $this->findRecordEffect($draft, $record);
		if ($effect !== null && $effect->operation !== RowEffectOperation::Delete && array_key_exists($ref->getField(), $effect->values)) {
			$planned = $effect->values[$ref->getField()];
			if ($planned instanceof ValueRef) {
				if ($planned->getRecord()->isNew()) {
					return [false, null];
				}

				return $this->resolveExistingValueRef($planned, $draft, $tenant, $seen);
			}

			return [true, $planned];
		}

		if ($ref->isResolved()) {
			return [true, $ref->resolve()];
		}

		if ($record->hasValue($ref->getField()) && $record->getValue($ref->getField()) === null) {
			return [true, null];
		}

		if (! $record->isNew() && $record->hasKey()) {
			$target = $record->getCollection();
			$query = $this->runtime->get()->withScopes(ScopeSet::empty())->query($target);
			$query->select($query->field($ref->getField()));
			if (BehaviorResolver::has($target, self::class)) {
				$query->where(x()->eq($query->field('tenant_id'), $tenant));
			}
			$row = $query->fetchOne($record->getKey());
			if ($row !== null && array_key_exists($ref->getField(), $row)) {
				return [true, $row[$ref->getField()]];
			}
		}

		return [false, null];
	}

	/**
	 * @param array<string, true> $seen
	 */
	private function valueRefResolvesToTenant(
		ValueRef $ref,
		FlushDraft $draft,
		int|string $tenant,
		array $seen = [],
	): bool {
		$record = $ref->getRecord();
		$visitKey = $record->getStateHash() . ':' . $ref->getField();
		if (isset($seen[$visitKey])) {
			return false;
		}
		$seen[$visitKey] = true;

		$effect = $this->findRecordEffect($draft, $record);
		if ($effect !== null && $effect->operation !== RowEffectOperation::Delete) {
			if (array_key_exists($ref->getField(), $effect->values)) {
				$planned = $effect->values[$ref->getField()];
				if ($planned instanceof ValueRef) {
					return $this->valueRefResolvesToTenant($planned, $draft, $tenant, $seen);
				}

				return $planned === $tenant;
			}

			if (
				$effect->operation === RowEffectOperation::Insert
				&& $ref->getField() === 'tenant_id'
				&& BehaviorResolver::has($record->getCollection(), self::class)
			) {
				return true;
			}
		}

		if ($ref->isResolved()) {
			return $ref->resolve() === $tenant;
		}

		if (! $record->isNew() && $record->hasKey()) {
			$query = $this->runtime->get()->withScopes(ScopeSet::empty())->query($record->getCollection());
			$row = $query->select($query->field($ref->getField()))->fetchOne($record->getKey());

			return $row !== null && ($row[$ref->getField()] ?? null) === $tenant;
		}

		return false;
	}

	/**
	 * @param list<string> $referencedFields
	 * @param list<mixed> $concreteValues
	 */
	private function existsInDatabase(
		CollectionInterface $target,
		array $referencedFields,
		array $concreteValues,
		int|string $tenant,
	): bool {
		$query = $this->runtime->get()->withScopes(ScopeSet::empty())->query($target);
		$tenantField = $query->field('tenant_id');
		$query->select($tenantField)->where(x()->eq($tenantField, $tenant));
		foreach ($referencedFields as $index => $field) {
			$query->where(x()->eq($query->field($field), $concreteValues[$index]));
		}

		return $query->fetchOne() !== null;
	}

	/**
	 * @param list<string> $referencedFields
	 * @param list<mixed> $concreteValues
	 */
	private function existsInDraft(
		FlushDraft $draft,
		CollectionInterface $target,
		array $referencedFields,
		array $concreteValues,
		int|string $tenant,
	): bool {
		foreach ($draft as $candidate) {
			if ($candidate->collection !== $target || $candidate->operation === RowEffectOperation::Delete) {
				continue;
			}

			if (array_key_exists('tenant_id', $candidate->values)) {
				$candidateTenant = $candidate->values['tenant_id'];
				if ($candidateTenant instanceof ValueRef) {
					if (! $this->valueRefResolvesToTenant($candidateTenant, $draft, $tenant)) {
						continue;
					}
				} elseif ($candidateTenant !== $tenant) {
					continue;
				}
			}

			if ($candidate->operation === RowEffectOperation::Update) {
				$key = $candidate->record?->getKey();
				if ($key === null || ! $this->recordBelongsToTenant($target, $key, $tenant)) {
					continue;
				}
			}

			$matched = true;
			foreach ($referencedFields as $index => $field) {
				$expected = $concreteValues[$index];
				if ($field === 'tenant_id') {
					if ($expected !== $tenant) {
						$matched = false;

						break;
					}

					continue;
				}

				$actualFound = false;
				$actual = null;
				if (array_key_exists($field, $candidate->values)) {
					$actualFound = true;
					$actual = $candidate->values[$field];
				} elseif ($candidate->record !== null && $candidate->record->hasValue($field)) {
					$actualFound = true;
					$actual = $candidate->record->getValue($field);
				}

				if (! $actualFound) {
					$matched = false;

					break;
				}
				if ($actual instanceof ValueRef) {
					if ($actual->getRecord()->isNew()) {
						$matched = false;

						break;
					}
					[$resolved, $resolvedScalar] = $this->resolveExistingValueRef($actual, $draft, $tenant);
					if (! $resolved || $resolvedScalar !== $expected) {
						$matched = false;

						break;
					}

					continue;
				}
				if ($actual !== $expected) {
					$matched = false;

					break;
				}
			}

			if ($matched) {
				return true;
			}
		}

		return false;
	}

	private function recordBelongsToTenant(CollectionInterface $collection, Key $key, int|string $tenant): bool
	{
		$query = $this->runtime->get()->withScopes(ScopeSet::empty())->query($collection);
		$tenantField = $query->field('tenant_id');
		$query->select($tenantField)->where(x()->eq($tenantField, $tenant));

		return $query->fetchOne($key) !== null;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function loadExistingRow(CollectionInterface $collection, Key $key, int|string $tenant): ?array
	{
		$query = $this->runtime->get()->withScopes(ScopeSet::empty())->query($collection);
		$fields = [];
		foreach ($collection->getFields()->getNames() as $fieldName) {
			$fields[] = $query->field($fieldName);
		}
		$query->select(...$fields)->where(x()->eq($query->field('tenant_id'), $tenant));

		return $query->fetchOne($key);
	}

	private function findRecordEffect(FlushDraft $draft, RecordSnapshot $record): ?RowEffect
	{
		foreach ($draft as $candidate) {
			if ($candidate->record === $record) {
				return $candidate;
			}
		}

		return null;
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
