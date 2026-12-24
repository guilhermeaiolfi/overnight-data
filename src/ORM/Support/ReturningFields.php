<?php

declare(strict_types=1);

namespace ON\Data\ORM\Support;

use function array_keys;
use InvalidArgumentException;
use LogicException;

/**
 * Pedido aditivo de projeção returning() compartilhado por ChangeSet e Command.
 * Deduplica campos e nunca oferece remoção/cancelamento de pedido feito por outra extensão.
 */
final class ReturningFields
{
	/** @var array<string, true> */
	private array $fields = [];

	private bool $frozen = false;

	public function add(string ...$fields): self
	{
		if ($this->frozen) {
			throw new LogicException('Cannot modify frozen ReturningFields.');
		}

		if ($fields === []) {
			throw new InvalidArgumentException('ReturningFields::add() requires at least one field.');
		}

		foreach ($fields as $field) {
			if ($field === '') {
				throw new InvalidArgumentException('Returning field name cannot be empty.');
			}
			$this->fields[$field] = true;
		}

		return $this;
	}

	public function has(string $field): bool
	{
		return isset($this->fields[$field]);
	}

	/** @return list<string> */
	public function all(): array
	{
		return array_keys($this->fields);
	}

	public function isEmpty(): bool
	{
		return $this->fields === [];
	}

	public function isFrozen(): bool
	{
		return $this->frozen;
	}

	public function freeze(): void
	{
		$this->frozen = true;
	}
}
