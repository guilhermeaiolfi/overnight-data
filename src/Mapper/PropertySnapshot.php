<?php

declare(strict_types=1);

namespace ON\Data\Mapper;

use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\Mapper\ArrayMapperOptions;
use ON\Data\Mapper\Policy\RejectUnknownKeysPolicy;
use ON\Data\Mapper\Writer\ObjectWriter;
use WeakMap;

/** @internal Shallow mapped values for one operation. Writes invalidate the snapshot of the object being updated. */
final class PropertySnapshot
{
	private readonly ConversionGateway $gateway;
	private readonly MapperManager $manager;
	private ?MappingOptions $options = null;

	/** @var WeakMap<object, array<array-key, mixed>> */
	private readonly WeakMap $snapshots;

	public function __construct(?ConversionGateway $gateway = null)
	{
		$this->gateway = $gateway ?? Mapping::getDefaultGateway();
		$this->manager = $this->gateway->getMapperManager();
		$this->snapshots = new WeakMap();
	}

	private function writeOptions(): MappingOptions
	{
		return $this->options ??= new MappingOptions(
			$this->gateway,
			arguments: [new ArrayMapperOptions(expandDottedKeys: false)],
			shallow: true,
			unknownKeyPolicy: new RejectUnknownKeysPolicy(),
		);
	}

	/** @param array<string, non-empty-list<string>> $paths Explicit nested paths. Other keys stay literal. */
	public function read(object|array $source, array $paths = []): array
	{
		$values = is_array($source) ? $source : $this->propertiesOf($source);
		foreach ($paths as $path => $segments) {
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
	private function propertiesOf(object $source): array
	{
		if (isset($this->snapshots[$source])) {
			return $this->snapshots[$source];
		}

		$result = map($source, gateway: $this->gateway)->shallow()->to([]);
		if (! is_array($result)) {
			throw new MappingException('Reading object properties requires an array mapping result.');
		}

		return $this->snapshots[$source] = $result;
	}

	/** @param list<string> $segments */
	public function isUninitialized(object $dto, string $path, array $segments): bool
	{
		[$owner, $name, $offsets] = $this->destination($dto, $path, $segments);
		if ($owner === null || $offsets !== []) {
			return false;
		}

		return $this->manager->properties($owner)->output($name)?->isInitialized($owner) === false;
	}

	/** @param list<string> $segments */
	public function isReadonly(object $dto, string $path, array $segments = []): bool
	{
		[$owner, $name] = $this->destination($dto, $path, $segments);

		return $owner !== null && $this->manager->properties($owner)->output($name)?->isReadOnly()
			&& $this->manager->resolveWriter($owner, $this->writeOptions()) instanceof ObjectWriter;
	}

	public function allowsNull(object $dto, string $name): bool
	{
		return $this->manager->properties($dto)->output($name)?->getType()?->allowsNull() !== false
			|| ! $this->manager->resolveWriter($dto, $this->writeOptions()) instanceof ObjectWriter;
	}

	/** @param list<string> $segments */
	public function checkedValue(object $dto, string $path, mixed $value, array $segments): mixed
	{
		[$owner, $name, $offsets] = $this->destination($dto, $path, $segments);
		if ($owner === null) {
			return $value;
		}
		$writer = $this->manager->resolveWriter($owner, $this->writeOptions());
		if (! $writer instanceof ObjectWriter) {
			return $value;
		}
		$properties = $this->manager->properties($owner);
		$properties->inputForOutput($name);
		$property = $properties->output($name);

		return $property !== null && $offsets === [] ? $writer->checkedValue($properties, $property, $value) : $value;
	}

	/** @param list<string> $segments */
	public function write(object $dto, string $path, mixed $value, array $segments = []): void
	{
		[$owner, $name, $offsets] = $this->destination($dto, $path, $segments);
		if ($owner === null) {
			throw new MappingException("Cannot resolve mapped path '{$path}'.");
		}
		if ($offsets !== []) {
			$value = self::replace($this->propertiesOf($owner)[$name], $offsets, $value);
		}

		$options = $this->writeOptions();
		$input = $this->manager->resolveWriter($owner, $options) instanceof ObjectWriter
			? $this->manager->properties($owner)->inputForOutput($name)
			: $name;
		if ($this->manager->map([$input => $value], $owner, $options) !== $owner) {
			throw new MappingException("Writer did not update the existing object at '{$path}'.");
		}
		unset($this->snapshots[$owner]);
	}

	/**
	 * A nested object owns its own properties. An array belongs to the last object on the path.
	 * @param list<string> $segments
	 * @return array{?object, string, list<string>}
	 */
	private function destination(object $owner, string $name, array $segments): array
	{
		$current = $owner;
		$offsets = [];
		foreach ($segments as $segment) {
			if (is_object($current)) {
				$owner = $current;
				$name = $segment;
				$offsets = [];
				$current = $this->propertiesOf($owner)[$name] ?? null;
			} elseif (is_array($current)) {
				$offsets[] = $segment;
				$current = $current[$segment] ?? null;
			} else {
				return [null, $name, []];
			}
		}

		return [$owner, $name, $offsets];
	}

	/** @param non-empty-list<string> $offsets */
	private static function replace(array $group, array $offsets, mixed $value): array
	{
		$key = array_shift($offsets);
		$group[$key] = $offsets === [] ? $value : self::replace($group[$key], $offsets, $value);

		return $group;
	}
}
