<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use ON\Data\ORM\Write\ChangeSet;

final class AfterExecution
{
	use HookScope;
	use ProvisionalValues;

	public function schedule(ChangeSet $change): void
	{
		$this->active()->schedule($change);
	}
}
