<?php

declare(strict_types=1);

namespace ON\Data\Policy\Exception;

use RuntimeException;
use Throwable;

/**
 * Transport-neutral authorization denial indicating whether the caller was a guest.
 *
 * Never retains the caller identity or transport-specific status codes.
 */
final class AccessDeniedException extends RuntimeException
{
	private readonly bool $guest;

	public function __construct(bool $guest = false, string $message = 'Access denied.', ?Throwable $previous = null)
	{
		$this->guest = $guest;
		parent::__construct($message, 0, $previous);
	}

	public static function forUser(mixed $user, string $message = 'Access denied.', ?Throwable $previous = null): self
	{
		return new self($user === null, $message, $previous);
	}

	public function isGuest(): bool
	{
		return $this->guest;
	}
}
