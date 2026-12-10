<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;

enum ForeignKeyAction: string
{
	case NO_ACTION = 'NO ACTION';
	case RESTRICT = 'RESTRICT';
	case CASCADE = 'CASCADE';
	case SET_NULL = 'SET NULL';
	case SET_DEFAULT = 'SET DEFAULT';

	public static function fromString(string $action): self
	{
		$normalized = strtoupper(str_replace(['_', '-'], ' ', trim($action)));
		$normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;

		return self::tryFrom($normalized) ?? throw new InvalidArgumentException(sprintf(
			'Unknown foreign key action "%s". Expected one of: NO ACTION, RESTRICT, CASCADE, SET NULL, SET DEFAULT.',
			$action,
		));
	}
}
