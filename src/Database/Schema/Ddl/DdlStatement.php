<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Ddl;

final readonly class DdlStatement
{
	public function __construct(
		public string $sql,
		public bool $destructive = false,
		public bool $irreversible = false,
		public ?string $comment = null,
	) {
	}
}
