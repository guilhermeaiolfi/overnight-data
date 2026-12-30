<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use ON\Data\Support\ImmutableValue;
use OutOfBoundsException;

/** Detached snapshot in logical field names. Missing fields never trigger a query. */
final readonly class AffectedRecord
{
	/** @var array<string, mixed> */
	private array $values;

	/** @internal @param array<string, mixed> $values */
	public function __construct(array $values)
	{
		$this->values = ImmutableValue::isolateArray($values);
	}

	public function get(string $field): mixed
	{
		if (! array_key_exists($field, $this->values)) {
			throw new OutOfBoundsException("Field '{$field}' was not returned.");
		}

		return $this->values[$field];
	}

	public function __get(string $field): mixed
	{
		return $this->get($field);
	}

	public function __isset(string $field): bool
	{
		return isset($this->values[$field]);
	}

	/** @return array<string, mixed> */
	public function getFields(): array
	{
		return $this->values;
	}
}
