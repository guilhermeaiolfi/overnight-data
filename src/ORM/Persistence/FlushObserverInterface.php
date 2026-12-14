<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

interface FlushObserverInterface
{
	public function beginFlush(?string $label = null): void;

	public function recordExecutedWrite(ExecutedWrite $write): void;

	public function afterCommit(FlushResult $result, ?string $label = null): void;

	public function endFlush(): void;
}
