<?php

declare(strict_types=1);

namespace ON\Data\Database;

use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Query\SelectBuilder;

/** @internal Keep verification reads on the same version of the rows as the write. */
enum WriteReadback
{
	case Standard;
	case Locked;

	public static function forBulkUpdate(Database $database): self
	{
		// Syntax support for RETURNING alone does not guarantee unchanged matches.
		return $database->dialect()->family()->is(DatabaseFamily::MySQL, DatabaseFamily::MariaDB)
			? self::Locked
			: self::Standard;
	}

	/** @return list<array<string, mixed>> */
	public function fetch(SelectBuilder $query): array
	{
		return $this === self::Locked ? $query->fetchAllForUpdate() : $query->fetchAll();
	}
}
