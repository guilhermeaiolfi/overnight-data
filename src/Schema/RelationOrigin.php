<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\ExposesRelationFields;
use ON\Data\Definition\Relation\FixedTargetRelationInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\RelationResolverInputs;
use ON\Data\Definition\Relation\RelationResultSourceInterface;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Definition\Relation\RelationTarget;
use ON\Data\Schema\Exception\InvalidSchemaException;

/** Structural path behind one presented relation. Independent of query selection and execution. */
final readonly class RelationOrigin
{
	/** @var non-empty-list<RelationInterface> */
	public array $steps;

	public function __construct(RelationInterface $relation)
	{
		$steps = [];
		while (true) {
			$id = spl_object_id($relation);
			if (isset($steps[$id])) {
				throw new InvalidSchemaException("Cyclic result origin at '{$relation->getName()}'.");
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

	/** @return list<string> Local source identity within the presented item. */
	public function sourcePath(int $index): array
	{
		if (! isset($this->steps[$index])) {
			throw new InvalidSchemaException("Unknown origin step '{$index}'.");
		}

		return $index === array_key_last($this->steps) ? [] : ['@' . $index];
	}

	/** @param list<string> $path */
	public function isIntermediateSource(array $path): bool
	{
		for ($i = 0; $i < count($this->steps) - 1; ++$i) {
			if ($this->sourcePath($i) === $path) {
				return true;
			}
		}

		return false;
	}

	public function exposedField(string $name, ?string $path = null): ?RepresentationFieldSchema
	{
		$field = null;
		foreach ($this->steps as $index => $step) {
			if (! $step instanceof ExposesRelationFields || ! array_key_exists($name, $step->getExposedFields())) {
				continue;
			}
			if ($field !== null || $this->resultCollection()->hasField($name)) {
				throw new InvalidSchemaException("Ambiguous exposed field '{$name}'.");
			}
			$field = new RepresentationFieldSchema(
				$path ?? $name,
				$this->link($index)->target,
				$name,
				writable: $step->getExposedFields()[$name],
				sourcePath: $this->sourcePath($index),
			);
		}

		return $field;
	}

	/** Default field source. A selected field may explicitly bind an earlier step. */
	public function resultCollection(): CollectionInterface
	{
		$last = $this->steps[array_key_last($this->steps)];

		$result = RelationTarget::requireFixed($last)->getCollection();
		$root = $this->steps[0];
		if ($root !== $last && $root instanceof FixedTargetRelationInterface && $root->getCollection() !== $result) {
			throw new InvalidSchemaException("Inconsistent result collection for '{$root->getName()}'.");
		}

		return $result;
	}

	/** @return list<string> Identity and incoming/outgoing keys for an observed record at this step. */
	public function observationFields(int $index): array
	{
		$link = $this->link($index);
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
		$step = $this->steps[$index] ?? throw new InvalidSchemaException("Unknown origin step '{$index}'.");
		$keys = [];
		if ($step instanceof RelationSchemaResolverInterface) {
			$keys = $step->isDynamic() ? $step->getInnerKeys() : $this->link($index)->keys->getLeftFields();
		}
		$inputs = $step instanceof RelationResolverInputs ? $step->getResolverFields() : [];

		return array_values(array_unique([...$inputs, ...$keys]));
	}

	/** @return list<string> Required fields on the final record of a fixed structural path. */
	public function resultFields(): array
	{
		$last = array_key_last($this->steps);
		$step = $this->steps[$last];

		return $step instanceof RelationSchemaResolverInterface && ! $step->isDynamic()
			? $this->observationFields($last) : [];
	}

	public function firstKeys(): RelationKeyPairing
	{
		$first = $this->steps[0];

		return $first instanceof RelationSchemaResolverInterface && ! $first->isDynamic()
			? $first->resolveSchema()->keys : RelationTarget::requireFixed($first)->getKeyPairing();
	}

	/** Resolve a step using values of its own source row. */
	public function link(int $index, array $values = []): RelationSchema
	{
		$step = $this->steps[$index] ?? null;
		if (! $step instanceof RelationSchemaResolverInterface) {
			throw new InvalidSchemaException('This origin step does not describe a structural link.');
		}
		$link = $step->resolveSchema($values);
		$next = $this->steps[$index + 1] ?? null;
		if ($link->source !== $step->getParent() || ($next !== null && $link->target !== $next->getParent())) {
			throw new InvalidSchemaException("Disconnected result origin at '{$step->getName()}'.");
		}
		$root = $this->steps[0];
		if ($next === null && $this->hasFixedTarget() && $link->target !== $this->resultCollection()) {
			throw new InvalidSchemaException("Result origin does not reach the target of '{$root->getName()}'.");
		}

		return $link;
	}

	/**
	 * Links whose membership can be inferred from record keys alone.
	 * A derived result may have a different cardinality from its underlying links.
	 *
	 * @return list<RelationSchema> Empty when structural navigation would be unsound.
	 */
	public function navigationLinks(): array
	{
		if (! $this->hasFixedTarget()) {
			return [];
		}
		foreach ($this->steps as $step) {
			if (! $step instanceof RelationSchemaResolverInterface || $step->isDynamic()
				|| ($step instanceof RelationResultSourceInterface && $step->hasResultFilter())
				|| $step->getWhere() !== [] || $step->getOrderBy() !== []) {
				return [];
			}
		}
		$links = $this->fixedLinks();
		$many = false;
		foreach ($links as $link) {
			$many = $many || $link->cardinality->isMany();
		}

		return $many === $this->steps[0]->getCardinality()->isMany() ? $links : [];
	}

	/** @return non-empty-list<RelationSchema> All structural steps resolvable without a source row. */
	public function fixedLinks(): array
	{
		$links = [];
		foreach ($this->steps as $index => $step) {
			if (! $step instanceof RelationSchemaResolverInterface || $step->isDynamic()) {
				throw new InvalidSchemaException("Relation '{$step->getName()}' has no fixed structural link.");
			}
			$links[] = $this->link($index);
		}

		return $links;
	}
}
