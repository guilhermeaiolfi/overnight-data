<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use InvalidArgumentException;
use ON\Data\Database\DatabaseRepresentation;
use ON\Data\Definition\Collection\CollectionInterface;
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

	public static function column(CollectionInterface $collection, string $fieldName): string
	{
		return $collection->getField($fieldName)?->getColumn()
			?? throw new InvalidArgumentException("Unknown field '{$collection->getName()}.{$fieldName}'.");
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	public function encode(CollectionInterface $collection, array $values): array
	{
		$columns = [];
		foreach ($values as $name => $value) {
			$columns[self::column($collection, $name)] = $this->encodeValue($collection, $name, $value);
		}

		return $columns;
	}

	public function encodeValue(CollectionInterface $collection, string $name, mixed $value): mixed
	{
		Record::assertValue($name, $value);
		if ($value === null) {
			return null;
		}
		$leaf = LeafNodeResolution::fromField($collection->getFields()->get($name));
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
		foreach ($collection->mapRowFromColumns($values) as $name => $value) {
			$field = $collection->getFields()->get($name);
			$fields[$name] = $this->gateway->to(
				DatabaseRepresentation::class,
				$value,
				StorageRepresentation::class,
				LeafNodeResolution::fromField($field),
			);
			Record::assertValue($name, $fields[$name]);
		}

		return $fields;
	}

	/**
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>>
	 */
	public function decodeRows(CollectionInterface $collection, array $rows): array
	{
		return array_map(fn (array $row): array => $this->decode($collection, $row), $rows);
	}

	/**
	 * @param list<string> $fields
	 * @return list<string>
	 */
	public function columns(CollectionInterface $collection, array $fields): array
	{
		return array_values(array_unique(array_map(
			static fn (string $field): string => $field === '*' ? '*' : self::column($collection, $field),
			$fields,
		)));
	}
}
