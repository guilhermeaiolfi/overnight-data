<?php

declare(strict_types=1);

namespace ON\Data\Hook;

use Closure;
use Throwable;

/** @internal Coordinates one hook point, including every continuation. */
final class HookDispatcher
{
	private bool $progressed = false;
	private bool $stalled = false;
	private ?Throwable $stallReason = null;

	private function __construct()
	{
	}

	/**
	 * @param list<Closure> $handlers
	 * @param ?Closure(): string $fingerprint
	 * @return list<Throwable>
	 */
	public static function dispatch(
		array $handlers,
		mixed $subject,
		HookScope $scope,
		?Closure $fingerprint = null,
		DispatchMode $mode = DispatchMode::FailFast,
	): array {
		$dispatcher = new self();
		$expire = $scope->enter($dispatcher);

		try {
			if ($mode !== DispatchMode::Independent) {
				return $dispatcher->run($handlers, $subject, $scope, $fingerprint, $mode);
			}

			$errors = [];
			foreach ($handlers as $handler) {
				try {
					$dispatcher->run([$handler], $subject, $scope, $fingerprint, DispatchMode::FailFast);
				} catch (Throwable $error) {
					$errors[] = $error;
				}
			}

			return $errors;
		} finally {
			$expire();
		}
	}

	/** Invoke a result-producing hook. Its result belongs to the caller, including closures. */
	public static function invoke(Closure $handler, mixed $subject, HookScope $scope, Binding $binding): mixed
	{
		$expire = $scope->enter(new self());
		$scope->setBinding($binding);

		try {
			return $handler($subject, $scope);
		} finally {
			$expire();
		}
	}

	public function reportProgress(): void
	{
		$this->progressed = true;
	}

	public function isStalled(): bool
	{
		return $this->stalled;
	}

	public function onStall(Throwable $reason): void
	{
		$this->stallReason ??= $reason;
	}

	/**
	 * Retry continuations while a handler completes or makes progress.
	 * Allow one stalled round before raising the first unresolved dependency.
	 *
	 * @param list<Closure> $pending
	 * @param ?Closure(): string $fingerprint
	 * @return list<Throwable>
	 */
	private function run(array $pending, mixed $subject, HookScope $scope, ?Closure $fingerprint, DispatchMode $mode): array
	{
		$errors = [];
		$this->stalled = false;

		while ($pending !== []) {
			$this->progressed = false;
			$this->stallReason = null;
			$next = [];

			foreach ($pending as $handler) {
				$before = $fingerprint !== null ? $fingerprint() : null;

				try {
					$result = $handler($subject, $scope);
				} catch (Throwable $error) {
					if ($mode === DispatchMode::FailFast) {
						throw $error;
					}
					$errors[] = $error;
					$result = null;
				}

				if ($result instanceof Closure) {
					$next[] = $result;
				} else {
					$this->progressed = true;
				}
				if ($fingerprint !== null && $fingerprint() !== $before) {
					$this->progressed = true;
				}
				if ($this->progressed) {
					$this->stalled = false;
				}
			}

			if ($this->stalled && $next !== []) {
				if ($this->stallReason !== null) {
					throw $this->stallReason;
				}

				break;
			}
			$this->stalled = ! $this->progressed;
			$pending = $next;
		}

		return $errors;
	}
}
