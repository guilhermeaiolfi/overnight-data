<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use ON\Data\ORM\Write\ChangeSet;

final class AfterExecution
{
	use TransactionReads;

	public function schedule(ChangeSet $change): void
	{
		$this->active()->schedule($change);
	}
}
