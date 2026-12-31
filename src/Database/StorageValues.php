<?php

declare(strict_types=1);

namespace ON\Data\Database;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Record\Record;

/** @internal Converts values at the database boundary between logical record fields and physical storage rows. */
final readonly class StorageValues
{
	public function __construct(private ConversionGateway $gateway)
	{
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	public function encode(CollectionInterface $collection, array $values): array
	{
		$columns = [];
		foreach ($values as $name => $value) {
			$field = $collection->getFields()->get($name);
			$columns[$field->getColumn()] = $this->encodeValue($field, $value);
		}

		return $columns;
	}

	public function encodeValue(FieldInterface $field, mixed $value): mixed
	{
		Record::assertValue($field->getName(), $value);
		if ($value === null) {
			return null;
		}
		$leaf = LeafNodeResolution::fromField($field);
		$manager = $this->gateway->getMapperManager();
		$type = $manager->resolveFieldType($leaf);
		if ($type !== null && $manager->resolveFieldTypeCodec($type, DatabaseRepresentation::class) !== $manager->resolveFieldTypeCodec($type, StorageRepresentation::class)) {
			return $this->gateway->to(StorageRepresentation::class, $value, DatabaseRepresentation::class, $leaf);
		}

		return $value;
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	public function decode(CollectionInterface $collection, array $values): array
	{
		$fields = [];
		foreach ($values as $column => $value) {
			$name = $collection->getFieldNameByColumn((string) $column);
			if ($name !== null) {
				$fields[$name] = $this->decodeValue($collection->getFields()->get($name), $value);
			}
		}

		return $fields;
	}

	public function decodeValue(FieldInterface $field, mixed $value): mixed
	{
		$value = $this->gateway->to(DatabaseRepresentation::class, $value, StorageRepresentation::class, LeafNodeResolution::fromField($field));
		Record::assertValue($field->getName(), $value);

		return $value;
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	public function decodeRows(CollectionInterface $collection, array $rows): array
	{
		return array_map(fn (array $row): array => $this->decode($collection, $row), $rows);
	}
}
