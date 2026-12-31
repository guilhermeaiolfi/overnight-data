<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use DateTimeImmutable;
use LogicException;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\RelationMutationInterface;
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

	private function invoke(array $handlers, ChangeSet|Command|Outcome|RelationMutationInterface|array $item, ?Closure $fingerprint = null): void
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

	/** Share a value with later hooks in this flush attempt. */
	public function metadata(ChangeSet|RelationMutationInterface|Command|Outcome $subject, string $key, mixed $value): void
	{
		$this->active()->metadata($subject, $key, $value);
	}

	public function getMetadata(ChangeSet|RelationMutationInterface|Command|Outcome $subject, string $key, mixed $default = null): mixed
	{
		return $this->active()->getMetadata($subject, $key, $default);
	}

	/** @return list<RelationMutationInterface> Local operations that contributed to the command. */
	public function getMutations(Command $command): array
	{
		return array_values($this->active()->plan->getPlannedMutations($command));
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
