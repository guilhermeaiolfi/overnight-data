<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use DateTimeImmutable;
use LogicException;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;

/** Capability valid until the end of the cooperative hook point, including its continuations. */
trait HookScope
{
	private function __construct(private ?Attempt $attempt)
	{
	}

	private function __clone()
	{
	}

	/** @internal @param list<Closure> $handlers */
	public static function dispatch(array $handlers, ChangeSet|Command|Outcome|array $item, Attempt $attempt, ?Closure $fingerprint = null): void
	{
		if (! $handlers) {
			return;
		}
		(new self($attempt))->invoke($handlers, $item, $fingerprint);
	}

	private function invoke(array $handlers, ChangeSet|Command|Outcome|RelationMutation|array $item, ?Closure $fingerprint = null): void
	{
		try {
			HookDispatcher::dispatch($handlers, [$item, $this], $this->active(), $fingerprint);
		} finally {
			$this->attempt = null;
		}
	}

	private function active(): Attempt
	{
		return $this->attempt ?? throw new LogicException('Hook scope has expired.');
	}

	public function getResult(Record $target): Record
	{
		return $this->active()->getResult($target);
	}

	public function getCurrent(Record $record): Record
	{
		$attempt = $this->active();
		$result = $attempt->getResult($record);

		return $attempt->getStore()?->getCurrent($result) ?? $result;
	}

	public function resolve(ValueRef $reference): int|float|string|bool|null|ValueRef
	{
		return $this->active()->resolve($reference);
	}

	public function getNow(): DateTimeImmutable
	{
		return $this->active()->getNow();
	}

	public function isStalled(): bool
	{
		return $this->active()->isStalled();
	}

	public function reportProgress(): void
	{
		$this->active()->reportProgress();
	}
}
