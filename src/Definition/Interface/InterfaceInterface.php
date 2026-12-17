<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

/**
 * Read-only UI editor widget configuration contract.
 */
interface InterfaceInterface
{
	/**
	 * @return array<string, mixed>
	 */
	public function getOptions(): array;
}
