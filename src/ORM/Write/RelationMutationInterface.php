<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use ON\Data\Record\Record;

interface RelationMutationInterface
{
	public function getOwner(): Record;

	public function getRelation(): string;

	public function getOrigin(): Origin;

	/** @return list<Record> */
	public function getTargets(): array;
}
