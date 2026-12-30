<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

/** @internal A correlation or identity component already in database form. */
final class RecordLiteral extends LiteralExpression
{
	public function __construct(int|float|string|bool $value)
	{
		parent::__construct($value);
	}
}
