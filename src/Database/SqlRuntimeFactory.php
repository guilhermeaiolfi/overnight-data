<?php

declare(strict_types=1);

namespace ON\Data\Database;

use ON\Data\DataRuntime;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Database\ConnectionConfig;
use ON\Database\Database;
use PDO;

final class SqlRuntimeFactory
{
	public function __construct(private readonly ?bool $insertReturning = null)
	{
	}

	public function connect(
		ConnectionConfig $config,
		?ConversionGateway $gateway = null,
		ScopeSet|ScopeContext|null $scopes = null,
	): DataRuntime {
		return self::fromDatabase(Database::connect(new ConnectionConfig(
			dsn: $config->dsn,
			username: $config->username,
			password: $config->password,
			options: $config->options,
			tablePrefix: $config->tablePrefix,
			insertReturning: $this->insertReturning ?? $config->insertReturning,
		)), $gateway, $scopes);
	}

	public function create(
		PDO $connection,
		?ConversionGateway $gateway = null,
		ScopeSet|ScopeContext|null $scopes = null,
	): DataRuntime {
		return self::fromDatabase(Database::fromPdo($connection, insertReturning: $this->insertReturning), $gateway, $scopes);
	}

	public static function fromDatabase(
		Database $database,
		?ConversionGateway $gateway = null,
		ScopeSet|ScopeContext|null $scopes = null,
	): DataRuntime {
		return DataRuntime::fromDatabase($database, $gateway, $scopes);
	}
}
