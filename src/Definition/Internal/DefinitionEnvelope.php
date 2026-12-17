<?php

declare(strict_types=1);

namespace ON\Data\Definition\Internal;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Registry;

/**
 * Validates versioned plain-data envelopes for {@see Definitions} and {@see Registry}.
 *
 * @internal
 */
final class DefinitionEnvelope
{
	/**
	 * @param array<array-key, mixed> $data
	 * @return array{
	 *     collections: array<string, array<string, mixed>>,
	 *     metadata: array<string, mixed>|null,
	 *     values: array<string, mixed>|null,
	 *     passthrough: array<string, mixed>,
	 * }
	 */
	public static function parse(
		array $data,
		string $expectedKind,
		int $expectedVersion,
		string $caller,
	): array {
		if (! array_key_exists('kind', $data) || ! is_string($data['kind']) || $data['kind'] === '') {
			throw new InvalidDefinitionDataException(sprintf(
				'%s requires a non-empty string "kind" field.',
				$caller,
			));
		}

		if ($data['kind'] !== $expectedKind) {
			throw new InvalidDefinitionDataException(sprintf(
				'%s expects kind "%s", got "%s".',
				$caller,
				$expectedKind,
				$data['kind'],
			));
		}

		if (! array_key_exists('version', $data) || ! is_int($data['version'])) {
			throw new InvalidDefinitionDataException(sprintf(
				'%s requires an integer "version" field.',
				$caller,
			));
		}

		if ($data['version'] !== $expectedVersion) {
			throw new InvalidDefinitionDataException(sprintf(
				'%s expects version %d, got %d.',
				$caller,
				$expectedVersion,
				$data['version'],
			));
		}

		if (! array_key_exists('collections', $data) || ! is_array($data['collections'])) {
			throw new InvalidDefinitionDataException(sprintf(
				'%s requires "collections" to be an array.',
				$caller,
			));
		}

		/** @var array<string, array<string, mixed>> $collections */
		$collections = [];
		foreach ($data['collections'] as $name => $definition) {
			if (! is_string($name) || trim($name) === '') {
				throw new InvalidDefinitionDataException(sprintf(
					'%s collection names must be non-empty strings.',
					$caller,
				));
			}

			if (! is_array($definition)) {
				throw new InvalidDefinitionDataException(sprintf(
					'Stored collection "%s" must be an array.',
					$name,
				));
			}

			/** @var array<string, mixed> $definition */
			$collections[$name] = $definition;
		}

		$metadata = null;
		if (array_key_exists('metadata', $data)) {
			if (! is_array($data['metadata'])) {
				throw new InvalidDefinitionDataException(sprintf(
					'%s requires "metadata" to be an array.',
					$caller,
				));
			}

			/** @var array<string, mixed> $rawMetadata */
			$rawMetadata = $data['metadata'];
			$metadata = $rawMetadata;
		}

		$values = null;
		if (array_key_exists('values', $data)) {
			if (! is_array($data['values'])) {
				throw new InvalidDefinitionDataException(sprintf(
					'%s requires "values" to be an array.',
					$caller,
				));
			}

			/** @var array<string, mixed> $rawValues */
			$rawValues = $data['values'];
			$values = $rawValues;
		}

		$passthrough = [];
		foreach ($data as $key => $value) {
			if ($key === 'kind' || $key === 'version' || $key === 'collections' || $key === 'metadata' || $key === 'values') {
				continue;
			}

			$passthrough[(string) $key] = $value;
		}

		return [
			'collections' => $collections,
			'metadata' => $metadata,
			'values' => $values,
			'passthrough' => $passthrough,
		];
	}
}
