<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use ON\Data\ORM\Record\Record;
use WeakReference;

/**
 * Aviso imutável de reconciliação incompleta para uma propriedade ou relação específica de um DTO.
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

	public function dto(): ?object
	{
		return $this->dtoReference->get();
	}
}
