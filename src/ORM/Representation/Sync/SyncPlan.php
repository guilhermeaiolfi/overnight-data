<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

final class SyncPlan
{
	/** @var list<SyncFieldUpdate> */
	private array $updates;

	/**
	 * @param list<SyncFieldUpdate> $updates
	 */
	public function __construct(array $updates = [])
	{
		$this->updates = array_values($updates);
	}

	/**
	 * @return list<SyncFieldUpdate>
	 */
	public function getUpdates(): array
	{
		return $this->updates;
	}

	public function hasUpdates(): bool
	{
		return $this->updates !== [];
	}

	public function isEmpty(): bool
	{
		return ! $this->hasUpdates();
	}
}
