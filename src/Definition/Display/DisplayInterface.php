<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

interface DisplayInterface
{
	public function getType(): string;

	/**
	 * @return array<string, mixed>
	 */
	public function getOptions(): array;
}
