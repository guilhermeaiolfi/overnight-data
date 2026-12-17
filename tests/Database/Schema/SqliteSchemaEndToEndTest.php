<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Schema;

use ON\Data\Database\ConnectionConfig;
use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Schema\Ddl\DdlCompilerFactory;
use ON\Data\Database\Schema\Diff\AddColumn;
use ON\Data\Database\Schema\Diff\AddIndex;
use ON\Data\Database\Schema\Diff\AlterColumn;
use ON\Data\Database\Schema\Diff\DropColumn;
use ON\Data\Database\Schema\Diff\DropTable;
use ON\Data\Database\Schema\Diff\SchemaOperationInterface;
use ON\Data\Database\Schema\Exception\DestructiveSchemaChangeException;
use ON\Data\Database\Schema\Exception\SchemaException;
use ON\Data\Database\Schema\Introspector\SchemaIntrospectorFactory;
use ON\Data\Database\Schema\SchemaSynchronizer;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\SqlDefault;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Definition\Relation\MutableM2MRelation;
use PHPUnit\Framework\TestCase;

final class SqliteSchemaEndToEndTest extends TestCase
{
	public function testPushIsIdempotentHandlesUnmanagedTablesAndEnforcesForeignKeys(): void
	{
		$connection = PdoConnection::connect(new ConnectionConfig('sqlite::memory:'));
		$connection->execute('PRAGMA foreign_keys = ON');
		$connection->execute('CREATE TABLE legacy_audit (id INTEGER PRIMARY KEY AUTOINCREMENT, note TEXT)');

		$registry = $this->baseRegistry();
		// Round-trip through var_export to verify cache compatibility with full schema generation.
		/** @var array<string, mixed> $exported */
		$exported = eval('return ' . var_export($registry->toArray(), true) . ';');
		$restoredRegistry = Registry::fromArray($exported);

		$synchronizer = new SchemaSynchronizer();

		$dryRun = $synchronizer->push($restoredRegistry, $connection, dryRun: true);
		self::assertFalse($dryRun->applied);
		self::assertFalse($dryRun->isEmpty());
		self::assertNull($connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'users'"));

		$push = $synchronizer->push($restoredRegistry, $connection);
		self::assertTrue($push->applied);
		self::assertFalse($push->isEmpty());

		// Immediate second diff must produce zero operations (full round-trip parity).
		$secondDiff = $synchronizer->diff($restoredRegistry, $connection);
		self::assertTrue($secondDiff->isEmpty());

		// Unmanaged table still exists and is ignored unless dropUnmanagedTables=true.
		self::assertNotNull($connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'legacy_audit'"));
		$unmanagedDiff = $synchronizer->diff($restoredRegistry, $connection, dropUnmanagedTables: true);
		self::assertCount(1, $unmanagedDiff->operations);
		self::assertInstanceOf(DropTable::class, $unmanagedDiff->operations[0]);

		// Verify DataRuntime + FKs + defaults + decimals + auto-increment work together on live DB.
		$runtime = (new SqlRuntimeFactory())->create($connection);
		$connection->execute("INSERT INTO users (email, active, balance) VALUES ('ada@example.com', 1, '1250.7500')");
		$userId = (int) $connection->lastInsertId();
		$connection->execute('INSERT INTO posts (user_id, title) VALUES (?, ?)', [$userId, 'First post']);

		$row = $runtime->query($restoredRegistry->getCollection('user'))->fetchOne();
		self::assertNotNull($row);
		self::assertSame('ada@example.com', $row['email']);
		self::assertTrue($row['active']);
		self::assertSame('1250.75', $row['balance']);
		self::assertNotEmpty($row['created_at']);
	}

	public function testInPlaceAddColumnAndIndexDoesNotTriggerRebuild(): void
	{
		$connection = PdoConnection::connect(new ConnectionConfig('sqlite::memory:'));
		$definitions = $this->baseDefinitions();
		$registry = $definitions->build();
		$synchronizer = new SchemaSynchronizer();
		$synchronizer->push($registry, $connection);

		$definitions->getCollection('user')
			?->field('bio', 'string')->nullable(true)->default('')->end()
			->field('tier', 'int')->nullable(false)->default(1)->indexed(true)->end()
			->end();
		$registry = $definitions->build();

		$diff = $synchronizer->diff($registry, $connection);
		$plan = $synchronizer->compile($diff, $connection);

		self::assertFalse($plan->requiresForeignKeysDisabled);
		self::assertFalse($diff->hasDestructiveOperations());
		self::assertContainsOnlyInstancesOf(
			SchemaOperationInterface::class,
			$diff->operations,
		);
		self::assertInstanceOf(AddColumn::class, $diff->operations[0]);
		self::assertInstanceOf(AddColumn::class, $diff->operations[1]);
		self::assertInstanceOf(AddIndex::class, $diff->operations[2]);

		$result = $synchronizer->push($registry, $connection);
		self::assertTrue($result->applied);
		self::assertTrue($synchronizer->diff($registry, $connection)->isEmpty());
	}

	public function testTwelveStepRebuildPreservesDataGuardsDestructiveChangesAndGeneratesReverseDiff(): void
	{
		$connection = PdoConnection::connect(new ConnectionConfig('sqlite::memory:'));
		$connection->execute('PRAGMA foreign_keys = ON');

		$registry = $this->baseRegistry();
		$synchronizer = new SchemaSynchronizer();
		$synchronizer->push($registry, $connection);

		$connection->execute("INSERT INTO users (email, active, balance) VALUES ('ada@example.com', 1, '42.10')");
		$userId = (int) $connection->lastInsertId();
		$connection->execute('INSERT INTO posts (user_id, title) VALUES (?, ?)', [$userId, 'Hello SQLite']);

		// Modify users (alter default + add NOT NULL column with SqlDefault), and drop column via rebuilding registry.
		$definitions = new Definitions();
		$definitions->collection('user')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('email', 'string')->maxLength(255)->unique(true)->end()
			->field('active', 'bool')->default(false)->end()
			// balance removed -> destructive DropColumn
			->field('created_at', 'datetime')->default(SqlDefault::currentTimestamp())->end()
			->field('updated_at', 'datetime')->default(SqlDefault::currentTimestamp())->end()
			->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->onDelete(ForeignKeyAction::CASCADE)->end()
			->end();
		$definitions->collection('post')
			->table('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->nullable(false)->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->nullable(false)->end()
			->end();
		$definitions->collection('tag')
			->table('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('slug', 'string')->unique(true)->end()
			->end();
		$definitions->collection('post_tag')
			->table('post_tags')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$definitions->getCollection('post')
			?->relation('tags', MutableM2MRelation::class)
			->collection('tag')
			->innerKey('id')
			->outerKey('id')
			->through('post_tag')
				->innerKey('post_id')
				->outerKey('tag_id')
				->end()
			->end();
		$updated = $definitions->build();

		$diff = $synchronizer->diff($updated, $connection);
		self::assertTrue($diff->hasDestructiveOperations());
		$plan = $synchronizer->compile($diff, $connection);
		self::assertTrue($plan->requiresForeignKeysDisabled);

		// Verify guard blocks without acceptDataLoss.
		try {
			$synchronizer->push($updated, $connection);
			self::fail('Expected DestructiveSchemaChangeException.');
		} catch (DestructiveSchemaChangeException $exception) {
			self::assertNotEmpty($exception->diff->destructiveOperations());
		}

		// Verify reverse diff compiles cleanly for migration down() generation.
		$reversePlan = DdlCompilerFactory::forConnection($connection)->compile($diff->reverse());
		self::assertTrue($reversePlan->requiresForeignKeysDisabled);
		self::assertNotEmpty($reversePlan->sqlStatements());

		// Apply with acceptDataLoss=true and confirm surviving rows + FK re-enabled + zero subsequent drift.
		$applied = $synchronizer->push($updated, $connection, acceptDataLoss: true);
		self::assertTrue($applied->applied);
		self::assertTrue($synchronizer->diff($updated, $connection)->isEmpty());

		$fkRow = $connection->fetchOne('PRAGMA foreign_keys');
		self::assertSame(1, (int) ($fkRow['foreign_keys'] ?? 0));

		$userRow = $connection->fetchOne('SELECT id, email, active, updated_at FROM users WHERE id = ?', [$userId]);
		self::assertNotNull($userRow);
		self::assertSame('ada@example.com', $userRow['email']);
		self::assertNotEmpty($userRow['updated_at']);

		$postRow = $connection->fetchOne('SELECT id, user_id, title FROM posts WHERE user_id = ?', [$userId]);
		self::assertSame('Hello SQLite', $postRow['title'] ?? null);
	}

	public function testTableRebuildFailsAndRollsBackWhenForeignKeyCheckViolated(): void
	{
		$connection = PdoConnection::connect(new ConnectionConfig('sqlite::memory:'));

		// Orphaned post row referencing missing user_id 999 while FK was initially missing.
		$connection->execute('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL)');
		$connection->execute('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, user_id INTEGER NOT NULL)');
		$connection->execute('INSERT INTO posts (user_id) VALUES (999)');

		$definitions = new Definitions();
		$definitions->collection('user')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->end();
		$definitions->collection('post')
			->table('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->nullable(false)->end()
			->end();
		$registry = $definitions->build();

		$synchronizer = new SchemaSynchronizer();

		try {
			$synchronizer->push($registry, $connection);
			self::fail('Expected SchemaException from PRAGMA foreign_key_check.');
		} catch (SchemaException $exception) {
			self::assertStringContainsString('Foreign key integrity check failed', $exception->getMessage());
		}

		// Transaction rolled back cleanly (data intact) and foreign_keys restored to ON.
		self::assertSame(999, (int) ($connection->fetchOne('SELECT user_id FROM posts')['user_id'] ?? 0));
		self::assertSame(1, (int) ($connection->fetchOne('PRAGMA foreign_keys')['foreign_keys'] ?? 0));
	}

	public function testTablePrefixRoundTripsCleanly(): void
	{
		$connection = PdoConnection::connect(new ConnectionConfig('sqlite::memory:', tablePrefix: 'cms_'));
		$definitions = new Definitions();
		$definitions->collection('note')
			->table('notes')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('body', 'text')->end()
			->end();
		$registry = $definitions->build();

		$synchronizer = new SchemaSynchronizer();
		$synchronizer->push($registry, $connection);

		self::assertNotNull($connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'cms_notes'"));
		self::assertTrue($synchronizer->diff($registry, $connection)->isEmpty());
	}

	public function testReverseDiffUndoesInitialCreation(): void
	{
		$connection = PdoConnection::connect(new ConnectionConfig('sqlite::memory:'));
		$registry = $this->baseRegistry();
		$synchronizer = new SchemaSynchronizer();

		$diff = $synchronizer->diff($registry, $connection);
		$synchronizer->applyPlan($synchronizer->compile($diff, $connection), $connection);
		self::assertNotNull($connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'posts'"));

		$reversePlan = $synchronizer->compile($diff->reverse(), $connection);
		$synchronizer->applyPlan($reversePlan, $connection);

		self::assertNull($connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'posts'"));
		self::assertNull($connection->fetchOne("SELECT name FROM sqlite_master WHERE type = 'table' AND name = 'users'"));
	}

	public function testDetectsColumnRenameAsDropPlusAddWithWarning(): void
	{
		$connection = PdoConnection::connect(new ConnectionConfig('sqlite::memory:'));
		$definitions = new Definitions();
		$definitions->collection('item')
			->table('items')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->end();
		$initial = $definitions->build();

		$synchronizer = new SchemaSynchronizer();
		$synchronizer->push($initial, $connection);

		$definitions = new Definitions();
		$definitions->collection('item')
			->table('items')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('headline', 'string')->end()
			->end();
		$renamed = $definitions->build();

		$diff = $synchronizer->diff($renamed, $connection);
		self::assertNotEmpty($diff->warnings);
		self::assertStringContainsString('RENAME COLUMN', $diff->warnings[0]);
		self::assertCount(2, $diff->operations);
		self::assertInstanceOf(AddColumn::class, $diff->operations[0]);
		self::assertInstanceOf(DropColumn::class, $diff->operations[1]);
	}

	public function testDetectsNullableTighteningAsDestructiveAlter(): void
	{
		$connection = PdoConnection::connect(new ConnectionConfig('sqlite::memory:'));
		$definitions = new Definitions();
		$definitions->collection('item')
			->table('items')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('label', 'string')->nullable(true)->end()
			->end();
		$initial = $definitions->build();

		$synchronizer = new SchemaSynchronizer();
		$synchronizer->push($initial, $connection);

		$definitions = new Definitions();
		$definitions->collection('item')
			->table('items')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('label', 'string')->nullable(false)->end()
			->end();
		$tighter = $definitions->build();

		$diff = $synchronizer->diff($tighter, $connection);
		self::assertCount(1, $diff->operations);
		self::assertInstanceOf(AlterColumn::class, $diff->operations[0]);
		self::assertTrue($diff->operations[0]->isDestructive());
	}

	public function testDoesNotFalsePositiveAutoIncrementFromColumnNameOrDefaultLiteral(): void
	{
		$connection = PdoConnection::connect(new ConnectionConfig('sqlite::memory:'));
		$connection->execute(
			"CREATE TABLE notes (id INTEGER PRIMARY KEY NOT NULL, \"autoincrement\" TEXT NOT NULL DEFAULT 'autoincrement')",
		);

		$schema = SchemaIntrospectorFactory::forConnection($connection)
			->introspect($connection, ['notes']);
		$table = $schema->getTable('notes');

		self::assertNotNull($table);
		self::assertFalse($table->getColumn('id')?->autoIncrement);
	}

	private function baseRegistry(): Registry
	{
		return $this->baseDefinitions()->build();
	}

	private function baseDefinitions(): Definitions
	{
		$definitions = new Definitions();

		$definitions->collection('user')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('email', 'string')->maxLength(180)->unique(true)->end()
			->field('active', 'bool')->default(true)->end()
			->field('balance', 'decimal')->decimal(12, 4)->default('0.0000')->end()
			->field('created_at', 'datetime')->default(SqlDefault::currentTimestamp())->end()
			->hasMany('posts', 'post')->innerKey('id')->outerKey('user_id')->onDelete(ForeignKeyAction::CASCADE)->end()
			->end();

		$definitions->collection('post')
			->table('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->nullable(false)->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->nullable(false)->end()
			->end();

		$definitions->collection('tag')
			->table('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('slug', 'string')->unique(true)->end()
			->end();

		$definitions->collection('post_tag')
			->table('post_tags')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();

		$definitions->getCollection('post')
			?->relation('tags', MutableM2MRelation::class)
			->collection('tag')
			->innerKey('id')
			->outerKey('id')
			->onDelete(ForeignKeyAction::CASCADE)
			->through('post_tag')
				->innerKey('post_id')
				->outerKey('tag_id')
				->end()
			->end();

		return $definitions;
	}
}
