<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\State;

use Closure;
use IteratorAggregate;
use ON\Data\ORM\CheckpointableInterface;
use ON\Data\ORM\Exception\StateException;
use Traversable;
use WeakMap;

/** @implements IteratorAggregate<object, RepresentationState> */
final class RepresentationStateStore implements IteratorAggregate, CheckpointableInterface
{
	/** @var WeakMap<object, RepresentationState> */
	private WeakMap $states;

	public function __construct()
	{
		$this->states = new WeakMap();
	}

	public function has(object $representation): bool
	{
		return isset($this->states[$representation]);
	}

	public function get(object $representation): ?RepresentationState
	{
		return $this->states[$representation] ?? null;
	}

	public function add(object $representation, RepresentationState $state): void
	{
		if (isset($this->states[$representation])) {
			if ($this->states[$representation] === $state) {
				return;
			}

			throw new StateException('Representation state store already contains a different state for this object.');
		}

		$this->states[$representation] = $state;
	}

	public function remove(object $representation): void
	{
		unset($this->states[$representation]);
	}

	public function clear(): void
	{
		$this->states = new WeakMap();
	}

	/** @return Traversable<object, RepresentationState> */
	public function getIterator(): Traversable
	{
		return $this->states;
	}

	/**
	 * @return iterable<object, RepresentationState>
	 */
	public function getAll(): iterable
	{
		return $this->states;
	}

	/**
	 * @internal
	 * @return Closure(): void
	 */
	public function checkpoint(): Closure
	{
		$entries = [];
		foreach ($this->states as $representation => $state) {
			$entries[] = [$representation, $state, $state->checkpoint()];
		}

		return function () use ($entries): void {
			$states = new WeakMap();
			foreach ($entries as [$representation, $state, $restore]) {
				$restore();
				$states[$representation] = $state;
			}
			$this->states = $states;
		};
	}
}
