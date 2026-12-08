<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Record\RecordSnapshot;

interface FlushScopeInterface
{
	public function recordCommand(CommandInterface $command, CommandResult $result, ?RecordSnapshot $record = null): void;

	public function afterCommit(): void;

	public function end(): void;
}
