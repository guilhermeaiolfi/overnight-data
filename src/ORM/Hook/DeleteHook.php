<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;

/** A collection-local subscription to physical DELETE results. */
final class DeleteHook
{
	/** @var list<string> */
	private array $fields = [];

	/** @internal @param Closure(Outcome, AfterExecution): mixed $handler */
	public function __construct(public readonly Closure $handler)
	{
	}

	public function returning(string ...$fields): self
	{
		$this->fields = array_values(array_unique([...$this->fields, ...$fields]));

		return $this;
	}

	/** @internal @return list<string> */
	public function getFields(): array
	{
		return $this->fields;
	}
}
