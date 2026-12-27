<?php

declare(strict_types=1);

namespace ON\Data\Mapper;

use ON\Data\Mapper\Exception\MappingException;
use WeakMap;

/** @internal Shallow property values captured once per object during one operation. */
final class PropertySnapshot
{
	private readonly ConversionGateway $gateway;

	/** @var WeakMap<object, array<array-key, mixed>> */
	private readonly WeakMap $snapshots;

	public function __construct(?ConversionGateway $gateway = null)
	{
		$this->gateway = $gateway ?? Mapping::getDefaultGateway();
		$this->snapshots = new WeakMap();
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

	/** @param list<string> $segments */
	public function isUninitialized(object $owner, string $path, array $segments): bool
	{
		$name = array_pop($segments) ?? $path;
		foreach ($segments as $segment) {
			$owner = $this->read($owner)[$segment] ?? null;
			if (! is_object($owner) && ! is_array($owner)) {
				return false;
			}
		}

		return is_object($owner)
			&& $this->gateway->getMapperManager()->properties($owner)->output($name)?->isInitialized($owner) === false;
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
}
