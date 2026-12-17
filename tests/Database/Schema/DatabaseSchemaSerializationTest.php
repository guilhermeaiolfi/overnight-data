<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Schema;

use ON\Data\Database\Schema\ColumnSchema;
use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\Diff\AlterColumn;
use ON\Data\Database\Schema\Diff\SchemaComparator;
use ON\Data\Database\Schema\ForeignKeySchema;
use ON\Data\Database\Schema\IndexSchema;
use ON\Data\Database\Schema\RegistrySchemaBuilder;
use ON\Data\Database\Schema\TableSchema;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Mapper\StorageType;
use PHPUnit\Framework\TestCase;

final class DatabaseSchemaSerializationTest extends TestCase
{
	public function testDatabaseSchemaRoundTripsThroughJsonAndCanonicalDiffDetectsPrecisionChanges(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->unsigned()->end()
			->field('email', 'string')->maxLength(180)->unique(true)->end()
			->field('balance', 'decimal')->decimal(12, 4)->unsigned()->default('0.00')->end()
			->field('created_at', 'datetime')->default(SqlDefault::currentTimestamp())->end()
			->end();
		$registry = $definitions->build();

		$built = (new RegistrySchemaBuilder())->build($registry);
		$original = new DatabaseSchema([
			'users' => new TableSchema(
				name: 'users',
				columns: $built->getTable('users')->columns,
				primaryKey: ['id'],
				indexes: $built->getTable('users')->indexes,
				foreignKeys: [
					new ForeignKeySchema(
						name: 'fk_users_org_id',
						columns: ['org_id'],
						referencedTable: 'orgs',
						referencedColumns: ['id'],
						onDelete: ForeignKeyAction::SET_NULL,
						onUpdate: ForeignKeyAction::CASCADE,
					),
				],
				primaryKeyConstraintName: 'custom_users_pk',
			),
		]);

		$json = json_encode($original->toArray(), JSON_THROW_ON_ERROR);
		/** @var array<string, mixed> $decoded */
		$decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
		$restored = DatabaseSchema::fromArray($decoded);

		self::assertSame([], (new SchemaComparator())->compare($original, $restored)->operations);
		self::assertSame('custom_users_pk', $restored->getTable('users')?->primaryKeyConstraintName);

		$definitions = new Definitions();
		$definitions->collection('user')
			->table('users')
			->primaryKey('id')
			->field('id', 'bigint')->autoIncrement(true)->unsigned()->end()
			->field('email', 'string')->maxLength(255)->unique(true)->end()
			->field('balance', 'decimal')->decimal(10, 2)->unsigned()->default('0.00')->end()
			->field('created_at', 'datetime')->default(SqlDefault::currentTimestamp())->end()
			->end();
		$v2 = $definitions->build();

		$desired = (new RegistrySchemaBuilder())->build($v2);
		$diff = (new SchemaComparator())->compare($built, $desired);

		// Canonical diff (dialect: null) detects int->bigint, string(180)->string(255), and destructive decimal(12,4)->decimal(10,2).
		$alters = array_values(array_filter(
			$diff->operations,
			static fn ($op): bool => $op instanceof AlterColumn,
		));
		self::assertCount(3, $alters);
		self::assertFalse($alters[0]->isDestructive()); // id: int -> bigint
		self::assertFalse($alters[1]->isDestructive()); // email: 180 -> 255
		self::assertTrue($alters[2]->isDestructive());  // balance: (12,4) -> (10,2)
	}

	public function testStripTablePrefixRemovesPrefixesFromTablesQualifiedNamesAndForeignKeys(): void
	{
		$prefixed = new DatabaseSchema([
			'app_users' => new TableSchema(
				name: 'app_users',
				columns: ['id' => new ColumnSchema('id', StorageType::int())],
				primaryKey: ['id'],
				indexes: [new IndexSchema('uniq_app_users_id', ['id'], true, true)],
			),
			'audit.app_events' => new TableSchema(
				name: 'audit.app_events',
				columns: ['id' => new ColumnSchema('id', StorageType::uuid())],
				primaryKey: ['id'],
				foreignKeys: [
					new ForeignKeySchema('fk_audit_events_user', ['user_id'], 'app_users', ['id']),
				],
			),
		]);

		$stripped = $prefixed->stripTablePrefix('app_');

		self::assertTrue($stripped->hasTable('users'));
		self::assertTrue($stripped->hasTable('audit.events'));
		self::assertFalse($stripped->hasTable('app_users'));
		self::assertSame('users', $stripped->getTable('audit.events')?->foreignKeys[0]->referencedTable);
	}

	public function testWithTablePrefixQualifiesTablesQualifiedNamesAndForeignKeysAndRoundTrips(): void
	{
		$canonical = new DatabaseSchema([
			'users' => new TableSchema(
				name: 'users',
				columns: ['id' => new ColumnSchema('id', StorageType::int())],
				primaryKey: ['id'],
				primaryKeyConstraintName: 'pk_users',
			),
			'public.events' => new TableSchema(
				name: 'public.events',
				columns: ['id' => new ColumnSchema('id', StorageType::uuid())],
				primaryKey: ['id'],
				foreignKeys: [
					new ForeignKeySchema('fk_events_user', ['user_id'], 'public.users', ['id']),
				],
			),
		]);

		$prefixed = $canonical->withTablePrefix('app_');

		self::assertTrue($prefixed->hasTable('app_users'));
		self::assertTrue($prefixed->hasTable('public.app_events'));
		self::assertSame('pk_users', $prefixed->getTable('app_users')?->primaryKeyConstraintName);
		self::assertSame('public.app_users', $prefixed->getTable('public.app_events')?->foreignKeys[0]->referencedTable);

		$roundTripped = $prefixed->stripTablePrefix('app_');
		self::assertSame([], (new SchemaComparator())->compare($canonical, $roundTripped)->operations);
	}
}
