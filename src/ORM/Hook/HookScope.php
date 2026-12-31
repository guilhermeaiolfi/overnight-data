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
use Throwable;

/** Capability valid until the end of the cooperative hook point, including its continuations. */
class HookScope
{
	final protected function __construct(private ?Attempt $attempt)
	{
	}

	private function __clone()
	{
	}

	/**
	 * @internal
	 * @param list<Closure> $handlers
	 * @return list<Throwable>
	 */
	final public static function dispatch(
		array $handlers,
		mixed $subject,
		Attempt $attempt,
		?Closure $fingerprint = null,
		HookDispatcher $dispatcher = HookDispatcher::FailFast,
	): array {
		return $handlers === [] ? [] : (new static($attempt))->invoke($handlers, $subject, $fingerprint, $dispatcher);
	}

	/**
	 * @param list<Closure> $handlers
	 * @return list<Throwable>
	 */
	final protected function invoke(
		array $handlers,
		mixed $subject,
		?Closure $fingerprint = null,
		HookDispatcher $dispatcher = HookDispatcher::FailFast,
	): array {
		try {
			return $dispatcher->dispatch($handlers, [$subject, $this], $this->active(), $fingerprint);
		} finally {
			$this->expire();
		}
	}

	final protected function expire(): void
	{
		$this->attempt = null;
	}

	final protected function active(): Attempt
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

	/** Omit the subject to share a value across the whole flush attempt. */
	final public function metadata(string $key, mixed $value, ChangeSet|RelationMutationInterface|Command|Outcome|null $subject = null): void
	{
		$attempt = $this->active();
		$attempt->metadata($subject ?? $attempt, $key, $value);
	}

	final public function getMetadata(string $key, mixed $default = null, ChangeSet|RelationMutationInterface|Command|Outcome|null $subject = null): mixed
	{
		$attempt = $this->active();

		return $attempt->getMetadata($subject ?? $attempt, $key, $default);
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
