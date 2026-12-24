<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\RepresentationInterface;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;

/** @internal Converts values at the database boundary while preserving physical column names. */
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
		return $this->convert($collection, $values, PhpRepresentation::class, StorageRepresentation::class);
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	public function decode(CollectionInterface $collection, array $values): array
	{
		return $this->convert($collection, $values, StorageRepresentation::class, PhpRepresentation::class);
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
			if ($field !== null && $field->getColumn() === $column) {
				$values[$column] = $this->gateway->to($from, $value, $to, LeafNodeResolution::fromField($field));
			}
		}

		return $values;
	}
}
