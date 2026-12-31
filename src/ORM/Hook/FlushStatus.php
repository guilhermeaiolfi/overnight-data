<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Planning\Attempt;
use Throwable;

/** Details shared by rollback, indeterminate, failure and finish handlers. */
final class FlushStatus extends HookScope
{
	private ?Throwable $error;
	private ?string $stage;

	/**
	 * @internal
	 * @param list<Closure> $handlers
	 * @return list<Throwable>
	 */
	public static function notify(array $handlers, Throwable|bool $subject, Attempt $attempt, ?string $stage = null, ?Throwable $error = null): array
	{
		$scope = new self($attempt);
		$scope->error = $subject instanceof Throwable ? $subject : $error;
		$scope->stage = $scope->error === null ? null : $stage;

		return $scope->invoke($handlers, $subject, dispatcher: HookDispatcher::Independent);
	}

	public function getError(): ?Throwable
	{
		$this->active();

		return $this->error;
	}

	/** The stage that failed, or null when no error occurred. */
	public function getStage(): ?string
	{
		$this->active();

		return $this->stage;
	}

	/** @return list<Outcome> */
	public function getOutcomes(): array
	{
		return $this->active()->getOutcomes();
	}
}
