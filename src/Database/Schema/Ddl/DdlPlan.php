<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Ddl;

final readonly class DdlPlan
{
	/**
	 * @param list<DdlStatement> $statements
	 * @param list<string> $warnings
	 */
	public function __construct(
		public array $statements = [],
		public bool $requiresForeignKeysDisabled = false,
		public array $warnings = [],
	) {
	}

	public function isEmpty(): bool
	{
		return $this->statements === [];
	}

	public function hasDestructiveStatements(): bool
	{
		foreach ($this->statements as $statement) {
			if ($statement->destructive) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return list<string>
	 */
	public function sqlStatements(): array
	{
		return array_map(
			static fn (DdlStatement $statement): string => $statement->sql,
			$this->statements,
		);
	}
}
