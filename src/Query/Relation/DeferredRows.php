<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use Closure;
use ON\Data\Query\Result\RepresentationBuilder;
use ON\Data\Record\Record;

/** @internal Own the loaded target graph until the last deferred placement is released. */
final readonly class DeferredRows
{
	public function __construct(private RootLoadBranch $root, private RepresentationBuilder $builder)
	{
	}

	/** @return Closure(): array<string, mixed> */
	public function projection(Record $record): Closure
	{
		return fn (): array => $this->builder->project($this->root, $record);
	}

	public function __destruct()
	{
		$this->root->releaseSelections();
	}
}
