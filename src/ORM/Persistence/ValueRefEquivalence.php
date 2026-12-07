<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Record\ValueRef;

/**
 * Union-find over ValueRef equivalence classes established by requireSameValue().
 *
 * @internal
 */
final class ValueRefEquivalence
{
	/** @var array<string, string> */
	private array $parent = [];

	/** @var array<string, mixed> */
	private array $concreteValueByRoot = [];

	/** @var array<string, true> */
	private array $hasConcreteByRoot = [];

	/** @var array<string, true> */
	private array $conflictedRoots = [];

	public function unionRefs(ValueRef $left, ValueRef $right): void
	{
		$rootA = $this->findKey($this->keyOf($left));
		$rootB = $this->findKey($this->keyOf($right));
		if ($rootA === $rootB) {
			return;
		}

		if (strcmp($rootB, $rootA) < 0) {
			[$rootA, $rootB] = [$rootB, $rootA];
		}

		$this->parent[$rootB] = $rootA;

		if (isset($this->conflictedRoots[$rootB])) {
			$this->conflictedRoots[$rootA] = true;
			unset($this->conflictedRoots[$rootB]);
		}

		if (isset($this->hasConcreteByRoot[$rootB])) {
			$valueB = $this->concreteValueByRoot[$rootB];
			unset($this->hasConcreteByRoot[$rootB], $this->concreteValueByRoot[$rootB]);
			$this->assignConcreteToRoot($rootA, $valueB);
		}
	}

	public function bindConcrete(ValueRef $ref, mixed $value): void
	{
		$root = $this->findKey($this->keyOf($ref));
		$this->assignConcreteToRoot($root, $value);
	}

	public function representative(ValueRef $ref): string
	{
		return $this->findKey($this->keyOf($ref));
	}

	public function areEquivalent(ValueRef $left, ValueRef $right): bool
	{
		$rootA = $this->representative($left);
		$rootB = $this->representative($right);

		return $rootA === $rootB
			&& ! isset($this->conflictedRoots[$rootA]);
	}

	/**
	 * @return array{0: bool, 1: mixed}
	 */
	public function getConcreteBinding(ValueRef $ref): array
	{
		$root = $this->representative($ref);
		if (isset($this->conflictedRoots[$root]) || ! isset($this->hasConcreteByRoot[$root])) {
			return [false, null];
		}

		return [true, $this->concreteValueByRoot[$root]];
	}

	private function assignConcreteToRoot(string $root, mixed $value): void
	{
		if (isset($this->conflictedRoots[$root])) {
			return;
		}

		if (! isset($this->hasConcreteByRoot[$root])) {
			$this->hasConcreteByRoot[$root] = true;
			$this->concreteValueByRoot[$root] = $value;

			return;
		}

		if (! ValueEquality::equals($this->concreteValueByRoot[$root], $value)) {
			unset($this->hasConcreteByRoot[$root], $this->concreteValueByRoot[$root]);
			$this->conflictedRoots[$root] = true;
		}
	}

	private function keyOf(ValueRef $ref): string
	{
		return $ref->getRecord()->getStateHash() . "\0" . $ref->getField();
	}

	private function findKey(string $key): string
	{
		if (! isset($this->parent[$key])) {
			$this->parent[$key] = $key;

			return $key;
		}

		$root = $key;
		while ($this->parent[$root] !== $root) {
			$root = $this->parent[$root];
		}

		$cursor = $key;
		while ($this->parent[$cursor] !== $root) {
			$next = $this->parent[$cursor];
			$this->parent[$cursor] = $root;
			$cursor = $next;
		}

		return $root;
	}
}
