<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Query;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Session;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Support\RecordingCommandExecutor;
use Tests\ON\Data\Support\StubQueryRowProjector;

final class WritableQueryExportPersistenceTest extends TestCase
{
	public function testWritableScalarEditFlushesUpdate(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$query = new SelectQuery($users, new ScalarUserQueryExecutor());

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);

		$user->name = 'Ada Lovelace';
		$session->sync($user);
		$session->flush();

		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame($users, $command->getCollection());
		self::assertSame(['id' => 1], $command->getIdentity());
		self::assertSame(['name' => 'Ada Lovelace'], $command->getChanges());
	}

	public function testSyncingUntouchedWritableRefetchPreservesPendingEdit(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$query = (new SelectQuery($users, new ScalarUserQueryExecutor()))->to(stdClass::class)->writable($session);

		$first = $query->fetchOne();
		self::assertInstanceOf(stdClass::class, $first);
		$first->name = 'Ada Lovelace';
		$session->sync($first);

		$second = $query->fetchOne();
		self::assertInstanceOf(stdClass::class, $second);
		self::assertSame('Ada', $second->name);
		$session->sync($second);
		$session->flush();

		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		self::assertInstanceOf(UpdateCommand::class, $command);
		self::assertSame(['name' => 'Ada Lovelace'], $command->getChanges());
	}

	public function testWritableRelatedObjectScalarEditFlushesUpdate(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$query = new SelectQuery($users, new UserWithPostsQueryExecutor());
		$query->posts->select('id', 'title');

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);
		self::assertIsArray($user->posts);
		self::assertCount(1, $user->posts);

		$user->posts[0]->title = 'Updated';
		$session->sync();
		$session->flush();

		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame($posts, $command->getCollection());
		self::assertSame(['id' => 10], $command->getIdentity());
		self::assertSame('Updated', $command->getChanges()['title']);
	}

	public function testWritableRelationAddFlushesInsertWithForeignKeyPropagation(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$executor = new RecordingCommandExecutor(new CommandResult(1, ['id' => 20]));
		$session = new Session($executor);
		$query = new SelectQuery($users, new UserWithEmptyPostsQueryExecutor());
		$query->posts->select('title');

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);
		self::assertSame([], $user->posts);

		$owner = $session->getRepresentations()->get($user)?->requireRootRecord();
		$relation = $session->getRelations()->get($owner, 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $relation);
		self::assertTrue($relation->isFullyLoaded());
		self::assertFalse($relation->hasChanges());

		$newPost = new stdClass();
		$newPost->id = null;
		$newPost->title = 'New post';
		$user->posts[] = $newPost;

		$session->sync($user);
		$session->flush();

		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof InsertCommand) {
			self::fail('Expected an insert command.');
		}

		self::assertSame($posts, $command->getCollection());
		self::assertSame('New post', $command->getValues()['title']);
		self::assertSame(1, $command->getValues()['user_id']);
	}

	public function testWritableFullRelationLoadRejectsImplicitRemovalButSupportsExplicitReplace(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$query = new SelectQuery($users, new UserWithTwoPostsQueryExecutor());
		$query->posts->select('id', 'title');

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);
		self::assertCount(2, $user->posts);

		$owner = $session->getRepresentations()->get($user)?->requireRootRecord();
		self::assertNotNull($owner);
		$relation = $session->getRelations()->get($owner, 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $relation);
		self::assertTrue($relation->isFullyLoaded());
		self::assertFalse($relation->hasChanges());

		$kept = $user->posts[0];
		$user->posts = [$kept];
		$session->sync($user);

		self::assertSame([], $relation->getRemoved());

		$session->relation($user, 'posts')->replace([$kept]);
		self::assertCount(1, $relation->getRemoved());
	}

	public function testWritablePartialRelationLoadDoesNotRemoveAbsentMembersAndBlocksReplace(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$query = new SelectQuery($users, new UserWithTwoPostsQueryExecutor());
		$query->posts
			->select('id', 'title')
			->where(x()->eq($query->posts->title, 'Hello'));

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);
		self::assertNotEmpty($user->posts);

		$owner = $session->getRepresentations()->get($user)?->requireRootRecord();
		self::assertNotNull($owner);
		$relation = $session->getRelations()->get($owner, 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $relation);
		self::assertTrue($relation->isPartiallyLoaded());
		self::assertFalse($relation->hasChanges());

		$before = $relation->countKnown();
		$kept = $user->posts[0];
		$user->posts = [$kept];
		$session->sync($user);

		self::assertSame([], $relation->getRemoved());
		self::assertSame($before, $relation->countKnown());
	}

	private function makeRegistry(): Registry
	{
		$registry = new Registry();

		$registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();

		$registry->getCollection('users')
			->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('user_id');

		return $registry;
	}
}

final class ScalarUserQueryExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return [['id' => 1, 'name' => 'Ada']];
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return ['id' => 1, 'name' => 'Ada'];
	}

	public function iterate(SelectQuery $query): iterable
	{
		yield from $this->fetchAll($query);
	}
}

final class UserWithPostsQueryExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, ['id' => 1, 'name' => 'Ada'])],
			'posts' => [StubQueryRowProjector::project($query, ['id' => 10, 'title' => 'Hello', 'user_id' => 1])],
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		if ($query->getCollection()->getName() !== 'users') {
			return null;
		}

		return StubQueryRowProjector::project($query, ['id' => 1, 'name' => 'Ada']);
	}

	public function iterate(SelectQuery $query): iterable
	{
		yield from $this->fetchAll($query);
	}
}

final class UserWithTwoPostsQueryExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, ['id' => 1, 'name' => 'Ada'])],
			'posts' => StubQueryRowProjector::projectAll($query, [
				['id' => 10, 'title' => 'Hello', 'user_id' => 1],
				['id' => 11, 'title' => 'World', 'user_id' => 1],
			]),
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		if ($query->getCollection()->getName() !== 'users') {
			return null;
		}

		return StubQueryRowProjector::project($query, ['id' => 1, 'name' => 'Ada']);
	}

	public function iterate(SelectQuery $query): iterable
	{
		yield from $this->fetchAll($query);
	}
}

final class UserWithEmptyPostsQueryExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return match ($query->getCollection()->getName()) {
			'users' => [StubQueryRowProjector::project($query, ['id' => 1, 'name' => 'Ada'])],
			'posts' => [],
			default => [],
		};
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		if ($query->getCollection()->getName() !== 'users') {
			return null;
		}

		return StubQueryRowProjector::project($query, ['id' => 1, 'name' => 'Ada']);
	}

	public function iterate(SelectQuery $query): iterable
	{
		yield from $this->fetchAll($query);
	}
}
