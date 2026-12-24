<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use ON\Data\ORM\Record\Record;

final class Enrichment
{
	use HookScope;

	public function isCreating(Record $record): bool
	{
		return $this->active()->hasPendingCreate($record);
	}
}
