<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\DataRuntimeProvider;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Relation\ForeignKeySpec;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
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
	private const REFERENCES = 'data.tenantReferences';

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

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		$tenant = $this->tenant($context->user);
		$hasTenant = array_key_exists('tenant_id', $effect->values);
		if ($hasTenant) {
			$incoming = $effect->values['tenant_id'];
			if ($incoming instanceof ValueRef) {
				// A composite relation may supply the same tenant through its parent.
				$effect = $effect->requireSameValue('tenant_id', $incoming);
			} elseif ($incoming !== $tenant) {
				throw AccessDeniedException::forUser($context->user);
			}
		}

		if ($effect->operation === RowEffectOperation::Insert || $hasTenant) {
			$draft->replace($id, $effect->withValue('tenant_id', $tenant));
		}
	}

	public function beforeCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		if ($write->operation === RowEffectOperation::Delete) {
			return;
		}

		$tenant = $this->tenant($context->user);
		$values = $write->values + $write->identity + $write->uniqueIdentity;
		$insert = $write->operation === RowEffectOperation::Insert;
		if (($insert || array_key_exists('tenant_id', $values)) && ($values['tenant_id'] ?? null) !== $tenant) {
			throw AccessDeniedException::forUser($context->user);
		}
		$values['tenant_id'] = $tenant;

		$registry = $write->collection->getRegistry();
		$references = $registry->getMetadata(self::REFERENCES, [])[$write->collection->getName()] ?? [];
		foreach ($references as $reference) {
			$fields = $reference['fields'];
			if (! $insert && array_intersect_key($fields, $write->values) === []) {
				continue;
			}
			$target = $registry->getCollection($reference['collection']);
			if ($target === null || ! BehaviorResolver::has($target, self::class)) {
				continue;
			}

			// A partial patch or a database default can leave part of a composite
			// reference out of the receipt. Read it on the same transaction.
			$missing = array_keys(array_diff_key($fields, $values));
			if ($missing !== []) {
				$key = $write->getKey() ?? throw AccessDeniedException::forUser($context->user);
				$query = $this->runtime->get()->withoutAuthorization()->withoutBehaviors()->withScopes(ScopeSet::empty())->query($write->collection);
				$query->select(...array_map($query->field(...), $missing))->where(x()->eq($query->field('tenant_id'), $tenant));
				$values += $query->fetchOne($key) ?? throw AccessDeniedException::forUser($context->user);
			}
			if (in_array(null, array_intersect_key($values, $fields), true)) {
				continue;
			}

			$query = $this->runtime->get()->withoutAuthorization()->withoutBehaviors()->withScopes(ScopeSet::empty())->query($target);
			$tenantField = $query->field('tenant_id');
			$query->select($tenantField)->where(x()->eq($tenantField, $tenant));
			foreach ($fields as $owner => $referenced) {
				$query->where(x()->eq($query->field($referenced), $values[$owner]));
			}
			if ($query->fetchOne() === null) {
				throw AccessDeniedException::forUser($context->user);
			}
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
