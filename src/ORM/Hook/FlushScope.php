<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use DateTimeImmutable;
use LogicException;
use ON\Data\Hook\HookScope;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;

/** Access to persistence state for one point in a flush. */
abstract class FlushScope extends HookScope
{
	private ?Attempt $attempt;

	/** @internal */
	final public function __construct(Attempt $attempt)
	{
		parent::__construct($attempt->metadata);
		$this->attempt = $attempt;
	}

	final protected function expire(): void
	{
		parent::expire();
		$this->attempt = null;
	}

	final protected function active(): Attempt
	{
		return $this->attempt ?? throw new LogicException('Hook scope has expired.');
	}

	public function getResult(Record $target): Record
	{
		return $this->active()->getResult($target);
	}

	public function getCurrent(Record $record): Record
	{
		$attempt = $this->active();
		$result = $attempt->getResult($record);

		return $attempt->getStore()?->getCurrent($result) ?? $result;
	}

	public function resolve(ValueRef $reference): int|float|string|bool|null|ValueRef
	{
		return $this->active()->resolve($reference);
	}

	/** @return list<RelationMutationInterface> Local operations that contributed to the command. */
	public function getMutations(Command $command): array
	{
		return array_values($this->active()->plan->getPlannedMutations($command));
	}

	public function getNow(): DateTimeImmutable
	{
		return $this->active()->getNow();
	}
}
