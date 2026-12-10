<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema;

use ON\Data\Database\Schema\Ddl\DdlPlan;
use ON\Data\Database\Schema\Diff\SchemaDiff;

final readonly class SchemaPushResult
{
	public function __construct(
		public SchemaDiff $diff,
		public DdlPlan $plan,
		public bool $applied,
	) {
	}

	public function isEmpty(): bool
	{
		return $this->diff->isEmpty();
	}
}
