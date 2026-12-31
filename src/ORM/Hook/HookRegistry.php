<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Hook\DispatchMode;
use ON\Data\Hook\HookDispatcher;
use ON\Data\ORM\Behavior\BehaviorInterface;
use ON\Data\ORM\Planning\Attempt;
use Throwable;

/**
 * Central registry of session and collection hooks.
 * Supports on(HookPointInterface, Closure) and use(BehaviorInterface) on a session or specific collection.
 */
final class HookRegistry implements HooksInterface
{
	/** @var array<string, list<Closure>> */
	private array $sessionHandlers = [];

	/** @var array<string, array<string, list<Closure>>> collectionName => pointKey => handlers */
	private array $collectionHandlers = [];

	/** @var array<string, list<DeleteHook>> */
	private array $deletes = [];

	private ?self $base = null;
	/** @var ?Closure(string, CollectionHooks): void */
	private ?Closure $install = null;
	/** @var array<string, true> */
	private array $installed = [];

	/**
	 * @internal
	 * @param Closure(string, CollectionHooks): void $install
	 */
	public function forAttempt(Closure $install): self
	{
		$hooks = new self();
		$hooks->base = $this;
		$hooks->install = $install;

		return $hooks;
	}

	/** @internal Install collection hooks once per attempt, including scheduled rounds. */
	public function installFor(string $name): void
	{
		if ($this->install !== null && ! isset($this->installed[$name])) {
			$this->installed[$name] = true;
			($this->install)($name, $this->forCollection($name));
		}
	}

	public function on(HookPointInterface $point, Closure $handler): static
	{
		$this->sessionHandlers[self::pointKey($point)][] = $handler;

		return $this;
	}

	public function use(BehaviorInterface $behavior): static
	{
		$behavior->register($this);

		return $this;
	}

	/** @internal */
	public function addDeleteHook(string $name, Closure $handler): DeleteHook
	{
		return $this->deletes[$name][] = new DeleteHook($handler);
	}

	/** @internal @return list<DeleteHook> */
	public function deleteHooksFor(string $name): array
	{
		$this->installFor($name);

		return [...($this->base?->deleteHooksFor($name) ?? []), ...($this->deletes[$name] ?? [])];
	}

	public function forCollection(CollectionInterface|string $collection): CollectionHooks
	{
		$name = $collection instanceof CollectionInterface ? $collection->getName() : $collection;

		return new CollectionHooks($this, $name);
	}

	/**
	 * @internal
	 * @param HookPointInterface<Closure> $point
	 */
	public function addCollectionHandler(string $collectionName, HookPointInterface $point, Closure $handler): void
	{
		$this->collectionHandlers[$collectionName][self::pointKey($point)][] = $handler;
	}

	/**
	 * Handlers for a point targeting a specific collection (collection + session).
	 *
	 * @param HookPointInterface<Closure> $point
	 * @return list<Closure>
	 */
	public function handlersFor(HookPointInterface $point, ?string $collectionName = null): array
	{
		$key = self::pointKey($point);
		$list = [];
		if ($collectionName !== null) {
			$this->installFor($collectionName);
			$list = $this->collectionHandlersAt($key, $collectionName);
		}

		return [...$list, ...$this->sessionHandlersAt($key)];
	}

	/**
	 * Handlers for an attempt-level point (once per participating collection + session).
	 *
	 * @param HookPointInterface<Closure> $point
	 * @param list<string> $participatingCollections
	 * @return list<Closure>
	 */
	public function handlersForAttempt(HookPointInterface $point, array $participatingCollections): array
	{
		$key = self::pointKey($point);
		$list = [];
		$seen = [];
		foreach ($participatingCollections as $colName) {
			if (isset($seen[$colName])) {
				continue;
			}
			$seen[$colName] = true;
			foreach ($this->collectionHandlersAt($key, $colName) as $h) {
				$list[] = $h;
			}
		}

		return [...$list, ...$this->sessionHandlersAt($key)];
	}

	/**
	 * @internal Deliver a flush status to all participating handlers.
	 * @return list<Throwable>
	 */
	public function notify(
		OutcomeHook|FailureHook|FinishHook $point,
		Throwable|bool $subject,
		Attempt $attempt,
		?string $stage = null,
		?Throwable $error = null,
	): array {
		$handlers = $this->handlersForAttempt($point, $attempt->participatingCollections());
		if ($handlers === []) {
			return [];
		}
		$error = $subject instanceof Throwable ? $subject : $error;
		$scope = new FlushStatus($attempt->metadata, $attempt->getOutcomes(), $error, $error === null ? null : $stage);

		return HookDispatcher::dispatch($handlers, $subject, $scope, mode: DispatchMode::Independent);
	}

	/** @return list<Closure> */
	private function collectionHandlersAt(string $key, string $name): array
	{
		return [
			...($this->base?->collectionHandlersAt($key, $name) ?? []),
			...($this->collectionHandlers[$name][$key] ?? []),
		];
	}

	/** @return list<Closure> */
	private function sessionHandlersAt(string $key): array
	{
		return [...($this->base?->sessionHandlersAt($key) ?? []), ...($this->sessionHandlers[$key] ?? [])];
	}

	/** @param HookPointInterface<Closure> $point */
	private static function pointKey(HookPointInterface $point): string
	{
		return $point::class . '::' . $point->name;
	}
}
