<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\RepresentationSchema;

/**
 * Typed relation slice carried on a {@see RecordRepresentation}.
 */
final readonly class RelationBinding
{
	/**
	 * @param list<Record> $members
	 * @param list<RecordRepresentation> $children
	 * @param list<array{slice: RecordSlice, coverage: RelationCoverage, members: list<Record>}> $slices
	 */
	public function __construct(
		private bool $many,
		private array $members = [],
		private RelationCoverage $coverage = RelationCoverage::Unknown,
		private ?RepresentationSchema $schema = null,
		private array $children = [],
		private bool $deferred = false,
		private array $context = [],
		private array $slices = [],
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

	public function isDeferred(): bool
	{
		return $this->deferred;
	}

	public function getSchema(): ?RepresentationSchema
	{
		return $this->schema;
	}

	/**
	 * Store membership established during this fetch. A complete latest image
	 * does not establish the complete set of images for its owner.
	 * @return list<array{slice: RecordSlice, coverage: RelationCoverage, members: list<Record>}>
	 */
	public function getSlices(): array
	{
		return $this->slices;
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

	public function getChild(int $index): ?RecordRepresentation
	{
		return $this->children[$index] ?? null;
	}

	/** @return list<RecordRepresentation> */
	public function getChildren(): array
	{
		return $this->children;
	}

	/** @return Record|list<Record>|null */
	public function getValue(): Record|array|null
	{
		return $this->many ? $this->members : ($this->members[0] ?? null);
	}

	public function equals(self $other): bool
	{
		return $this->many === $other->many
			&& $this->deferred === $other->deferred
			&& $this->coverage === $other->coverage
			&& $this->schema === $other->schema
			&& $this->members === $other->members
			&& $this->children === $other->children
			&& $this->context === $other->context
			&& $this->slices === $other->slices;
	}
}
