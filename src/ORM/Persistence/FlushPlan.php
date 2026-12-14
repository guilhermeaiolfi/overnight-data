<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

final readonly class FlushPlan
{
	/** @var list<PlannedWrite> */
	private array $writes;

	/** @var list<string> */
	private array $keylessRemovals;

	/** @var list<string> */
	private array $noOpCleanRecords;

	/** @var list<string> */
	private array $suppressedRecords;

	/**
	 * @param list<PlannedWrite> $writes
	 * @param list<string> $keylessRemovals
	 * @param list<string> $noOpCleanRecords
	 * @param list<string> $suppressedRecords
	 */
	public function __construct(
		private ChangeSet $changeSet,
		array $writes,
		array $keylessRemovals = [],
		array $noOpCleanRecords = [],
		array $suppressedRecords = [],
	) {
		$this->writes = array_values($writes);
		$this->keylessRemovals = array_values($keylessRemovals);
		$this->noOpCleanRecords = array_values($noOpCleanRecords);
		$this->suppressedRecords = array_values($suppressedRecords);
	}

	public function getChangeSet(): ChangeSet
	{
		return $this->changeSet;
	}

	/**
	 * @return list<PlannedWrite>
	 */
	public function getWrites(): array
	{
		return $this->writes;
	}

	public function isEmpty(): bool
	{
		return $this->writes === [];
	}

	/**
	 * @internal
	 * @return list<string>
	 */
	public function getKeylessRemovals(): array
	{
		return $this->keylessRemovals;
	}

	/**
	 * @internal
	 * @return list<string>
	 */
	public function getNoOpCleanRecords(): array
	{
		return $this->noOpCleanRecords;
	}

	/**
	 * @internal
	 * @return list<string>
	 */
	public function getSuppressedRecords(): array
	{
		return $this->suppressedRecords;
	}
}
