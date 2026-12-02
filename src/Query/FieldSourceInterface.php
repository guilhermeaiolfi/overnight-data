<?php

declare(strict_types=1);

namespace ON\Data\Query;

use ON\Data\Query\Expression\ValueExpressionInterface;

interface FieldSourceInterface
{
	/**
	 * @return list<string>
	 */
	public function getPath(): array;

	public function field(string $name): ValueExpressionInterface;
}
