<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

/**
 * Read-only UI display configuration contract.
 */
interface DisplayInterface
{
	public function getType(): string;

	/**
	 * @return array<string, mixed>
	 */
	public function getOptions(): array;
}
