<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use Closure;
use ON\Data\Record\Record;
use ON\Data\Record\RelationCoverage;

/**
 * Typed relation slice carried on a {@see RecordRepresentation}.
 */
final readonly class RelationBinding
{
	/**
	 * @param list<Record> $members
	 * @param list<RecordRepresentation> $children
	 * @param list<array{step: int, owner: Record, members: list<Record>, coverage: RelationCoverage}> $steps
	 */
	public function __construct(
		private bool $many,
		private array $members = [],
		private RelationCoverage $coverage = RelationCoverage::Unknown,
		private array $context = [],
		private array $children = [],
		private array $steps = [],
	) {
	}

	/** @param array<string, mixed> $observation */
	public static function fromObservation(array $observation): self
	{
		return new self(
			! $observation['singular'],
			$observation['members'],
			$observation['coverage'],
			context: array_diff_key($observation, ['singular' => true, 'members' => true, 'coverage' => true]),
		);
	}

	/** @return array<string, mixed> */
	public function getObservation(): array
	{
		return [
			'coverage' => $this->coverage,
			'members' => $this->members,
			'singular' => ! $this->many,
		] + $this->context;
	}

	public function isMany(): bool
	{
		return $this->many;
	}

	public function getCoverage(): RelationCoverage
	{
		return $this->coverage;
	}

	/** @return list<Record> */
	public function getMembers(): array
	{
		return $this->members;
	}

	/** @return list<RecordRepresentation> */
	public function getChildren(): array
	{
		return $this->children;
	}

	public function getChild(int $index): ?RecordRepresentation
	{
		return $this->children[$index] ?? null;
	}

	/** @return list<array{step: int, owner: Record, members: list<Record>, coverage: RelationCoverage}> */
	public function getSteps(): array
	{
		return $this->steps;
	}

	/** @return Record|list<Record>|null */
	public function getValue(): Record|array|null
	{
		return $this->many ? $this->members : ($this->members[0] ?? null);
	}

	/**
	 * @internal Rebind retained records to their canonical versions in the store.
	 * @param Closure(Record): Record $resolve
	 */
	public function rebind(Closure $resolve): self
	{
		$members = array_map($resolve, $this->members);
		$context = $this->context;
		if (isset($context['occurrences'])) {
			$occurrences = [];
			foreach ($context['occurrences'] as [$occurrence, $target]) {
				$current = $resolve($occurrence);
				$occurrences[$current->getIdentity()] = [$current, $resolve($target)];
			}
			$context['occurrences'] = $occurrences;
		}
		if ($members === $this->members && $context === $this->context) {
			return $this;
		}

		return new self($this->many, $members, $this->coverage, $context, $this->children, $this->steps);
	}

	public function equals(self $other): bool
	{
		return $this->many === $other->many
			&& $this->coverage === $other->coverage
			&& $this->members === $other->members
			&& $this->children === $other->children
			&& $this->steps === $other->steps
			&& $this->context === $other->context;
	}
}
