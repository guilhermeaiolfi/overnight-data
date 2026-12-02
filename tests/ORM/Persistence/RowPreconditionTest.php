<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use DateTimeImmutable;
use ON\Data\Database\Sql\Dialect\SqliteDialect;
use ON\Data\Database\Sql\SqlCommandCompiler;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Persistence\CommandBuffer;
use ON\Data\ORM\Persistence\CommandExecutor;
use ON\Data\ORM\Persistence\CommandExecutorInterface;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\FieldMatchPrecondition;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Persistence\RelatedRowPrecondition;
use ON\Data\ORM\Persistence\RowPreconditionInterface;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\SessionContext;
use PHPUnit\Framework\TestCase;

final class RowPreconditionTest extends TestCase
{
	public function testFieldMatchPreconditionRejectsEmptyFields(): void
	{
		$this->expectException(InvalidCommandException::class);

		new FieldMatchPrecondition([]);
	}

	public function testRelatedRowPreconditionRejectsEmptyIdentity(): void
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('author_code', 'string')->end();
		$users = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('code', 'string')->end();
		$relation = $users->hasMany('posts', 'posts')->innerKey('code')->outerKey('author_code');

		$this->expectException(InvalidCommandException::class);

		new RelatedRowPrecondition($users, [], $relation->getKeyPairing());
	}

	public function testSqlCommandCompilerCompilesFieldMatchPreconditionsOnUpdateAndDelete(): void
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag', 'string')->end();

		$compiler = new SqlCommandCompiler(new SqliteDialect(), '');

		$update = $compiler->update(new UpdateCommand(
			$posts,
			['id' => 5],
			['user_id' => null],
			preconditions: [new FieldMatchPrecondition(['user_id' => 10, 'tag' => null])],
		));
		self::assertSame(
			'UPDATE "posts" SET "user_id" = ? WHERE "id" = ? AND "user_id" = ? AND "tag" IS NULL',
			$update->sql(),
		);
		self::assertSame([null, 5, 10], $update->parameters());

		$delete = $compiler->delete(new DeleteCommand(
			$posts,
			['id' => 5],
			preconditions: [new FieldMatchPrecondition(['user_id' => 10])],
		));
		self::assertSame(
			'DELETE FROM "posts" WHERE "id" = ? AND "user_id" = ?',
			$delete->sql(),
		);
		self::assertSame([5, 10], $delete->parameters());
	}

	public function testSqlCommandCompilerCompilesRelatedRowPreconditionIncludingTableAliasCollisionFallback(): void
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_code', 'string')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$relation = $users->hasMany('posts', 'posts')->innerKey('code')->outerKey('author_code');

		$compiler = new SqlCommandCompiler(new SqliteDialect(), '');
		$fragment = $compiler->update(new UpdateCommand(
			$posts,
			['id' => 5],
			['author_code' => null],
			preconditions: [new RelatedRowPrecondition($users, ['id' => 10], $relation->getKeyPairing())],
		));

		self::assertSame(
			'UPDATE "posts" SET "author_code" = ? WHERE "id" = ? AND EXISTS (SELECT 1 FROM (SELECT "code" FROM "users" WHERE "id" = ? LIMIT ?) AS "precondition_row" WHERE "posts"."author_code" = "precondition_row"."code")',
			$fragment->sql(),
		);
		self::assertSame([null, 5, 10, 1], $fragment->parameters());

		// Table name colliding with "precondition_row" falls back to "matched_precondition_row".
		$collidingRegistry = new Registry();
		$colliding = $collidingRegistry->collection('precondition_row')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_code', 'string')->end();
		$refUsers = $collidingRegistry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$collidingRelation = $refUsers->hasMany('items', 'precondition_row')->innerKey('code')->outerKey('author_code');

		$collidingFragment = $compiler->delete(new DeleteCommand(
			$colliding,
			['id' => 5],
			preconditions: [new RelatedRowPrecondition($refUsers, ['id' => 10], $collidingRelation->getKeyPairing())],
		));
		self::assertStringContainsString('AS "matched_precondition_row"', $collidingFragment->sql());
	}

	public function testSqlCommandCompilerRejectsUnsupportedPrecondition(): void
	{
		$posts = (new Registry())->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end();

		$compiler = new SqlCommandCompiler(new SqliteDialect(), '');
		$custom = new class () implements RowPreconditionInterface {};

		$this->expectException(InvalidCommandException::class);
		$this->expectExceptionMessage('Unsupported SQL row precondition');

		$compiler->update(new UpdateCommand($posts, ['id' => 1], ['title' => 'x'], preconditions: [$custom]));
	}

	public function testCommandExecutorConvertsFieldMatchAndRelatedRowPreconditionValues(): void
	{
		$registry = new Registry();
		$users = $registry->collection('users')
			->primaryKey('createdAt')
			->field('createdAt', 'datetime')->end()
			->field('code', 'string')->end();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('parentCreatedAt', 'datetime')->end()
			->field('author_code', 'string')->end();
		$relation = $users->hasMany('posts', 'posts')->innerKey('code')->outerKey('author_code');

		$inner = new class () implements CommandExecutorInterface {
			public ?CommandInterface $last = null;

			public function execute(CommandInterface $command): CommandResult
			{
				$this->last = $command;

				return new CommandResult(1);
			}
		};

		$executor = new CommandExecutor($inner);
		$ts1 = new DateTimeImmutable('2026-01-02 03:04:05');
		$ts2 = new DateTimeImmutable('2026-02-03 04:05:06');
		$command = new UpdateCommand(
			$posts,
			['id' => 1],
			['author_code' => null],
			preconditions: [
				new FieldMatchPrecondition(['parentCreatedAt' => $ts1]),
				new RelatedRowPrecondition($users, ['createdAt' => $ts2], $relation->getKeyPairing()),
			],
		);

		$executor->execute($command);

		self::assertInstanceOf(UpdateCommand::class, $inner->last);
		$converted = $inner->last->getPreconditions();
		self::assertCount(2, $converted);
		self::assertInstanceOf(FieldMatchPrecondition::class, $converted[0]);
		self::assertSame(['parentCreatedAt' => '2026-01-02 03:04:05'], $converted[0]->fields);
		self::assertInstanceOf(RelatedRowPrecondition::class, $converted[1]);
		self::assertSame(['createdAt' => '2026-02-03 04:05:06'], $converted[1]->identity);
	}

	public function testPersistenceContextAutoOrdersRelatedRowPreconditionsOnDirtyJoinOrRemovedOwner(): void
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_code', 'string')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$relation = $users->hasMany('posts', 'posts')->innerKey('code')->outerKey('author_code');

		$ownerDirty = RecordState::clean($users->getKey(1), ['id' => 1, 'code' => 'old']);
		$ownerDirty->setValue('code', 'new');
		$child1 = RecordState::clean($posts->getKey(10), ['id' => 10, 'author_code' => 'old']);

		$ctx1 = new PersistenceContext(new SessionContext(), new CommandBuffer());
		$ctx1->requirePrecondition($child1, new RelatedRowPrecondition($users, ['id' => 1], $relation->getKeyPairing()), $ownerDirty);
		self::assertSame(
			[$ownerDirty->getStateHash() => [$child1->getStateHash() => true]],
			$ctx1->getRecordDependencies(),
		);

		$ownerRemoved = RecordState::clean($users->getKey(2), ['id' => 2, 'code' => 'c2']);
		$ownerRemoved->markRemoved();
		$child2 = RecordState::clean($posts->getKey(20), ['id' => 20, 'author_code' => 'c2']);

		$ctx2 = new PersistenceContext(new SessionContext(), new CommandBuffer());
		$ctx2->requirePrecondition($child2, new RelatedRowPrecondition($users, ['id' => 2], $relation->getKeyPairing()), $ownerRemoved);
		self::assertSame(
			[$ownerRemoved->getStateHash() => [$child2->getStateHash() => true]],
			$ctx2->getRecordDependencies(),
		);
	}
}
