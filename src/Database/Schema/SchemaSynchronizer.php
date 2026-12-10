<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Database\Schema\Ddl\DdlCompilerFactory;
use ON\Data\Database\Schema\Ddl\DdlPlan;
use ON\Data\Database\Schema\Diff\SchemaComparator;
use ON\Data\Database\Schema\Diff\SchemaDiff;
use ON\Data\Database\Schema\Exception\DestructiveSchemaChangeException;
use ON\Data\Database\Schema\Exception\SchemaException;
use ON\Data\Database\Schema\Introspector\SchemaIntrospectorFactory;
use ON\Data\Database\Sql\Dialect\DialectFactory;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;

final class SchemaSynchronizer
{
	private readonly RegistrySchemaBuilder $schemaBuilder;

	private readonly SchemaComparator $comparator;

	public function __construct(
		?ConversionGateway $gateway = null,
		?RegistrySchemaBuilder $schemaBuilder = null,
		?SchemaComparator $comparator = null,
	) {
		$this->schemaBuilder = $schemaBuilder ?? new RegistrySchemaBuilder($gateway);
		$this->comparator = $comparator ?? new SchemaComparator();
	}

	/**
	 * @param string|list<string>|null $databases
	 */
	public function buildSchema(
		Registry $registry,
		string|array|null $databases = null,
		string $tablePrefix = '',
	): DatabaseSchema {
		return $this->schemaBuilder->build($registry, $databases, $tablePrefix);
	}

	/**
	 * @param string|list<string>|null $databases
	 */
	public function diff(
		Registry $registry,
		ConnectionInterface $connection,
		string|array|null $databases = null,
		bool $dropUnmanagedTables = false,
	): SchemaDiff {
		$dialect = DialectFactory::forConnection($connection);
		$introspector = SchemaIntrospectorFactory::forConnection($connection);

		$desired = $this->schemaBuilder->build($registry, $databases, $connection->tablePrefix());
		$tables = $dropUnmanagedTables ? null : $desired->tableNames();
		$actual = $introspector->introspect($connection, $tables);

		return $this->comparator->compare($actual, $desired, $dialect, $dropUnmanagedTables);
	}

	public function compile(SchemaDiff $diff, ConnectionInterface $connection): DdlPlan
	{
		return DdlCompilerFactory::forConnection($connection)->compile($diff);
	}

	/**
	 * @param string|list<string>|null $databases
	 */
	public function push(
		Registry $registry,
		ConnectionInterface $connection,
		string|array|null $databases = null,
		bool $dryRun = false,
		bool $acceptDataLoss = false,
		bool $dropUnmanagedTables = false,
	): SchemaPushResult {
		$diff = $this->diff($registry, $connection, $databases, $dropUnmanagedTables);
		$plan = $this->compile($diff, $connection);

		if (! $dryRun && ! $acceptDataLoss && $diff->hasDestructiveOperations()) {
			throw new DestructiveSchemaChangeException($diff);
		}

		if ($dryRun || $plan->isEmpty()) {
			return new SchemaPushResult($diff, $plan, applied: false);
		}

		$this->applyPlan($plan, $connection);

		return new SchemaPushResult($diff, $plan, applied: true);
	}

	public function applyPlan(DdlPlan $plan, ConnectionInterface $connection): void
	{
		if ($plan->isEmpty()) {
			return;
		}

		$family = $connection->family();

		if ($family === DatabaseFamily::Sqlite && $plan->requiresForeignKeysDisabled) {
			if ($connection->isInTransaction() === true) {
				$fkState = $connection->fetchOne('PRAGMA foreign_keys');
				if ((int) ($fkState['foreign_keys'] ?? 1) !== 0) {
					throw new SchemaException(
						'SQLite schema rebuilds require an idle connection outside an active transaction so PRAGMA foreign_keys = OFF takes effect.',
					);
				}

				foreach ($plan->statements as $statement) {
					$connection->execute($statement->sql);
				}

				return;
			}

			$connection->execute('PRAGMA foreign_keys = OFF');

			try {
				$connection->transaction(function () use ($plan, $connection): void {
					foreach ($plan->statements as $statement) {
						$connection->execute($statement->sql);
					}

					$violations = $connection->fetchAll('PRAGMA foreign_key_check');
					if ($violations !== []) {
						$first = $violations[0];

						throw new SchemaException(sprintf(
							'Foreign key integrity check failed after SQLite table rebuild on table "%s" (rowid %s, referenced "%s").',
							(string) ($first['table'] ?? 'unknown'),
							(string) ($first['rowid'] ?? '?'),
							(string) ($first['parent'] ?? 'unknown'),
						));
					}
				});
			} finally {
				$connection->execute('PRAGMA foreign_keys = ON');
			}

			return;
		}

		if ($family === DatabaseFamily::MySQL || $family === DatabaseFamily::MariaDB) {
			foreach ($plan->statements as $statement) {
				$connection->execute($statement->sql);
			}

			return;
		}

		$execute = static function () use ($plan, $connection): void {
			foreach ($plan->statements as $statement) {
				$connection->execute($statement->sql);
			}
		};

		if ($connection->isInTransaction() === true) {
			$execute();

			return;
		}

		$connection->transaction($execute);
	}
}
