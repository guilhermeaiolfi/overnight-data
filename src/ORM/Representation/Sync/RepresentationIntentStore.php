<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use Closure;
use ON\Data\ORM\CheckpointableInterface;
use WeakMap;

final class RepresentationIntentStore implements CheckpointableInterface
{
	/** @var WeakMap<object, RepresentationIntent> */
	private WeakMap $intents;

	/** @var array<int, object> Array inputs have no caller-owned root keeping their graph alive. */
	private array $owned = [];

	public function __construct()
	{
		$this->intents = new WeakMap();
	}

	/** @internal Keep a generated root alive until admission. */
	public function retain(object $representation): void
	{
		$this->owned[spl_object_id($representation)] = $representation;
	}

	public function get(object $representation): ?RepresentationIntent
	{
		return $this->intents[$representation] ?? null;
	}

	/** @return iterable<object, RepresentationIntent> */
	public function getAll(): iterable
	{
		return $this->intents;
	}

	public function has(object $representation): bool
	{
		return isset($this->intents[$representation]);
	}

	public function set(object $representation, RepresentationIntent $intent): void
	{
		$this->intents[$representation] = $intent;
	}

	public function ensure(
		object $representation,
		RepresentationIntentLifecycle $lifecycle,
	): RepresentationIntent {
		$existing = $this->get($representation);
		if ($existing instanceof RepresentationIntent) {
			$existing->setLifecycle($lifecycle);

			return $existing;
		}

		$intent = new RepresentationIntent($lifecycle);
		$this->set($representation, $intent);

		return $intent;
	}

	public function isUpdate(object $representation): bool
	{
		$intent = $this->get($representation);

		return $intent instanceof RepresentationIntent && $intent->isUpdate();
	}

	public function remove(object $representation): void
	{
		unset($this->intents[$representation], $this->owned[spl_object_id($representation)]);
	}

	public function clear(): void
	{
		$this->owned = [];
		$this->intents = new WeakMap();
	}

	/**
	 * @internal
	 * @return Closure(): void
	 */
	public function checkpoint(): Closure
	{
		$entries = [];
		foreach ($this->intents as $representation => $intent) {
			$entries[] = [$representation, $intent, $intent->checkpoint()];
		}

		$owned = $this->owned;

		return function () use ($entries, $owned): void {
			$this->owned = $owned;
			$intents = new WeakMap();
			foreach ($entries as [$representation, $intent, $restore]) {
				$restore();
				$intents[$representation] = $intent;
			}
			$this->intents = $intents;
		};
	}
}
