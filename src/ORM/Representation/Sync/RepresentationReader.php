<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use InvalidArgumentException;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Exception\MappingException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Mapping;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;
use Throwable;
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

	public function readPath(object $source, string $path): mixed
	{
		[$status, $result] = $this->resolvePath($source, $path);
		if ($status !== 'present') {
			throw new SyncException((string) $result);
		}

		return $result;
	}

	/**
	 * @param iterable<string> $paths
	 * @return array<string, mixed>
	 */
	public function readFields(object $source, iterable $paths, bool $throwOnInvalid = false): array
	{
		$values = [];
		foreach ($paths as $path) {
			if (array_key_exists($path, $values)) {
				continue;
			}

			[$status, $result] = $this->resolvePath($source, $path);
			if ($status === 'present') {
				$values[$path] = $result;
			} elseif ($status === 'invalid' && $throwOnInvalid) {
				throw new SyncException((string) $result);
			}
		}

		return $values;
	}

	/**
	 * @param callable(non-empty-string): Throwable $error
	 * @return list<object>
	 */
	public function readItems(
		object $source,
		RepresentationRelationSchema $schema,
		callable $error,
	): array {
		$value = $this->readPath($source, $schema->getPath());
		if ($value === null) {
			return [];
		}

		if (! is_iterable($value)) {
			throw $error(sprintf(
				"Representation relation path '%s' must contain an iterable value or null.",
				$schema->getPath(),
			));
		}

		$items = [];
		foreach ($value as $item) {
			if (! is_object($item)) {
				throw $error(sprintf(
					"Representation relation path '%s' can only contain objects.",
					$schema->getPath(),
				));
			}

			$items[] = $item;
		}

		return $items;
	}

	/**
	 * @param callable(non-empty-string): Throwable $error
	 */
	public function readTarget(
		object $source,
		RepresentationRelationSchema $schema,
		callable $error,
	): ?object {
		$value = $this->readPath($source, $schema->getPath());
		if ($value === null || is_object($value)) {
			return $value;
		}

		throw $error(sprintf(
			"Representation relation path '%s' must contain an object value or null.",
			$schema->getPath(),
		));
	}

	/**
	 * @param callable(non-empty-string): Throwable $error
	 * @return list<object>
	 */
	public function readRelatedObjects(
		object $source,
		RepresentationRelationSchema $schema,
		callable $error,
	): array {
		if ($schema->shouldSkipWhenMissing() && $this->resolvePath($source, $schema->getPath())[0] === 'missing') {
			return [];
		}

		if ($schema->isMany()) {
			return $this->readItems($source, $schema, $error);
		}

		$target = $this->readTarget($source, $schema, $error);

		return $target === null ? [] : [$target];
	}

	/**
	 * @return array{0: 'present'|'missing'|'invalid', 1: mixed}
	 */
	private function resolvePath(object $source, string $path): array
	{
		$root = $this->propertiesOf($source);
		if (array_key_exists($path, $root)) {
			return ['present', $root[$path]];
		}

		return $this->traversePath($root, $path);
	}

	/**
	 * @param array<array-key, mixed> $properties
	 * @return array{0: 'present'|'missing'|'invalid', 1: mixed}
	 */
	private function traversePath(array $properties, string $path): array
	{
		$segments = explode('.', $path);
		$first = array_shift($segments);
		if (! array_key_exists($first, $properties)) {
			return ['missing', sprintf("Cannot read representation path '%s' because segment '%s' is missing.", $path, $first)];
		}

		$current = $properties[$first];
		foreach ($segments as $segment) {
			if (is_array($current)) {
				if (! ctype_digit($segment)) {
					return ['invalid', sprintf(
						"Cannot read representation path '%s' because segment '%s' is not an array offset.",
						$path,
						$segment,
					)];
				}

				$offset = (int) $segment;
				if (! array_key_exists($offset, $current)) {
					return ['missing', sprintf("Cannot read representation path '%s' because segment '%s' is missing.", $path, $segment)];
				}

				$current = $current[$offset];

				continue;
			}

			if (is_object($current)) {
				$properties = $this->propertiesOf($current);
				if (! array_key_exists($segment, $properties)) {
					return ['missing', sprintf("Cannot read representation path '%s' because segment '%s' is missing.", $path, $segment)];
				}

				$current = $properties[$segment];

				continue;
			}

			return ['invalid', sprintf(
				"Cannot read representation path '%s' because segment '%s' is not on an object or supported array path.",
				$path,
				$segment,
			)];
		}

		return ['present', $current];
	}

	/**
	 * @param array<array-key, mixed> $properties
	 * @return array<string, mixed>
	 */
	public static function rootValues(RepresentationSchema $schema, array $properties): array
	{
		foreach ($schema->getSources() as $source) {
			if ($source->isRoot()) {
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
		if ($schema === null || ! $schema->hasObjects()) {
			return $values;
		}
		foreach ($schema->getNodes() as $name => $node) {
			if ($node instanceof ObjectNode) {
				$this->indexGroup($values, $values[$name] ?? null, $node, $name);
			}
		}

		return $values;
	}

	private function indexGroup(array &$values, mixed $group, ObjectNode $node, string $prefix): void
	{
		$properties = is_object($group) ? $this->propertiesOf($group) : (is_array($group) ? $group : []);
		foreach ($node->children as $name => $child) {
			$path = $prefix . '.' . $name;
			if ($child instanceof ObjectNode) {
				$this->indexGroup($values, $properties[$name] ?? null, $child, $path);
			} elseif (array_key_exists($name, $properties)) {
				$values[$path] = $properties[$name];
			} else {
				unset($values[$path]);
			}
		}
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
