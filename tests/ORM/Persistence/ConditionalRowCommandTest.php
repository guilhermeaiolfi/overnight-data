<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use DateTimeImmutable;
use InvalidArgumentException;
use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Sql\Dialect\SqliteDialect;
use ON\Data\Database\Sql\SqlCommandCompiler;
use ON\Data\Database\Sql\SqlCommandExecutor;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\Persistence\CommandExecutor;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Query\Exception\UnknownQueryFieldException;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\CustomFieldType;

#[RequiresPhpExtension('pdo_sqlite')]
final class ConditionalRowCommandTest extends TestCase
{
	public function testUpdateAndDeleteCompileAndExecuteComplexBooleanWhereConditions(): void
	{
		[$pdo, $posts] = $this->sqlitePostsHarness();
		$pdo->exec("INSERT INTO app_posts (id, user_id, title, tag, published_at, author_code) VALUES (1, 10, 'Initial', NULL, '2026-01-01 00:00:00', 'A')");
		$pdo->exec("INSERT INTO app_posts (id, user_id, title, tag, published_at, author_code) VALUES (2, 20, 'Locked', 'keep', '2026-01-01 00:00:00', 'B')");

		$update = new UpdateCommand($posts, ['id' => 1], ['title' => 'Updated']);
		$update->where(
			x()->or(
				$update->user_id->eq(10),
				x()->and(
					x()->not(x()->isNull($update->field('tag'))),
					x()->in($update->field('id'), [2, 3]),
				),
			),
			x()->isNull($update->field('tag')),
		);

		$compiler = new SqlCommandCompiler(new SqliteDialect(), '');
		$fragment = $compiler->update($update);

		self::assertSame(
			'UPDATE "app_posts" SET "title" = ? WHERE "id" = ? AND ("app_posts"."user_id" = ? OR (NOT ("app_posts"."tag" IS NULL) AND "app_posts"."id" IN (?, ?))) AND "app_posts"."tag" IS NULL',
			$fragment->sql(),
		);
		self::assertSame(['Updated', 1, 10, 2, 3], $fragment->parameters());

		$executor = new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo)));
		$result = $executor->execute($update);
		self::assertSame(1, $result->getAffectedRows());
		self::assertSame('Updated', $pdo->query('SELECT title FROM app_posts WHERE id = 1')->fetchColumn());

		$delete = new DeleteCommand($posts, ['id' => 2]);
		$delete->where($delete->user_id->eq(20), x()->in($delete->tag, ['keep', 'archive']));
		$deleteResult = $executor->execute($delete);
		self::assertSame(1, $deleteResult->getAffectedRows());
		self::assertFalse($pdo->query('SELECT id FROM app_posts WHERE id = 2')->fetchColumn());
	}

	public function testConvertsTypedLiteralsViaDefaultAndCustomConversionGateway(): void
	{
		[$pdo, $posts] = $this->sqlitePostsHarness();
		$pdo->exec("INSERT INTO app_posts (id, user_id, title, tag, published_at, author_code) VALUES (1, 10, 'Draft', NULL, '2026-06-18 13:45:12', 'A')");

		$defaultExecutor = new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo)));
		$cutoff = new DateTimeImmutable('2026-06-18 13:45:12');
		$update = new UpdateCommand($posts, ['id' => 1], ['title' => 'Published']);
		$update->where($update->field('published_at')->lte($cutoff));

		$result = $defaultExecutor->execute($update);
		self::assertSame(1, $result->getAffectedRows());
		self::assertSame('Published', $pdo->query('SELECT title FROM app_posts WHERE id = 1')->fetchColumn());

		$customPdo = new PDO('sqlite::memory:');
		$customPdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, status TEXT NOT NULL)');
		$customPdo->exec("INSERT INTO items VALUES (1, 'draft')");
		$items = (new Definitions())->collection('items')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('status', 'custom')->end()
			->end()->build()->getCollection('items');

		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(CustomFieldType::class);
		$runtime = (new SqlRuntimeFactory())->create($customPdo, $gateway);

		$customDelete = new DeleteCommand($items, ['id' => 1]);
		$customDelete->where($customDelete->field('status')->eq('DRAFT'));
		$deleteResult = $runtime->getCommandExecutor()->execute($customDelete);

		self::assertSame(1, $deleteResult->getAffectedRows());
		self::assertFalse($customPdo->query('SELECT id FROM items WHERE id = 1')->fetchColumn());
	}

	public function testCompilesAndExecutesCorrelatedExistsWithDerivedSelfSubquery(): void
	{
		[$pdo, $posts, $users] = $this->sqlitePostsHarness();
		$pdo->exec("INSERT INTO users (id, code) VALUES (10, 'alice')");
		$pdo->exec("INSERT INTO users (id, code) VALUES (20, 'bob')");
		$pdo->exec("INSERT INTO app_posts (id, user_id, title, tag, published_at, author_code) VALUES (1, 10, 'Mine', NULL, NULL, 'alice')");

		$ownerRow = new SelectQuery($users);
		$ownerRow->select($ownerRow->field('code'))
			->where($ownerRow->field('id')->eq(10))
			->limit(1);

		$exists = new SelectQuery($ownerRow->as('matched_owner'));
		$update = new UpdateCommand($posts, ['id' => 1], ['author_code' => null]);
		$exists->select(x()->literal(1))
			->where($update->field('author_code')->eq($exists->field('code')));
		$update->where(x()->exists($exists));

		$executor = new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo)));
		$result = $executor->execute($update);

		self::assertSame(1, $result->getAffectedRows());
		self::assertNull($pdo->query('SELECT author_code FROM app_posts WHERE id = 1')->fetchColumn());

		// Also verify self-table correlated EXISTS (updating same table via derived subquery).
		$pdo->exec("INSERT INTO app_posts (id, user_id, title, tag, published_at, author_code) VALUES (2, 10, 'Parent', NULL, NULL, 'root')");
		$pdo->exec("INSERT INTO app_posts (id, user_id, title, tag, published_at, author_code) VALUES (3, 10, 'Child', NULL, NULL, 'root')");

		$parentRow = new SelectQuery($posts);
		$parentRow->select($parentRow->field('author_code'))
			->where($parentRow->field('id')->eq(2))
			->limit(1);

		$selfExists = new SelectQuery($parentRow->as('matched_parent'));
		$childDelete = new DeleteCommand($posts, ['id' => 3]);
		$selfExists->select(x()->literal(1))
			->where($childDelete->field('author_code')->eq($selfExists->field('author_code')));
		$childDelete->where(x()->exists($selfExists));

		self::assertSame(1, $executor->execute($childDelete)->getAffectedRows());
		self::assertFalse($pdo->query('SELECT id FROM app_posts WHERE id = 3')->fetchColumn());
	}

	public function testRejectsForeignFieldSourceAndOutOfScopeSelectQuery(): void
	{
		[$pdo, $posts, $users] = $this->sqlitePostsHarness();
		$compiler = new SqlCommandCompiler(new SqliteDialect(), '');

		$first = new UpdateCommand($posts, ['id' => 1], ['title' => 'New']);
		$secondSource = new CollectionFieldSource($posts);
		$first->where($first->field('user_id')->eq(10), $secondSource->field('tag')->eq('keep'));
		$fragment = $compiler->update($first);
		self::assertStringContainsString('"app_posts"."user_id" = ? AND "app_posts"."tag" = ?', $fragment->sql());

		$foreignCollection = new UpdateCommand($users, ['id' => 2], ['code' => 'Other']);
		$badForeign = new UpdateCommand($posts, ['id' => 1], ['title' => 'New']);
		$badForeign->where($foreignCollection->field('code')->eq('Other'));

		try {
			$compiler->update($badForeign);
			self::fail('Expected cross-collection command field ref to fail compilation.');
		} catch (InvalidCommandException $exception) {
			self::assertStringContainsString('outside the active query scope', $exception->getMessage());
		}

		$unrelatedSelect = new SelectQuery($posts);
		$delete = new DeleteCommand($posts, ['id' => 1]);
		$delete->where($unrelatedSelect->field('id')->eq(10));

		try {
			$compiler->delete($delete);
			self::fail('Expected unrelated SelectQuery field ref to fail compilation.');
		} catch (InvalidCommandException $exception) {
			self::assertStringContainsString('outside the active query scope', $exception->getMessage());
		}

		$this->expectException(InvalidCommandException::class);
		new UpdateCommand($posts, ['id' => 1], ['title' => 'X'], fieldSource: new CollectionFieldSource($users));
	}

	public function testThrowsUnexpectedAffectedRowsWhenWhereConditionDoesNotMatch(): void
	{
		[$pdo, $posts] = $this->sqlitePostsHarness();
		$pdo->exec("INSERT INTO app_posts (id, user_id, title, tag, published_at, author_code) VALUES (1, 10, 'Initial', NULL, NULL, 'alice')");

		$executor = new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo)));

		$update = new UpdateCommand($posts, ['id' => 1], ['title' => 'Hijacked'], ExpectedAffectedRows::exactly(1));
		$update->where($update->field('user_id')->eq(999));

		$result = $executor->execute($update);
		self::assertSame(0, $result->getAffectedRows());
		self::assertSame('Initial', $pdo->query('SELECT title FROM app_posts WHERE id = 1')->fetchColumn());

		$this->expectException(UnexpectedAffectedRowsException::class);
		$update->assertAffectedRows($result);
	}

	public function testRowCommandAssertAffectedRowsValidatesInsertUpdateDeleteAndCustomPolicies(): void
	{
		[, $posts, $users] = $this->sqlitePostsHarness();

		$insert = new InsertCommand($users, ['code' => 'Ada']);
		$insert->assertAffectedRows(new CommandResult(1));

		$update = new UpdateCommand($users, ['id' => 1], ['code' => 'Ada']);
		$update->assertAffectedRows(new CommandResult(1));

		$delete = new DeleteCommand($users, ['id' => 1]);
		$delete->assertAffectedRows(new CommandResult(1));

		$zeroOrOneDelete = new DeleteCommand($posts, ['user_id' => 1, 'tag' => 'x'], ExpectedAffectedRows::zeroOrOne());
		$zeroOrOneDelete->assertAffectedRows(new CommandResult(0));

		try {
			$insert->assertAffectedRows(new CommandResult(0));
			self::fail('Expected UnexpectedAffectedRowsException for insert.');
		} catch (UnexpectedAffectedRowsException $exception) {
			self::assertSame("Insert command for collection 'users' expected to affect 1 row, affected 0.", $exception->getMessage());
		}

		try {
			(new UpdateCommand($users, ['tenant_id' => 5, 'id' => 10], ['code' => 'Ada']))->assertAffectedRows(new CommandResult(0));
			self::fail('Expected UnexpectedAffectedRowsException for update.');
		} catch (UnexpectedAffectedRowsException $exception) {
			self::assertSame("Update command for collection 'users' with identity {\"tenant_id\":5,\"id\":10} expected to affect 1 row, affected 0.", $exception->getMessage());
		}

		try {
			$delete->assertAffectedRows(new CommandResult(0));
			self::fail('Expected UnexpectedAffectedRowsException for delete.');
		} catch (UnexpectedAffectedRowsException $exception) {
			self::assertSame("Delete command for collection 'users' with identity {\"id\":1} expected to affect 1 row, affected 0.", $exception->getMessage());
		}

		$this->expectException(UnexpectedAffectedRowsException::class);
		$this->expectExceptionMessage("Delete command for collection 'posts' with identity {\"user_id\":1,\"tag\":\"x\"} expected to affect 0 or 1 rows, affected 2.");
		$zeroOrOneDelete->assertAffectedRows(new CommandResult(2));
	}

	public function testValidatesWhereAndCollectionFieldSourceErrors(): void
	{
		[, $posts] = $this->sqlitePostsHarness();
		$source = new CollectionFieldSource($posts);

		try {
			$source->field('');
			self::fail('Expected InvalidArgumentException for empty field name.');
		} catch (InvalidArgumentException) {
		}

		try {
			$source->field('missing_col');
			self::fail('Expected UnknownQueryFieldException for unknown field.');
		} catch (UnknownQueryFieldException) {
		}

		$update = new UpdateCommand($posts, ['id' => 1], ['title' => 'X']);
		$this->expectException(InvalidArgumentException::class);
		$update->where();
	}

	/**
	 * @return array{0: PDO, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function sqlitePostsHarness(): array
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, code TEXT NOT NULL)');
		$pdo->exec('CREATE TABLE app_posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, tag TEXT, published_at TEXT, author_code TEXT)');

		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$posts = $definitions->collection('posts')
			->table('app_posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->end()
			->field('tag', 'string')->end()
			->field('published_at', 'datetime')->end()
			->field('author_code', 'string')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');

		return [$pdo, $posts, $users];
	}
}
