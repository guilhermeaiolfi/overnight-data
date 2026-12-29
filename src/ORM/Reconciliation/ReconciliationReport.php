<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use ON\Data\ORM\Persistence\Session;

/**
 * Immutable report from the last reconciliation executed by Session.
 */
final readonly class ReconciliationReport
{
	/** @param list<ReconciliationIssue> $issues */
	public function __construct(
		private array $issues = [],
	) {
	}

	public static function empty(): self
	{
		return new self([]);
	}

	public function isComplete(): bool
	{
		return $this->issues === [];
	}

	public function isIncomplete(): bool
	{
		return $this->issues !== [];
	}

	/** @return list<ReconciliationIssue> */
	public function issues(): array
	{
		return $this->issues;
	}

	/** @return list<ReconciliationIssue> */
	public function issuesFor(object $dto): array
	{
		$out = [];
		foreach ($this->issues as $issue) {
			if ($issue->getDto() === $dto) {
				$out[] = $issue;
			}
		}

		return $out;
	}

	public function hasIssueFor(
		object $dto,
		?string $path = null,
		?ReconciliationIssueKind $kind = null,
	): bool {
		foreach ($this->issues as $issue) {
			if ($issue->getDto() !== $dto) {
				continue;
			}
			if ($path !== null && $issue->path !== $path) {
				continue;
			}
			if ($kind !== null && $issue->kind !== $kind) {
				continue;
			}

			return true;
		}

		return false;
	}
}
