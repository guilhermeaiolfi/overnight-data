<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Schema\Exception\InvalidSchemaException;

/** A logical field, resolved relative to the current occurrence. */
final readonly class FieldNode implements RepresentationNode
{
	public function __construct(private string|FieldInterface $field, private ?string $as = null)
	{
	}

	public function as(string $alias): self
	{
		$alias = trim($alias);
		if ($alias === '') {
			throw new InvalidArgumentException('Field aliases cannot be empty.');
		}

		return new self($this->field, $alias);
	}

	public function getPath(): string
	{
		return $this->as ?? $this->getFieldPath();
	}

	public function getFieldPath(): string
	{
		return is_string($this->field) ? $this->field : $this->field->getName();
	}

	public function bind(CollectionInterface $collection, ?RelationPath $relationPath, string $path): RepresentationFieldSchema
	{
		$segments = explode('.', $this->getFieldPath());
		$name = array_pop($segments);
		foreach ($segments as $segment) {
			$relation = $collection->getRelation($segment);
			if ($relation === null || $relation->getCardinality()->isMany()) {
				throw new InvalidSchemaException("Expected a to-one source at '{$segment}' for '{$path}'.");
			}
			$collection = (new RelationPath($relation))->resultCollection();
		}

		$source = $segments === [] ? $relationPath?->fieldSource($name) : null;
		if ($relationPath !== null && isset($source['step'])) {
			$collection = $source['collection'];
			$segments = RepresentationSource::pathForStep($relationPath, $source['step']);
		}
		$field = $collection->getField($name);
		if ($field === null || ($this->field instanceof FieldInterface && $this->field !== $field)) {
			throw new InvalidSchemaException("Unknown input '{$name}' for '{$path}'.");
		}

		return new RepresentationFieldSchema($path, $collection, $name, writable: $source['writable'] ?? true, sourcePath: $segments);
	}
}
