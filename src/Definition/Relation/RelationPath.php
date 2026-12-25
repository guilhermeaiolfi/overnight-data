<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Field\FieldInterface;

/** Structural path behind one presented relation. Independent of query selection and execution. */
final readonly class RelationPath
{
	/** @var non-empty-list<RelationInterface> */
	public array $steps;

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
	}

	public function hasFixedTarget(): bool
	{
		return $this->steps[array_key_last($this->steps)] instanceof FixedTargetRelationInterface;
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
		if ($this->hasFixedTarget()) {
			$result = $this->resultCollection();
			$collections[spl_object_id($result)] = $result;
		}
		foreach (array_slice($this->steps, 1) as $step) {
			$source = $step->getParent();
			if (! $source instanceof CollectionInterface) {
				throw new RelationException("Expected a source collection for '{$step->getName()}'.");
			}
			$collections[spl_object_id($source)] = $source;
		}

		return array_values($collections);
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

	/** @return array{collection: CollectionInterface, field: FieldInterface, role: ?RelationInterface, writable: bool}|null */
	public function fieldSource(string $name): ?array
	{
		$result = $this->resultCollection();
		$field = $result->getField($name);
		$source = $field === null ? null : ['collection' => $result, 'field' => $field, 'role' => null, 'writable' => true];
		foreach ($this->steps as $step) {
			if (! $step instanceof RelationResultSourceInterface || ($exposed = $step->resolveExposedField($name)) === null) {
				continue;
			}
			if ($source !== null || $result->hasRelation($name)) {
				throw new RelationException("Ambiguous exposed field '{$name}'.");
			}
			$collection = $this->resolveStep($this->indexOf($step))->target;
			if ($collection->getField($name) !== $exposed['field']) {
				throw new RelationException("Unknown exposed field '{$name}' on '{$collection->getName()}'.");
			}
			$source = ['collection' => $collection, 'role' => $step] + $exposed;
		}

		return $source;
	}

	/** Default field source. A selected field may explicitly bind an earlier step. */
	public function resultCollection(): CollectionInterface
	{
		$last = $this->steps[array_key_last($this->steps)];

		$result = RelationTarget::requireFixed($last)->getCollection();
		$root = $this->steps[0];
		if ($root !== $last && $root instanceof FixedTargetRelationInterface && $root->getCollection() !== $result) {
			throw new RelationException("Inconsistent result collection for '{$root->getName()}'.");
		}

		return $result;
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
		$keys = $step->isDynamic() ? $step->getInnerKeys() : $this->resolveStep($index)->keys->getLeftFields();

		return array_values(array_unique([...$step->getResolverFields(), ...$keys]));
	}

	/** @return list<string> Required fields on the final record of a fixed structural path. */
	public function resultFields(): array
	{
		$last = array_key_last($this->steps);
		$step = $this->steps[$last];

		return $step instanceof RelationSchemaResolverInterface && ! $step->isDynamic()
			? $this->observationFields($last) : [];
	}

	public function ownerKeyPairing(): RelationKeyPairing
	{
		$first = $this->steps[0];

		return $first instanceof RelationSchemaResolverInterface && ! $first->isDynamic()
			? $this->resolveStep(0)->keys : RelationTarget::requireFixed($first)->getKeyPairing();
	}

	/** Resolve a step using values of its own source row. */
	public function resolveStep(int $index, ?array $sourceValues = null): RelationSchema
	{
		$step = $this->steps[$index] ?? throw new RelationException("Unknown relation step '{$index}'.");
		if (! $step instanceof RelationSchemaResolverInterface) {
			throw new RelationException("Relation '{$step->getName()}' does not provide a relation schema.");
		}
		if ($sourceValues === null && $step->isDynamic()) {
			throw new RelationException("Relation '{$step->getName()}' requires its source row to resolve the target.");
		}
		$link = $step->resolveSchema($sourceValues ?? []);
		$next = $this->steps[$index + 1] ?? null;
		if ($link->source !== $step->getParent() || ($next !== null && $link->target !== $next->getParent())) {
			throw new RelationException("Disconnected relation path at '{$step->getName()}'.");
		}
		$root = $this->steps[0];
		if ($next === null && $this->hasFixedTarget() && $link->target !== $this->resultCollection()) {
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
		if (! $this->hasFixedTarget()) {
			return [];
		}
		$path = [];
		$many = false;
		foreach ($this->steps as $index => $step) {
			if (! $step instanceof RelationSchemaResolverInterface || $step->isDynamic()
				|| ($step instanceof RelationResultSourceInterface && $step->hasResultFilter())
				|| $step->getWhere() !== [] || $step->getOrderBy() !== []) {
				return [];
			}
			$schema = $this->resolveStep($index);
			$path[] = $schema;
			$many = $many || $schema->cardinality->isMany();
		}

		return $many === $this->steps[0]->getCardinality()->isMany() ? $path : [];
	}
}
