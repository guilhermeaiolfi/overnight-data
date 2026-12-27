<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use InvalidArgumentException;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Exception\MappingException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Mapping;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;
use WeakMap;

/** Shares shallow-mapped properties across DTOs during one ORM operation. */
final class RepresentationReader
{
	private ConversionGateway $gateway;

	/** @var WeakMap<object, array<array-key, mixed>> */
	private readonly WeakMap $snapshots;

	public function __construct(?ConversionGateway $gateway = null)
	{
		$this->gateway = $gateway ?? Mapping::getDefaultGateway();
		$this->snapshots = new WeakMap();
	}

	/**
	 * @param array<array-key, mixed> $properties
	 * @return array<string, mixed>
	 */
	public static function rootValues(RepresentationSchema $schema, array $properties): array
	{
		foreach ($schema->getSources() as $source) {
			if ($source->isRepresented()) {
				return self::sourceValues($source, $properties);
			}
		}

		return [];
	}

	/**
	 * Read-only paths can identify the record, but cannot supply a write.
	 *
	 * @param array<array-key, mixed> $properties
	 * @return array<string, mixed>
	 */
	public static function sourceValues(RepresentationSource $source, array $properties): array
	{
		$collection = $source->getCollection();
		$values = [];
		foreach ($source->getFields() as $field) {
			$path = $field->getPath();
			$name = $field->getFieldName();
			if (! array_key_exists($path, $properties)
				|| (! $field->isWritable() && ! in_array($name, $collection->getPrimaryKey(), true))) {
				continue;
			}

			$column = $name;
			$value = $properties[$path];
			if (array_key_exists($column, $values) && $values[$column] !== $value
				&& ! (is_object($value) && is_object($values[$column]) && $values[$column] == $value)) {
				throw new InvalidArgumentException("Projection aliases disagree on field '{$name}' of '{$collection->getName()}'.");
			}
			$values[$column] = $value;
		}

		return $values;
	}

	/** Index only declared groups. Literal dotted properties remain literal elsewhere. */
	public function projectionValues(object|array $source, ?RepresentationSchema $schema): array
	{
		$values = is_array($source) ? $source : $this->propertiesOf($source);
		foreach ($schema?->getGroupedPaths() ?? [] as $path => $segments) {
			if (! $schema->hasField($path)) {
				continue;
			}
			unset($values[$path]);
			$value = $values;
			foreach ($segments as $segment) {
				if (is_object($value)) {
					$value = $this->propertiesOf($value);
				}
				if (! is_array($value) || ! array_key_exists($segment, $value)) {
					continue 2;
				}
				$value = $value[$segment];
			}
			$values[$path] = $value;
		}

		return $values;
	}

	/** @return array<array-key, mixed> */
	public function propertiesOf(object $source): array
	{
		if (isset($this->snapshots[$source])) {
			return $this->snapshots[$source];
		}

		$result = map($source, gateway: $this->gateway)->shallow()->to([]);
		if (! is_array($result)) {
			throw new MappingException('Reading representation properties requires an array mapping result.');
		}

		return $this->snapshots[$source] = $result;
	}
}
