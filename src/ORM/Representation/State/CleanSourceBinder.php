<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\State;

use ON\Data\Key;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Representation\Sync\PathReadResult;
use ON\Data\ORM\Representation\Sync\RepresentationSourceReader;
use ON\Data\Schema\RepresentationSchema;

/**
 * Resolves clean representation sources into deduplicated tracked records.
 *
 * @internal
 */
final class CleanSourceBinder
{
	/**
	 * @param callable(string): PathReadResult<mixed> $read
	 * @param (callable(Key): string)|null $removedMessage
	 * @return array<string, RecordState>
	 */
	public static function bind(
		RecordStateStore $records,
		RepresentationSchema $schema,
		callable $read,
		?Key $rootKey,
		?callable $removedMessage = null,
	): array {
		$sources = $schema->getSources();
		if ($sources === [] && $schema->getRelations() !== []) {
			$key = $rootKey ?? throw StateException::writableResultMissingIdentity($schema->getCollectionName(), $schema->getCollection()->getPrimaryKey());

			return ['' => $records->bindClean(
				$key,
				$key->getValues(),
				$removedMessage === null ? null : $removedMessage($key),
			)];
		}

		$keys = [];
		$valuesByKey = [];
		foreach ($sources as $source) {
			[$reads, $values] = RepresentationSourceReader::read($source, $read);
			$key = RepresentationSourceReader::resolveKey($source, $reads, $source->isRoot() ? $rootKey : null)
				?? throw StateException::writableResultMissingIdentity($source->getCollection()->getName(), $source->getCollection()->getPrimaryKey());
			$keys[$source->getPathKey()] = $key;
			$hash = $key->getHash();
			if (isset($valuesByKey[$hash])) {
				foreach (array_intersect_key($values, $valuesByKey[$hash]) as $field => $value) {
					if ($value !== $valuesByKey[$hash][$field]) {
						throw new StateException(sprintf(
							"Sources for collection '%s' with key '%s' disagree on field '%s'.",
							$source->getCollection()->getName(),
							$key->getDebugString(),
							$field,
						));
					}
				}
				$valuesByKey[$hash] += $values;
			} else {
				$valuesByKey[$hash] = $values;
			}
		}

		// A self-join can expose the same row through several paths, each with different fields.
		$bound = [];
		$byKey = [];
		foreach ($keys as $path => $key) {
			$hash = $key->getHash();
			$bound[$path] = $byKey[$hash] ??= $records->bindClean(
				$key,
				$valuesByKey[$hash],
				$removedMessage === null ? null : $removedMessage($key),
			);
		}

		return $bound;
	}
}
