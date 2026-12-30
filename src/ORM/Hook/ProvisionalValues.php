<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use ON\Data\Key;
use ON\Data\Record\Record;

trait ProvisionalValues
{
	public function provisionalKey(Record $record): ?Key
	{
		return $this->active()->provisionalKey($record);
	}
}
