<?php

declare(strict_types=1);

namespace ON\Data\Hook;

use function array_values;
use Closure;
use LogicException;
use Throwable;

/** One hook dispatch and its continuations. Only metadata is shared between scopes. */
class HookScope
{
	private ?Metadata $metadata;
	private bool $dispatched = false;
	private int $progressVersion = 0;
	private bool $stalled = false;
	private ?Throwable $stallReason = null;

	/** @internal */
	public function __construct(Metadata $metadata)
	{
		$this->metadata = $metadata;
	}

	private function __clone()
	{
	}

	/**
	 * @internal
	 * @param list<Closure> $handlers
	 * @return list<Throwable>
	 */
	final public function dispatch(
		array $handlers,
		mixed $subject,
		?Closure $fingerprint = null,
		DispatchMode $mode = DispatchMode::FailFast,
	): array {
		$this->getStorage();
		if ($this->dispatched) {
			throw new LogicException('A hook scope can only be dispatched once.');
		}
		$this->dispatched = true;

		try {
			if ($mode !== DispatchMode::Independent) {
				return $this->run($handlers, $subject, $mode, $fingerprint);
			}

			$errors = [];
			foreach ($handlers as $handler) {
				try {
					$this->run([$handler], $subject, DispatchMode::FailFast, $fingerprint);
				} catch (Throwable $error) {
					$errors[] = $error;
				}
			}

			return $errors;
		} finally {
			$this->expire();
		}
	}

	protected function expire(): void
	{
		$this->metadata = null;
		$this->stallReason = null;
	}

	final protected function getStorage(): Metadata
	{
		return $this->metadata ?? throw new LogicException('Hook scope has expired.');
	}

	/** Omit the subject to share a value across the whole operation. */
	final public function metadata(string $key, mixed $value, ?object $subject = null): void
	{
		if ($this->getStorage()->set($key, $value, $subject)) {
			$this->progressVersion++;
		}
	}

	final public function getMetadata(string $key, mixed $default = null, ?object $subject = null): mixed
	{
		return $this->getStorage()->get($key, $default, $subject);
	}

	final public function reportProgress(): void
	{
		$this->getStorage();
		$this->progressVersion++;
	}

	final public function isStalled(): bool
	{
		$this->getStorage();

		return $this->stalled;
	}

	final protected function onStall(Throwable $reason): void
	{
		$this->getStorage();
		$this->stallReason ??= $reason;
	}

	/**
	 * Retry continuations while some handler completes or reports progress.
	 * Allow one stalled round before raising the first unresolved dependency.
	 *
	 * @param list<Closure> $handlers
	 * @param ?Closure(): string $stateFingerprint
	 * @return list<Throwable>
	 */
	private function run(array $handlers, mixed $subject, DispatchMode $mode, ?Closure $stateFingerprint): array
	{
		$errors = [];
		/** @var array<int, Closure> $pending */
		$pending = array_values($handlers);
		$stalledRound = false;

		while ($pending !== []) {
			$this->stalled = $stalledRound;
			$this->stallReason = null;
			$progressed = false;
			$nextPending = [];

			foreach ($pending as $idx => $handler) {
				if ($progressed && $this->stalled) {
					$this->stalled = false;
					$this->stallReason = null;
				}
				$verBefore = $this->progressVersion;
				$fpBefore = $stateFingerprint !== null ? $stateFingerprint() : '';

				try {
					$result = $handler($subject, $this);
				} catch (Throwable $error) {
					if ($mode === DispatchMode::FailFast) {
						throw $error;
					}
					$errors[] = $error;
					$progressed = true;

					continue;
				}

				$verAfter = $this->progressVersion;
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

			if (($reason = $this->stallReason) !== null) {
				throw $reason;
			}

			break;
		}

		return $errors;
	}
}
