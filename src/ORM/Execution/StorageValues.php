<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\RepresentationInterface;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use function ON\Data\ORM\Support\collectionFieldColumn;
use function ON\Data\Record\expandFieldAliases;

/** @internal Converts values at the database boundary between logical PHP fields and physical storage rows. */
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
		expandFieldAliases($collection, $values);
		$columns = [];
		foreach ($values as $name => $value) {
			$columns[collectionFieldColumn($collection, $name)] = $value;
		}

		return $this->convert($collection, $columns, PhpRepresentation::class, StorageRepresentation::class);
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	public function decode(CollectionInterface $collection, array $values): array
	{
		return $collection->mapRowFromColumns($this->convert($collection, $values, StorageRepresentation::class, PhpRepresentation::class));
	}

	/**
	 * @param list<string> $fields
	 * @return list<string>
	 */
	public function columns(CollectionInterface $collection, array $fields): array
	{
		return array_values(array_unique(array_map(
			static fn (string $field): string => $field === '*' ? '*' : collectionFieldColumn($collection, $field),
			$fields,
		)));
	}

	/**
	 * @param array<string, mixed> $values
	 * @param class-string<RepresentationInterface> $from
	 * @param class-string<RepresentationInterface> $to
	 * @return array<string, mixed>
	 */
	private function convert(CollectionInterface $collection, array $values, string $from, string $to): array
	{
		foreach ($values as $column => $value) {
			$field = $collection->getField($collection->getFieldNameByColumn($column));
			if ($field === null || $field->getColumn() !== $column) {
				unset($values[$column]);
			} else {
				$values[$column] = $this->gateway->to($from, $value, $to, LeafNodeResolution::fromField($field));
			}
		}

		return $values;
	}
}
