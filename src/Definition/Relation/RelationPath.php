<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\RelationException;

/** Structural path behind one presented relation. Independent of query selection and execution. */
final readonly class RelationPath
{
	/** @var non-empty-list<RelationInterface> */
	public array $steps;

	/** Null until a source row determines the destination. */
	public ?CollectionInterface $destination;

	public function __construct(RelationInterface $relation)
	{
		$steps = [];
		while (true) {
			$id = spl_object_id($relation);
			if (isset($steps[$id])) {
				throw new RelationException("Cyclic relation path at '{$relation->getName()}'.");
			}
			$steps[$id] = $relation;
			if (! $relation instanceof RelationResultSourceInterface || ($next = $relation->getResultRelation()) === null) {
				break;
			}
			$relation = $next;
		}
		$this->steps = array_values($steps);
		$this->destination = match (true) {
			$relation instanceof RelationSchemaResolverInterface && $relation->getResolverFields() !== [] => null,
			$relation instanceof FixedTargetRelationInterface => $relation->getCollection(),
			$relation instanceof RelationSchemaResolverInterface => $relation->resolveSchema()->target,
			default => null,
		};
		$root = $this->steps[0];
		if ($this->destination !== null && $root !== $relation && $root instanceof FixedTargetRelationInterface && $root->getCollection() !== $this->destination) {
			throw new RelationException("Inconsistent result collection for '{$root->getName()}'.");
		}
	}

	public function getSource(): CollectionInterface
	{
		$source = $this->steps[0]->getParent();

		return $source instanceof CollectionInterface ? $source : throw new RelationException('Expected a source collection.');
	}

	/**
	 * A scope on the destination or any intermediate collection can restrict membership.
	 * Dynamic destinations join the read operation once a source row resolves them.
	 *
	 * @return list<CollectionInterface>
	 */
	public function membershipCollections(): array
	{
		$collections = [];
		if ($this->destination !== null) {
			$collections[spl_object_id($this->destination)] = $this->destination;
		}
		foreach ($this->resultLinks() as $step) {
			$source = $step->getParent();
			if (! $source instanceof CollectionInterface) {
				throw new RelationException("Expected a source collection for '{$step->getName()}'.");
			}
			$collections[spl_object_id($source)] = $source;
		}

		return array_values($collections);
	}

	/** @return list<RelationInterface> Links from the first record to the represented destination. */
	public function resultLinks(): array
	{
		return array_slice($this->steps, 1);
	}

	/** @param list<RelationInterface> $links
	 * @return list<string>
	 */
	public static function names(array $links): array
	{
		return array_map(static fn (RelationInterface $step) => $step->getName(), $links);
	}

	/** @return list<string> Item-relative path to a specific step. */
	public function sourcePath(RelationInterface $role): array
	{
		return self::names(array_slice($this->steps, 1, $this->indexOf($role)));
	}

	public function isIntermediate(RelationInterface $role): bool
	{
		return $this->indexOf($role) !== array_key_last($this->steps);
	}

	public function indexOf(RelationInterface $role): int
	{
		$index = array_search($role, $this->steps, true);

		return $index === false ? throw new RelationException("Unknown structural role '{$role->getName()}'.") : $index;
	}

	/** @return list<string> Identity and incoming/outgoing keys for an observed record at this step. */
	public function observationFields(int $index): array
	{
		$link = $this->resolveStep($index);
		$target = $link->target;
		$outgoing = isset($this->steps[$index + 1]) ? $this->inputFields($index + 1) : [];

		return array_values(array_unique([
			...($target->hasPrimaryKey() ? $target->getPrimaryKey() : []),
			...$link->keys->getRightFields(),
			...$outgoing,
		]));
	}

	/** @return list<string> Correlation and resolution inputs, including dynamic discriminators. */
	public function inputFields(int $index = 0): array
	{
		$step = $this->steps[$index] ?? throw new RelationException("Unknown relation step '{$index}'.");
		if (! $step instanceof RelationSchemaResolverInterface) {
			return [];
		}
		$fields = $step->getResolverFields();

		return $fields === [] ? $this->resolveStep($index)->keys->getLeftFields()
			: array_values(array_unique([...$fields, ...$step->getInnerKeys()]));
	}

	/** @return list<string> Required fields on the final record of a fixed structural path. */
	public function resultFields(): array
	{
		$last = array_key_last($this->steps);

		return $this->destination === null || ! $this->steps[$last] instanceof RelationSchemaResolverInterface
			? [] : $this->observationFields($last);
	}

	public function ownerKeyPairing(): RelationKeyPairing
	{
		return $this->fixedStep()?->keys ?? RelationTarget::requireFixed($this->steps[0])->getKeyPairing();
	}

	/** A structural link available without reading a source row. */
	public function fixedStep(int $index = 0): ?RelationSchema
	{
		$step = $this->steps[$index] ?? throw new RelationException("Unknown relation step '{$index}'.");

		return $step instanceof RelationSchemaResolverInterface && $step->getResolverFields() === []
			? $this->resolveStep($index) : null;
	}

	/** Resolve a step using values of its own source row. */
	public function resolveStep(int $index, ?array $sourceValues = null): RelationSchema
	{
		$step = $this->steps[$index] ?? throw new RelationException("Unknown relation step '{$index}'.");
		if (! $step instanceof RelationSchemaResolverInterface) {
			throw new RelationException("Relation '{$step->getName()}' does not provide a relation schema.");
		}
		if ($sourceValues === null && $step->getResolverFields() !== []) {
			throw new RelationException("Relation '{$step->getName()}' requires its source row to resolve the target.");
		}
		$link = $step->resolveSchema($sourceValues ?? []);
		$next = $this->steps[$index + 1] ?? null;
		if ($link->source !== $step->getParent() || ($next !== null && $link->target !== $next->getParent())) {
			throw new RelationException("Disconnected relation path at '{$step->getName()}'.");
		}
		$root = $this->steps[0];
		if ($next === null && $this->destination !== null && $link->target !== $this->destination) {
			throw new RelationException("Relation path does not reach the target of '{$root->getName()}'.");
		}

		return $link;
	}

	/**
	 * Links whose membership can be inferred from record keys alone.
	 * A derived result may have a different cardinality from its underlying links.
	 *
	 * @return list<RelationSchema> Empty when structural navigation would be unsound.
	 */
	public function navigationPath(): array
	{
		if ($this->destination === null) {
			return [];
		}
		$path = [];
		$many = false;
		foreach ($this->steps as $index => $step) {
			if (($step instanceof RelationResultSourceInterface && $step->hasResultFilter())
				|| $step->getWhere() !== [] || $step->getOrderBy() !== []) {
				return [];
			}
			$schema = $this->fixedStep($index);
			if ($schema === null) {
				return [];
			}
			$path[] = $schema;
			$many = $many || $schema->cardinality->isMany();
		}

		return $many === $this->steps[0]->getCardinality()->isMany() ? $path : [];
	}
}
