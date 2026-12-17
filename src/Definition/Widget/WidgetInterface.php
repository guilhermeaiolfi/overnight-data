<?php

declare(strict_types=1);

namespace ON\Data\Definition\Widget;

/**
 * Read-only UI editor widget configuration contract.
 */
interface WidgetInterface
{
	/**
	 * @return array<string, mixed>
	 */
	public function getOptions(): array;
}
