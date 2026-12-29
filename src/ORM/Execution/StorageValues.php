<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\RepresentationInterface;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;

/** @internal Converts values at the database boundary between logical PHP fields and physical storage rows. */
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
			$columns[self::column($collection, $name)] = $value;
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

	/**
	 * @param array<string, mixed> $values
	 * @param class-string<RepresentationInterface> $from
	 * @param class-string<RepresentationInterface> $to
	 * @return array<string, mixed>
	 */
	private function convert(CollectionInterface $collection, array $values, string $from, string $to): array
	{
		foreach ($values as $column => $value) {
			$name = $collection->getFieldNameByColumn($column);
			if ($name === null) {
				unset($values[$column]);
			} else {
				$field = $collection->getFields()->get($name);
				$values[$column] = $this->gateway->to($from, $value, $to, LeafNodeResolution::fromField($field));
			}
		}

		return $values;
	}
}
