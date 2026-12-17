<?php

declare(strict_types=1);

namespace ON\Data\Definition\Internal;

use InvalidArgumentException;

/**
 * Shared option-schema validation, atomic bulk updates, and default-merging for UI widgets.
 *
 * @internal
 */
trait WidgetOptionsTrait
{
	/**
	 * Map of option key => [type, defaultValue].
	 *
	 * @return array<string, array{0: string, 1: mixed}>
	 */
	protected static function optionSchema(): array
	{
		return [];
	}

	/**
	 * Option keys managed separately from {@see getOptions()}.
	 *
	 * @return list<string>
	 */
	protected static function excludedOptionKeys(): array
	{
		return [];
	}

	/**
	 * @param array<array-key, mixed> $options
	 */
	public function setOptions(array $options): static
	{
		$this->assertMutable();
		$schema = static::optionSchema();
		$validated = [];

		foreach ($options as $key => $value) {
			if (! is_string($key) || ! array_key_exists($key, $schema)) {
				throw new InvalidArgumentException(sprintf('There is no property %s in %s.', (string) $key, static::class));
			}

			$validated[$key] = PlainData::validateOption($value, $key, $schema[$key][0], static::class);
		}

		if ($validated !== []) {
			$this->setMany($validated);
		}

		return $this;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getOptions(): array
	{
		$schema = static::optionSchema();
		$values = $this->getValues();
		$excluded = static::excludedOptionKeys();
		$options = [];

		foreach ($schema as $key => [$type, $default]) {
			unset($type);
			if (in_array($key, $excluded, true)) {
				continue;
			}

			$effective = array_key_exists($key, $values) ? $values[$key] : $default;
			if ($effective === null) {
				continue;
			}

			$options[$key] = $effective;
		}

		return $options;
	}
}
