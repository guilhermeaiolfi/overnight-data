<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use stdClass;

/** @internal Normalize record arrays before registering any intents. */
final class ArrayInput
{
	/**
	 * @param array<array-key, mixed> $data
	 * @return array{object, RepresentationSchema}
	 */
	public static function prepare(array $data, CollectionInterface|RepresentationSchema $source): array
	{
		$infer = $source instanceof CollectionInterface;
		$schema = $source instanceof CollectionInterface ? RepresentationSchema::forPrimaryKey($source) : $source;
		$schema->assertWritable();

		return [self::record($data, $schema, $infer, '', 0), $schema];
	}

	/** @param array<array-key, mixed> $data */
	private static function record(array $data, RepresentationSchema $schema, bool $infer, string $path, int $depth): object
	{
		if ($depth > 64) {
			throw new InvalidArgumentException("Input is too deeply nested at '$path'.");
		}
		$collection = $schema->getCollection();
		$row = new stdClass();
		foreach ($data as $name => $value) {
			$field = $path . $name;
			if (! is_string($name)) {
				throw new InvalidArgumentException("Expected a named field at '$field'.");
			}
			if ($infer && $collection->hasField($name) && ! $schema->hasField($name)) {
				$schema->addField(new RepresentationFieldSchema($name, $collection, $name));
			}
			if ($schema->hasField($name)) {
				$row->{$name} = $value;

				continue;
			}
			if ($infer && $collection->hasRelation($name) && ! $schema->hasRelation($name)) {
				$target = $collection->getRelation($name)->getCollection();
				$schema->addRelation(new RepresentationRelationSchema(
					$name,
					$collection,
					$name,
					RepresentationSchema::forPrimaryKey($target),
					skipWhenMissing: true,
				));
			}
			if (! $schema->hasRelation($name)) {
				throw new InvalidArgumentException("Unknown input field '$field'.");
			}
			$relation = $schema->getRelation($name);
			if (! is_array($value) || ($relation->isMany() && ! array_is_list($value))) {
				throw new InvalidArgumentException("Invalid relation input at '$field'.");
			}
			$children = [];
			foreach ($relation->isMany() ? $value : [$value] as $index => $item) {
				$childPath = $relation->isMany() ? "$field.$index" : $field;
				if (! is_array($item)) {
					throw new InvalidArgumentException("Expected a record at '$childPath'.");
				}
				$children[] = self::record($item, $relation->getRelatedSchema(), $infer, $childPath . '.', $depth + 1);
			}
			$row->{$name} = $relation->isMany() ? $children : $children[0];
		}

		return $row;
	}
}
