<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Query;

use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Database\Sql\SqlCommandExecutor;
use ON\Data\Database\Sql\SqlQueryExecutor;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\CommandExecutor;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Session;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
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
		$postQuery = new SelectQuery($posts);
		$session->create($newPost, $postQuery->select($postQuery->title)->projection());
		$session->relation($user, 'posts')->attach($newPost);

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

	public function testWritableFullRelationLoadMarksCollectionFullyLoadedAndTracksExplicitReplace(): void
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
		$relation = $session->getRelations()->get($owner, 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $relation);
		self::assertTrue($relation->isFullyLoaded());
		self::assertFalse($relation->hasChanges());

		$kept = $user->posts[0];
		$user->posts = [];
		$session->sync($user);
		self::assertSame([], $relation->getRemoved());

		$session->relation($user, 'posts')->replace([$kept]);

		self::assertCount(1, $relation->getRemoved());
	}

	public function testWritablePartialRelationLoadRejectsReplaceAndSyncIgnoresDtoListEdits(): void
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

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('not fully loaded');
		$session->relation($user, 'posts')->replace([$kept]);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testRefetchUpgradesRelationBaselinesWithoutClobberingPendingEdits(): void
	{
		[$session, $users, $queryExecutor] = $this->sqliteSessionWithPostsAndProfile();
		$posts = $users->getRelation('posts')->getCollection();
		$profiles = $users->getRelation('profile')->getCollection();
		$session->identify($users, ['id' => 1]);
		$owner = $session->getRecords()->getByKey($users->getKey(['id' => 1]));
		self::assertNotNull($owner);

		$partialQuery = new SelectQuery($users, $queryExecutor);
		$partialQuery->select($partialQuery->id, $partialQuery->name);
		$partialQuery->posts->select('id', 'title', 'user_id')->where(x()->eq($partialQuery->posts->title, 'First'));
		$partialQuery->profile->separate()->select('id', 'label', 'user_id')->where(x()->eq($partialQuery->profile->label, 'None'));

		$partialUser = $partialQuery->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $partialUser);

		$many = $session->getRelations()->get($owner, 'posts');
		$one = $session->getRelations()->get($owner, 'profile');
		self::assertInstanceOf(ToManyRelationState::class, $many);
		self::assertInstanceOf(ToOneRelationState::class, $one);
		self::assertTrue($many->isPartiallyLoaded());
		self::assertTrue($one->isUnloaded());

		$addedPost = RecordState::new($posts, ['title' => 'Pending']);
		$pendingProfile = RecordState::clean($profiles->getKey(['id' => 99]), ['id' => 99, 'label' => 'New']);
		$many->add($addedPost);
		$one->set($pendingProfile);

		$fullQuery = new SelectQuery($users, $queryExecutor);
		$fullQuery->select($fullQuery->id, $fullQuery->name);
		$fullQuery->posts->select('id', 'title', 'user_id');
		$fullQuery->profile->select('id', 'label', 'user_id');

		$fullQuery->to(stdClass::class)->writable($session)->fetchOne();

		self::assertTrue($many->isFullyLoaded());
		self::assertCount(2, $many->getBaselineItems());
		self::assertSame([$addedPost], $many->getAdded());

		self::assertTrue($one->isBaselineKnown());
		self::assertNotNull($one->getBaselineTarget());
		self::assertSame($pendingProfile, $one->getTarget());
		self::assertTrue($one->hasChanges());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testFilteredHasOneReturningNullLeavesBaselineUnknown(): void
	{
		[$session, $users, $queryExecutor] = $this->sqliteSessionWithPostsAndProfile();

		$query = new SelectQuery($users, $queryExecutor);
		$query->select($query->id, $query->name);
		$query->profile->separate()->select('id', 'label', 'user_id')->where(x()->eq($query->profile->label, 'Missing'));

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);
		self::assertNull($user->profile);

		$owner = $session->getRepresentations()->get($user)?->requireRootRecord();
		self::assertNotNull($owner);
		$one = $session->getRelations()->get($owner, 'profile');
		self::assertInstanceOf(ToOneRelationState::class, $one);
		self::assertTrue($one->isUnloaded());
		self::assertFalse($one->isBaselineKnown());
	}

	/**
	 * @return array{0: Session, 1: CollectionInterface, 2: SqlQueryExecutor}
	 */
	private function sqliteSessionWithPostsAndProfile(): array
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER)');
		$pdo->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, label TEXT, user_id INTEGER UNIQUE)');
		$pdo->exec("INSERT INTO users VALUES (1, 'Ada')");
		$pdo->exec("INSERT INTO posts VALUES (10, 'First', 1)");
		$pdo->exec("INSERT INTO posts VALUES (11, 'Second', 1)");
		$pdo->exec("INSERT INTO profiles VALUES (5, 'Private', 1)");

		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();
		$definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$connection = new PdoConnection($pdo);
		$session = new Session(new CommandExecutor(new SqlCommandExecutor($connection)));
		$queryExecutor = new SqlQueryExecutor($connection, ConversionGateway::createDefault());

		return [$session, $users, $queryExecutor];
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();

		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();

		$definitions->getCollection('users')
			->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('user_id')
			->nullable(true);
		$registry = $definitions->build();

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
