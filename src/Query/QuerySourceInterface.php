<?php

declare(strict_types=1);

namespace ON\Data\Query;

use ON\Data\Query\Expression\StarExpression;

interface QuerySourceInterface extends FieldSourceInterface
{
	public function getQuery(): SelectQuery;

	public function all(): StarExpression;
}
