<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use InvalidArgumentException;

final readonly class SqlDefault
{
	public string $expression;

	public function __construct(string $expression)
	{
		$trimmed = trim($expression);
		if ($trimmed === '') {
			throw new InvalidArgumentException('SQL default expression cannot be empty.');
		}

		$this->expression = $trimmed;
	}

	public static function raw(string $expression): self
	{
		return new self($expression);
	}

	public static function currentTimestamp(): self
	{
		return new self('CURRENT_TIMESTAMP');
	}

	public static function currentDate(): self
	{
		return new self('CURRENT_DATE');
	}

	public static function currentTime(): self
	{
		return new self('CURRENT_TIME');
	}

	/**
	 * @return array{__sql_default: string}
	 */
	public function toArray(): array
	{
		return ['__sql_default' => $this->expression];
	}

	/**
	 * @param array<array-key, mixed> $data
	 */
	public static function fromArray(array $data): ?self
	{
		if (count($data) !== 1 || ! isset($data['__sql_default']) || ! is_string($data['__sql_default'])) {
			return null;
		}

		return new self($data['__sql_default']);
	}

	public function equals(self $other): bool
	{
		return self::normalize($this->expression) === self::normalize($other->expression);
	}

	private static function normalize(string $expression): string
	{
		$collapsed = preg_replace('/\s+/', ' ', trim($expression));

		return strtoupper($collapsed ?? trim($expression));
	}
}
