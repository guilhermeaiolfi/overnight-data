<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Blueprint;

use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\Ddl\DdlCompilerFactory;
use ON\Data\Database\Schema\Ddl\DdlPlan;
use ON\Data\Database\Schema\Diff\CreateTable;
use ON\Data\Database\Schema\Diff\DropTable;
use ON\Data\Database\Schema\Diff\SchemaDiff;
use ON\Data\Database\Schema\Exception\SchemaException;
use ON\Data\Database\Schema\Introspector\SchemaIntrospectorFactory;
use ON\Data\Database\Schema\SchemaNaming;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Database\Sql\Dialect\DialectFactory;

final class SchemaBuilder
{
	private readonly SchemaSynchronizer $synchronizer;

	public function __construct(
		private readonly ConnectionInterface $connection,
		?SchemaSynchronizer $synchronizer = null,
	) {
		$this->synchronizer = $synchronizer ?? new SchemaSynchronizer();
	}

	public function hasTable(string $table): bool
	{
		$qualified = SchemaNaming::qualifyTable($table, $this->connection->tablePrefix());
		$schema = SchemaIntrospectorFactory::forConnection($this->connection)
			->introspect($this->connection, [$qualified]);

		return $schema->hasTable($qualified);
	}

	/**
	 * @param callable(TableBlueprint): void $define
	 */
	public function createTable(string $table, callable $define): DdlPlan
	{
		$blueprint = new TableBlueprint($table, $this->connection->tablePrefix());
		$define($blueprint);
		$tableSchema = $blueprint->toTableSchema();

		$diff = new SchemaDiff(
			operations: [new CreateTable($tableSchema)],
			fromSchema: new DatabaseSchema(),
			toSchema: new DatabaseSchema([$tableSchema->name => $tableSchema]),
		);

		return $this->compileAndApply($diff);
	}

	/**
	 * @param callable(TableAlterBlueprint): void $alter
	 */
	public function alterTable(string $table, callable $alter): DdlPlan
	{
		$prefix = $this->connection->tablePrefix();
		$qualified = SchemaNaming::qualifyTable($table, $prefix);
		$introspected = SchemaIntrospectorFactory::forConnection($this->connection)
			->introspect($this->connection, [$qualified]);
		$fromTable = $introspected->getTable($qualified);

		if ($fromTable === null) {
			throw new SchemaException(sprintf('Cannot alter missing table "%s".', $qualified));
		}

		$blueprint = new TableAlterBlueprint();
		$alter($blueprint);
		$diff = $blueprint->toDiff($fromTable, DialectFactory::forConnection($this->connection), $prefix);

		return $this->compileAndApply($diff);
	}

	public function dropTable(string $table, bool $ifExists = false): DdlPlan
	{
		$qualified = SchemaNaming::qualifyTable($table, $this->connection->tablePrefix());
		$introspected = SchemaIntrospectorFactory::forConnection($this->connection)
			->introspect($this->connection, [$qualified]);
		$existing = $introspected->getTable($qualified);

		if ($existing === null) {
			if ($ifExists) {
				return new DdlPlan();
			}

			throw new SchemaException(sprintf('Cannot drop missing table "%s".', $qualified));
		}

		$diff = new SchemaDiff(
			operations: [new DropTable($existing)],
			fromSchema: new DatabaseSchema([$qualified => $existing]),
			toSchema: new DatabaseSchema(),
		);

		return $this->compileAndApply($diff);
	}

	private function compileAndApply(SchemaDiff $diff): DdlPlan
	{
		$plan = DdlCompilerFactory::forConnection($this->connection)->compile($diff);
		$this->synchronizer->applyPlan($plan, $this->connection);

		return $plan;
	}
}
