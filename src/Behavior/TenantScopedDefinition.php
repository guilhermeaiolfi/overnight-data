<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Exception\RelationException;

final class TenantScopedDefinition extends BehaviorDefinition
{
	public const string REFERENCES = 'data.tenantReferences';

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
}
