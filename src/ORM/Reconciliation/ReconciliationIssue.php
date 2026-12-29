<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use ON\Data\Record\Record;
use WeakReference;

/**
 * Immutable warning of incomplete reconciliation for a specific DTO property or relation.
 */
final readonly class ReconciliationIssue
{
	private WeakReference $dtoReference;

	public function __construct(
		object $dto,
		public string $path,
		public ReconciliationIssueKind $kind,
		public string $message,
		public ?Record $record = null,
	) {
		$this->dtoReference = WeakReference::create($dto);
	}

	public function getDto(): ?object
	{
		return $this->dtoReference->get();
	}
}
