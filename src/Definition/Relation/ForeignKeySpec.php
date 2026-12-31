<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\RelationException;

/**
 * @phpstan-type Constraint array{
 *     owningCollection: string,
 *     owningFields: list<string>,
 *     referencedFields: list<string>,
 *     sources: list<array{label: string, onDelete: ?string, onUpdate: ?string}>
 * }
 */
final readonly class ForeignKeySpec
{
	/**
	 * @param list<string> $owningFields
	 * @param list<string> $referencedFields
	 */
	public function __construct(
		public string $owningCollection,
		public array $owningFields,
		public string $referencedCollection,
		public array $referencedFields,
		public string $sourceLabel,
		public bool $enabled = true,
		public ?ForeignKeyAction $onDelete = null,
		public ?ForeignKeyAction $onUpdate = null,
	) {
	}

	public static function fromSchema(RelationSchema $schema, RelationInterface $relation): self
	{
		$onSource = $schema->referenceSide === ReferenceSide::SOURCE;
		$keys = $onSource ? $schema->keys : $schema->keys->reverse();

		return new self(
			owningCollection: ($onSource ? $schema->source : $schema->target)->getName(),
			owningFields: $keys->getLeftFields(),
			referencedCollection: ($onSource ? $schema->target : $schema->source)->getName(),
			referencedFields: $keys->getRightFields(),
			sourceLabel: $relation->getParent()->getName() . '.' . $relation->getName(),
			enabled: $relation->hasForeignKey(),
			onDelete: $relation->getExplicitOnDelete(),
			onUpdate: $relation->getExplicitOnUpdate(),
		);
	}

	/**
	 * Inverse declarations describe one constraint. Either side can suppress it.
	 *
	 * @internal
	 * @param array<string, CollectionInterface> $collections
	 * @return array<string, list<Constraint>>
	 */
	public static function index(array $collections): array
	{
		$groups = [];
		foreach ($collections as $collection) {
			foreach ($collection->getRelations() as $relation) {
				foreach ($relation->getForeignKeySpecs() as $spec) {
					if (! isset($collections[$spec->owningCollection], $collections[$spec->referencedCollection])) {
						throw new RelationException("Foreign key '{$spec->sourceLabel}' references an unknown collection.");
					}
					if ($spec->owningFields === [] || count($spec->owningFields) !== count($spec->referencedFields)) {
						throw new RelationException("Invalid foreign key field count for '{$spec->sourceLabel}'.");
					}
					$key = json_encode([
						$spec->owningCollection, $spec->owningFields,
						$spec->referencedCollection, $spec->referencedFields,
					], JSON_THROW_ON_ERROR);
					$groups[$key][] = $spec;
				}
			}
		}

		$index = [];
		foreach ($groups as $group) {
			$sources = [];
			foreach ($group as $spec) {
				if (! $spec->enabled) {
					continue 2;
				}
				$sources[] = [
					'label' => $spec->sourceLabel,
					'onDelete' => $spec->onDelete?->value,
					'onUpdate' => $spec->onUpdate?->value,
				];
			}
			$first = $group[0];
			$index[$first->referencedCollection][] = [
				'owningCollection' => $first->owningCollection,
				'owningFields' => $first->owningFields,
				'referencedFields' => $first->referencedFields,
				'sources' => $sources,
			];
		}

		return $index;
	}

	/**
	 * @internal
	 * @param Constraint $constraint
	 */
	public static function resolve(string $referencedCollection, array $constraint): self
	{
		return new self(
			$constraint['owningCollection'],
			$constraint['owningFields'],
			$referencedCollection,
			$constraint['referencedFields'],
			implode(', ', array_column($constraint['sources'], 'label')),
			onDelete: self::resolveAction($constraint, 'onDelete'),
			onUpdate: self::resolveAction($constraint, 'onUpdate'),
		);
	}

	/**
	 * @param Constraint $constraint
	 * @param 'onDelete'|'onUpdate' $key
	 */
	private static function resolveAction(array $constraint, string $key): ForeignKeyAction
	{
		$chosen = null;
		$label = null;
		foreach ($constraint['sources'] as $source) {
			$action = $source[$key];
			if ($action === null) {
				continue;
			}
			if ($chosen !== null && $chosen !== $action) {
				throw new LogicException(sprintf(
					'Conflicting foreign key %s actions on "%s": "%s" declares %s while "%s" declares %s.',
					$key,
					$constraint['owningCollection'],
					$label,
					$chosen,
					$source['label'],
					$action,
				));
			}
			$chosen = $action;
			$label = $source['label'];
		}

		return $chosen === null ? ForeignKeyAction::NO_ACTION : ForeignKeyAction::from($chosen);
	}
}
