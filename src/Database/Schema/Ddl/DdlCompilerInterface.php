<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Ddl;

use ON\Data\Database\Schema\Diff\SchemaDiff;

interface DdlCompilerInterface
{
	public function compile(SchemaDiff $diff): DdlPlan;
}
