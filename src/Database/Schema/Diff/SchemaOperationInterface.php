<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

interface SchemaOperationInterface
{
	public function isDestructive(): bool;

	public function tableName(): string;

	public function describe(): string;

	public function inverse(): self;
}
