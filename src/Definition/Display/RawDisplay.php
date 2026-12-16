<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use Exception;
use InvalidArgumentException;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Support\DefinitionNode;
use Throwable;

class RawDisplay extends DefinitionNode implements DisplayInterface
{
	private string $type = '';

	protected function exportState(): array
	{
		return [
			'type' => $this->type,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('type', $state)) {
			$this->type = PlainData::requireString($state, 'type', static::class);
		}
	}

	public function type(string $type): static
	{
		$this->assertMutable('type');
		$this->type = $type;

		return $this;
	}

	public function getType(): string
	{
		return $this->type;
	}

	public function end(): DefinitionNode
	{
		$owner = $this->owner();
		if (! $owner instanceof DefinitionNode) {
			throw new Exception('Display owner is invalid.');
		}

		return $owner;
	}

	public function setOptions(array $options): static
	{
		$this->assertMutable('setOptions');
		$sanitized = PlainData::sanitizeArray($options, static::class . '.options');
		$known = $this->exportState();

		foreach (array_keys($sanitized) as $key) {
			if (! is_string($key) || ! array_key_exists($key, $known)) {
				throw new InvalidArgumentException(sprintf('There is no property %s in %s.', (string) $key, static::class));
			}
		}

		try {
			/** @var array<string, mixed> $sanitized */
			$this->hydrateState($sanitized);
		} catch (Throwable $exception) {
			$this->hydrateState($known);

			throw $exception;
		}

		return $this;
	}

	public function getOptions(): array
	{
		$properties = $this->exportState();
		unset($properties['type']);

		foreach ($properties as $key => $value) {
			if ($value === null) {
				unset($properties[$key]);
			}
		}

		return $properties;
	}
}
