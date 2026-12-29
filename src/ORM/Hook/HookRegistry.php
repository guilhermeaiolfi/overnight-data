<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Behavior\BehaviorInterface;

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
	/** @var ?Closure(string, self): array<class-string, true> */
	private ?Closure $install = null;
	/** @var array<string, array<class-string, true>> */
	private array $installed = [];

	/**
	 * @internal
	 * @param Closure(string, self): array<class-string, true> $install
	 */
	public function forAttempt(Closure $install): self
	{
		$hooks = new self();
		$hooks->base = $this;
		$hooks->install = $install;

		return $hooks;
	}

	/**
	 * @internal
	 * @return array<class-string, true>
	 */
	public function installFor(string $name): array
	{
		if ($this->install !== null && ! isset($this->installed[$name])) {
			$this->installed[$name] = [];
			$this->installed[$name] = ($this->install)($name, $this);
		}

		return $this->installed[$name] ?? [];
	}

	/** @internal Counts hooks installed into this attempt for the given collection. */
	public function collectionHandlerCount(string $name): int
	{
		return count($this->deletes[$name] ?? []) + array_sum(array_map(count(...), $this->collectionHandlers[$name] ?? []));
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
