<?php

declare(strict_types=1);

namespace ON\Data\Repository;

use Closure;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;

/**
 * Maps requested fields and nested relations to an authorized query selection.
 * Export omits any keys selected only to let the ORM load relations.
 */
final readonly class AuthorizedSelection
{
	/** @var list<string> */
	private array $fields;

	/** @var array<string, self> */
	private array $children;

	public function __construct(
		private OperationContext $context,
		PolicyGate $authorization,
		PolicyResolver $policies,
		bool $authorize = true,
	) {
		$collection = $context->collection;
		$children = [];
		$fields = [];
		foreach ($context->fields as $key => $value) {
			$name = is_int($key) ? $value : $key;
			if (! is_string($name)) {
				throw new InvalidArgumentException('Invalid field or relation selection.');
			}
			if ($name === '*' && is_int($key)) {
				$visible = $collection->getVisibleFields();
				$fields = array_merge($fields, $authorize ? array_intersect($visible, $policies->readableFields($context)) : $visible);

				continue;
			}
			if (is_int($key) && $collection->hasField($name)) {
				$fields[] = $name;

				continue;
			}
			$relation = $collection->getRelation($name);
			if ($relation === null || (! is_int($key) && ! is_array($value))) {
				throw new InvalidArgumentException("Invalid relation selection '$name'.");
			}
			$child = new OperationContext(
				$relation->getCollection(),
				$relation->getCardinality()->isMany() ? Action::List : Action::Get,
				$context->user,
				fields: is_int($key) ? ['*'] : $value,
				parent: $context,
				relation: $name,
			);
			if ($authorize) {
				$authorization->authorize($child);
			}
			$children[$name] = new self($child, $authorization, $policies, $authorize);
		}
		$this->fields = array_values(array_unique($fields));
		$this->children = $children;
	}

	public function getContext(): OperationContext
	{
		return $this->context;
	}

	/**
	 * @return list<string>
	 */
	public function getFields(): array
	{
		return $this->fields;
	}

	/**
	 * @return iterable<CollectionInterface>
	 */
	public function collections(): iterable
	{
		yield $this->context->collection;
		foreach ($this->children as $name => $child) {
			$relation = $this->context->collection->getRelation($name);
			if ($relation !== null) {
				yield from WriteGraph::collectionsForRelation($relation);
			}
			yield from $child->collections();
		}
	}

	public function select(SelectQuery|RelationRef $source): void
	{
		// A relation-only or zero-readable-scalar selection would otherwise retain the query's default star.
		$fields = $this->fields ?: $this->context->collection->getPrimaryKey();
		if ($fields !== []) {
			$source->select(...array_map($source->field(...), $fields));
		} else {
			$source->getSelections()->clearDefault();
		}

		foreach ($this->children as $name => $child) {
			$child->select($source->relation($name));
		}
	}

	/**
	 * Export a hydrated row, stripping any internal keys added for relation correlation.
	 *
	 * @param array<string, mixed> $row
	 * @param (Closure(CollectionInterface, array<string, mixed>): array<string, mixed>)|null $mapScalars
	 * @param (Closure(object, OperationContext): void)|null $onObject
	 * @return array<string, mixed>|object
	 */
	public function export(
		array $row,
		?Closure $mapScalars = null,
		bool $asObject = false,
		?Closure $onObject = null,
	): array|object {
		$scalars = array_intersect_key($row, array_flip($this->fields));
		if ($mapScalars !== null && $scalars !== []) {
			$scalars = $mapScalars($this->context->collection, $scalars);
		}
		$result = $scalars;
		foreach ($this->children as $name => $child) {
			$related = $row[$name] ?? null;
			$result[$name] = match (true) {
				$related === null => null,
				$child->context->operation === Action::List => array_map(
					static fn (array $item): array|object => $child->export($item, $mapScalars, $asObject, $onObject),
					$related,
				),
				default => $child->export($related, $mapScalars, $asObject, $onObject),
			};
		}

		if (! $asObject) {
			return $result;
		}

		$node = (object) $result;
		if ($onObject !== null) {
			$onObject($node, $this->context);
		}

		return $node;
	}
}
