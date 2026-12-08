<?php

declare(strict_types=1);

namespace ON\Data\Database\Sql;

/** Selects which result to read from a single-row INSERT. */
enum InsertResultMode
{
	case AffectedRows;
	case Returning;
	case InsertId;
}
