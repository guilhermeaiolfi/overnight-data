<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use function array_values;
use Closure;
use ON\Data\ORM\Planning\Attempt;
use Throwable;

/**
 * Cooperative hook dispatcher:
 * - null/void ends participation (counts as progress);
 * - Closure replaces participation with a continuation at the same point and arguments;
 * - Re-evaluates pending handlers while progress occurs (completion, observed state change, or reportProgress());
 * - Without progress, offers one opportunity with $attempt->isStalled() === true;
 *   if progress occurs, returns to the normal cycle. A confirmed stall raises the supplied reason, if any.
 */
enum HookDispatcher
{
	/** Stop on the first thrown error. */
	case FailFast;
	/** Let observers cooperate in rounds, collecting their errors in order. */
	case CollectErrors;
	/** Run each handler and its continuations independently, even after a failure. */
	case Independent;

	/**
	 * @internal
	 * @param list<Closure> $handlers
	 * @param list<mixed> $args
	 * @param ?Closure(): string $stateFingerprint
	 * @return list<Throwable>
	 */
	public function dispatch(
		array $handlers,
		array $args,
		Attempt $attempt,
		?Closure $stateFingerprint = null,
	): array {
		if ($this === self::Independent) {
			$errors = [];
			foreach ($handlers as $handler) {
				try {
					self::FailFast->dispatch([$handler], $args, $attempt, $stateFingerprint);
				} catch (Throwable $error) {
					$errors[] = $error;
				}
			}

			return $errors;
		}
		if ($handlers === []) {
			return [];
		}

		$errors = [];
		/** @var array<int, Closure> $pending */
		$pending = array_values($handlers);
		$stalledRound = false;

		try {
			while ($pending !== []) {
				$attempt->markStalled($stalledRound);
				$progressed = false;
				$nextPending = [];

				foreach ($pending as $idx => $handler) {
					if ($progressed && $attempt->isStalled()) {
						$attempt->markStalled(false);
					}
					$verBefore = $attempt->progressVersion();
					$fpBefore = $stateFingerprint !== null ? $stateFingerprint() : '';

					try {
						$result = $handler(...$args);
					} catch (Throwable $error) {
						if ($this === self::FailFast) {
							throw $error;
						}
						$errors[] = $error;
						$progressed = true;

						continue;
					}

					$verAfter = $attempt->progressVersion();
					$fpAfter = $stateFingerprint !== null ? $stateFingerprint() : '';

					if ($verAfter !== $verBefore || $fpAfter !== $fpBefore) {
						$progressed = true;
					}

					if ($result instanceof Closure) {
						$nextPending[$idx] = $result;
					} else {
						// Ending participation (void/null) counts as progress.
						$progressed = true;
					}
				}

				$pending = $nextPending;
				if ($pending === []) {
					break;
				}

				if ($progressed) {
					$stalledRound = false;

					continue;
				}

				if (! $stalledRound) {
					$stalledRound = true;

					continue;
				}

				if (($reason = $attempt->getStallReason()) !== null) {
					throw $reason;
				}

				break;
			}
		} finally {
			$attempt->markStalled(false);
		}

		return $errors;
	}
}
