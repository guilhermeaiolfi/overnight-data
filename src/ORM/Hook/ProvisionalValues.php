<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use ON\Data\Key;
use ON\Data\ORM\Record\Record;

trait ProvisionalValues
{
	public function provisionalKey(Record $record): ?Key
	{
		return $this->active()->provisionalKey($record);
	}

	public function provisionalField(Record $record, string $field, bool &$found = false): mixed
	{
		return $this->active()->provisionalField($record, $field, $found);
	}
}
