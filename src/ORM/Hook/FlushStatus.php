<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use ON\Data\Hook\HookScope;
use ON\Data\Hook\Metadata;
use ON\Data\ORM\Execution\Outcome;
use Throwable;

/** Details shared by rollback, indeterminate, failure and finish handlers. */
final class FlushStatus extends HookScope
{
	/** @internal @param list<Outcome> $outcomes */
	public function __construct(
		Metadata $metadata,
		private array $outcomes,
		private ?Throwable $error,
		private ?string $stage,
	) {
		parent::__construct($metadata);
	}

	protected function expire(): void
	{
		parent::expire();
		$this->outcomes = [];
		$this->error = null;
	}

	public function getError(): ?Throwable
	{
		$this->getStorage();

		return $this->error;
	}

	/** The stage that failed, or null when no error occurred. */
	public function getStage(): ?string
	{
		$this->getStorage();

		return $this->stage;
	}

	/** @return list<Outcome> */
	public function getOutcomes(): array
	{
		$this->getStorage();

		return $this->outcomes;
	}
}
