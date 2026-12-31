<?php

declare(strict_types=1);

namespace ON\Data\Hook;

use Closure;
use LogicException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use Throwable;

/** Capabilities available to handlers until the hook point finishes. */
class HookScope
{
	private ?Metadata $metadata;
	private ?HookDispatcher $dispatcher = null;
	private ?Binding $binding = null;

	/** @internal */
	final public function setBinding(?Binding $binding): void
	{
		$this->binding = $binding;
	}

	/** @return array<string, mixed> */
	final public function getOptions(): array
	{
		$this->getStorage();

		return $this->binding?->options ?? [];
	}

	final public function getCollection(): ?CollectionInterface
	{
		$this->getStorage();

		return $this->binding?->collection;
	}

	final public function getUser(): mixed
	{
		$this->getStorage();

		return $this->binding?->user;
	}

	/** Trusted runtime for internal queries issued by a persistence behavior. */
	final public function getRuntime(): DataRuntime
	{
		$this->getStorage();
		$runtime = $this->binding?->runtime ?? throw new LogicException('Runtime access requires a persistence behavior.');

		return $runtime();
	}

	/** @internal */
	public function __construct(Metadata $metadata)
	{
		$this->metadata = $metadata;
	}

	private function __clone()
	{
	}

	/** @internal Bind once and give the dispatcher the scope's cleanup callback. */
	final public function enter(HookDispatcher $dispatcher): Closure
	{
		$this->getStorage();
		if ($this->dispatcher !== null) {
			throw new LogicException('A hook scope can only be dispatched once.');
		}
		$this->dispatcher = $dispatcher;

		return $this->expire(...);
	}

	protected function expire(): void
	{
		$this->binding = null;
		$this->metadata = null;
		$this->dispatcher = null;
	}

	final protected function getStorage(): Metadata
	{
		return $this->metadata ?? throw new LogicException('Hook scope has expired.');
	}

	/** Omit the subject to share a value across the whole operation. */
	final public function metadata(string $key, mixed $value, ?object $subject = null): void
	{
		if ($this->getStorage()->set($key, $value, $subject)) {
			$this->dispatcher?->reportProgress();
		}
	}

	final public function getMetadata(string $key, mixed $default = null, ?object $subject = null): mixed
	{
		return $this->getStorage()->get($key, $default, $subject);
	}

	final public function reportProgress(): void
	{
		$this->getStorage();
		$this->dispatcher?->reportProgress();
	}

	final public function isStalled(): bool
	{
		$this->getStorage();

		return $this->dispatcher?->isStalled() ?? false;
	}

	final protected function onStall(Throwable $reason): void
	{
		$this->getStorage();
		$this->dispatcher?->onStall($reason);
	}
}
