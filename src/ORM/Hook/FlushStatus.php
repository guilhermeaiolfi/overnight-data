<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\Hook\DispatchMode;
use ON\Data\Hook\HookScope;
use ON\Data\Hook\Metadata;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Planning\Attempt;
use Throwable;

/** Details shared by rollback, indeterminate, failure and finish handlers. */
final class FlushStatus extends HookScope
{
	/** @param list<Outcome> $outcomes */
	private function __construct(
		Metadata $metadata,
		private array $outcomes,
		private ?Throwable $error,
		private ?string $stage,
	) {
		parent::__construct($metadata);
	}

	/**
	 * @internal
	 * @param list<Closure> $handlers
	 * @return list<Throwable>
	 */
	public static function notify(array $handlers, Throwable|bool $subject, Attempt $attempt, ?string $stage = null, ?Throwable $error = null): array
	{
		if ($handlers === []) {
			return [];
		}
		$error = $subject instanceof Throwable ? $subject : $error;
		$scope = new self($attempt->metadata, $attempt->getOutcomes(), $error, $error === null ? null : $stage);

		return $scope->dispatch($handlers, $subject, mode: DispatchMode::Independent);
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
