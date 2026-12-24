<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Record\Record;
use ON\Data\ORM\Write\ChangeSet;

final class Planning
{
	use HookScope;

	public function primaryCommandFor(Record $record): ?Command
	{
		return $this->active()->primaryCommandFor($record);
	}

	public function addCommand(Command $command): void
	{
		$this->active()->addCommand($command);
	}

	public function replacePrimaryCommand(ChangeSet $source, Command $replacement): void
	{
		$this->active()->replacePrimaryCommand($source, $replacement);
	}
}
