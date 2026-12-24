<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke\Support;

use ON\Data\DataRuntime;
use ON\Database\Database;
use PDO;

final class SqliteMemoryHarness
{
	public readonly Database $sql;
	public readonly DataRuntime $database;

	private function __construct(public readonly PDO $pdo)
	{
		$this->sql = Database::fromPdo($pdo);
		$this->database = DataRuntime::fromDatabase($this->sql);
	}

	public static function create(): self
	{
		return new self(new PDO('sqlite::memory:'));
	}

	public function exec(string $sql): void
	{
		$this->sql->sql($sql);
	}

	/**
	 * @param list<mixed> $parameters
	 *
	 * @return array<string, mixed>|null
	 */
	public function fetchRow(string $sql, array $parameters = []): ?array
	{
		return $this->sql->fetchOne($sql, $parameters);
	}
}
