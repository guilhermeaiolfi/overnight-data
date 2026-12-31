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
final class HookDispatcher
{
	/**
	 * @param list<Closure> $handlers
	 * @param list<mixed> $args
	 * @param ?Closure(): string $stateFingerprint
	 */
	public static function dispatch(
		array $handlers,
		array $args,
		Attempt $attempt,
		?Closure $stateFingerprint = null,
	): void {
		self::run($handlers, $args, $attempt, $stateFingerprint);
	}

	/**
	 * Dispatch observers in cooperative rounds and collect failures in order.
	 *
	 * @internal
	 * @param list<Closure> $handlers
	 * @param list<mixed> $args
	 * @return list<Throwable>
	 */
	public static function dispatchObservers(array $handlers, array $args, Attempt $attempt): array
	{
		return self::run($handlers, $args, $attempt, collectErrors: true);
	}

	/**
	 * @param list<Closure> $handlers
	 * @param list<mixed> $args
	 * @param ?Closure(): string $stateFingerprint
	 * @return list<Throwable>
	 */
	private static function run(
		array $handlers,
		array $args,
		Attempt $attempt,
		?Closure $stateFingerprint = null,
		bool $collectErrors = false,
	): array {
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
						if (! $collectErrors) {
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

	/**
	 * Run cleanup handlers (e.g. FinishHook::Finished), ensuring all run
	 * even if one throws, and returning any secondary errors.
	 *
	 * @param list<Closure> $handlers
	 * @param list<mixed> $args
	 * @return list<Throwable>
	 */
	public static function dispatchBestEffort(array $handlers, array $args, Attempt $attempt): array
	{
		$errors = [];
		foreach ($handlers as $handler) {
			try {
				self::dispatch([$handler], $args, $attempt);
			} catch (Throwable $e) {
				$errors[] = $e;
			}
		}

		return $errors;
	}
}
