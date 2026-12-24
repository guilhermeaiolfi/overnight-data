<?php

declare(strict_types=1);

namespace ON\Data\ORM\Planning;

use InvalidArgumentException;

final readonly class ExpectedAffectedRows
{
	private function __construct(
		public string $mode,
		public ?int $expected = null,
	) {
	}

	public static function exactly(int $count): self
	{
		if ($count < 0) {
			throw new InvalidArgumentException('ExpectedAffectedRows::exactly() requires a non-negative integer.');
		}

		return new self('exactly', $count);
	}

	public static function zeroOrOne(): self
	{
		return new self('zero_or_one');
	}

	/** Proposta para lotes (0..N linhas). */
	public static function any(): self
	{
		return new self('any');
	}

	public function accepts(int $affectedOrMatched): bool
	{
		return match ($this->mode) {
			'exactly' => $affectedOrMatched === $this->expected,
			'zero_or_one' => $affectedOrMatched === 0 || $affectedOrMatched === 1,
			'any' => $affectedOrMatched >= 0,
			default => false,
		};
	}
}
