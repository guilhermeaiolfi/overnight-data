<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Exception;

use ON\Data\Database\DatabaseFamily;

final class UnsupportedDialectException extends SchemaException
{
	public static function forFamily(DatabaseFamily $family): self
	{
		return new self(sprintf('Schema introspection and DDL compilation are not supported for dialect "%s".', $family->value));
	}
}
