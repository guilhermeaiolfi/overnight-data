<?php

declare(strict_types=1);

namespace ON\Data\ORM;

use Closure;
use Throwable;

/**
 * In-memory savepoint capturing all session stores and tracked state objects in-place.
 *
 * @internal
 */
final class SessionCheckpoint
{
	/** @param list<Closure(): void> $restorers */
	private function __construct(private readonly array $restorers)
	{
	}

	public static function capture(SessionContext $context): self
	{
		return new self([
			$context->getRecords()->checkpoint(),
			$context->getRepresentations()->checkpoint(),
			$context->getRelations()->checkpoint(),
			$context->getIntents()->checkpoint(),
		]);
	}

	/**
	 * @template T
	 * @param Closure(): T $operation
	 * @return T
	 */
	public static function atomic(SessionContext $context, Closure $operation): mixed
	{
		$checkpoint = self::capture($context);

		try {
			return $operation();
		} catch (Throwable $exception) {
			$checkpoint->restore();

			throw $exception;
		}
	}

	public function restore(): void
	{
		foreach ($this->restorers as $restore) {
			$restore();
		}
	}
}
