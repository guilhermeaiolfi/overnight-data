<?php

declare(strict_types=1);

namespace ON\Data\Hook;

use function array_key_exists;
use WeakMap;

/** Runtime values shared by the scopes of one operation. Keys are literal strings. */
final class Metadata
{
	/** @var array<string, mixed> */
	private array $shared = [];

	/** @var WeakMap<object, array<string, mixed>>|null */
	private ?WeakMap $values = null;

	public function get(string $key, mixed $default = null, ?object $subject = null): mixed
	{
		$data = $subject === null ? $this->shared : ($this->values[$subject] ?? []);

		return array_key_exists($key, $data) ? $data[$key] : $default;
	}

	/** Returns true only when the value changes or the key is new. */
	public function set(string $key, mixed $value, ?object $subject = null): bool
	{
		$data = $subject === null ? $this->shared : ($this->values[$subject] ?? []);
		if (array_key_exists($key, $data) && $data[$key] === $value) {
			return false;
		}
		if ($subject === null) {
			$this->shared[$key] = $value;
		} else {
			$this->values ??= new WeakMap();
			$data[$key] = $value;
			$this->values[$subject] = $data;
		}

		return true;
	}

	/** Preserve values already set on the replacement. */
	public function inherit(object $previous, object $replacement): void
	{
		if (isset($this->values[$previous])) {
			$this->values[$replacement] = ($this->values[$replacement] ?? []) + $this->values[$previous];
		}
	}
}
