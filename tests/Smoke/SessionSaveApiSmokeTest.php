<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Persistence\CommandExecutorInterface;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\TransactionalCommandExecutorInterface;
use ON\Data\ORM\Session;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class SessionSaveApiSmokeTest extends TestCase
{
	public function testCreateFlatRecordViaProjectionSyncFlush(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		[$users] = $this->flatRegistry();
		$session = new Session($harness->commandExecutor);
		$row = new stdClass();
		$row->name = 'Guilherme';

		$q = new SelectQuery($users);
		$map = $q->select($q->name)->projection();
		$session->create($row, $map);
		$session->sync($row);
		$session->flush();

		self::assertSame(['name' => 'Guilherme'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testUpdateFlatRecordViaProjectionSyncFlush(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Old')");
		[$users] = $this->flatRegistry();
		$session = new Session($harness->commandExecutor);
		$row = new stdClass();
		$row->id = 1;
		$row->name = 'Updated name';

		$q = new SelectQuery($users);
		$map = $q->select($q->id, $q->name)->projection();
		$session->update($row, $map);
		$session->sync($row);
		$session->flush();

		self::assertSame(['name' => 'Updated name'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testIdentifyThenUpdateProjectionSyncFlush(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Old')");
		[$users] = $this->flatRegistry();
		$session = new Session($harness->commandExecutor);

		$row = $session->identify($users, ['id' => 1]);
		$row->name = 'Updated after identify';

		$q = new SelectQuery($users);
		$map = $q->select($q->id, $q->name)->projection();
		$session->update($row, $map);
		$session->sync($row);
		$session->flush();

		self::assertSame(['name' => 'Updated after identify'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testUpdateFlatRecordWithExplicitIdentityWhenPkNotOnDto(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Old')");
		[$users] = $this->flatRegistry();
		$session = new Session($harness->commandExecutor);
		$row = new stdClass();
		$row->name = 'Patched by identity';

		$q = new SelectQuery($users);
		$map = $q->select($q->name)->projection();
		$session->update($row, $map)->identity(['id' => 1]);
		$session->sync($row);
		$session->flush();

		self::assertSame(['name' => 'Patched by identity'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testCreateWithAppAssignedPrimaryKeyInsertsThatKey(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		[$users] = $this->flatRegistry(autoIncrement: false);
		$session = new Session($harness->commandExecutor);
		$row = new stdClass();
		$row->id = 10;
		$row->name = 'Assigned';

		$q = new SelectQuery($users);
		$map = $q->select($q->id, $q->name)->projection();
		$session->create($row, $map);
		$session->sync($row);
		$session->flush();

		self::assertSame(['id' => 10, 'name' => 'Assigned'], $harness->fetchRow('SELECT id, name FROM users WHERE id = 10'));
	}

	public function testUpdateSkipsMissingSelectedPropertyAndWritesExplicitNull(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT)');
		$harness->exec("INSERT INTO users (id, name, email) VALUES (1, 'Old', 'old@example.test')");
		[$users] = $this->flatRegistry();
		$session = new Session($harness->commandExecutor);
		$row = new stdClass();
		$row->id = 1;
		$row->email = null;

		$q = new SelectQuery($users);
		$map = $q->select($q->id, $q->name, $q->email)->projection();
		$session->update($row, $map);
		$session->sync($row);
		$session->flush();

		self::assertSame(['name' => 'Old', 'email' => null], $harness->fetchRow('SELECT name, email FROM users WHERE id = 1'));
	}

	public function testAliasWritesFromAliasPath(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT)');
		[$users] = $this->flatRegistry();
		$session = new Session($harness->commandExecutor);
		$row = new stdClass();
		$row->displayName = 'Alias';

		$q = new SelectQuery($users);
		$map = $q->select($q->name->as('displayName'))->projection();
		$session->create($row, $map);
		$session->sync($row);
		$session->flush();

		self::assertSame(['name' => 'Alias'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testFlatCreateToOneTarget(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, profile_id INTEGER, name TEXT)');
		$harness->exec("INSERT INTO users (id, profile_id, name) VALUES (1, NULL, 'Ada')");
		[$users] = $this->profileRegistry();
		$session = new Session($harness->commandExecutor);
		$user = new stdClass();
		$user->id = 1;
		$user->profileName = 'Public profile';

		$q = new SelectQuery($users);
		$map = $q->select($q->id, $q->profile->name->as('profileName'))->projection();
		$session->update($user, $map)->create('profile');
		$session->sync($user);
		$session->flush();

		self::assertSame(['name' => 'Public profile'], $harness->fetchRow('SELECT name FROM profiles WHERE id = 1'));
		self::assertSame(['profile_id' => 1], $harness->fetchRow('SELECT profile_id FROM users WHERE id = 1'));
	}

	public function testFlatCreateM2MTarget(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)');
		$harness->exec('CREATE TABLE user_post (user_id INTEGER, post_id INTEGER)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		[$users] = $this->m2mRegistry();
		$session = new Session($harness->commandExecutor);
		$user = new stdClass();
		$user->id = 1;
		$user->newPostTitle = 'New M2M post';

		$q = new SelectQuery($users);
		$map = $q->select($q->id, $q->posts->title->as('newPostTitle'))->projection();
		$session->update($user, $map)->create('posts');
		$session->sync($user);
		$session->flush();

		self::assertSame(['title' => 'New M2M post'], $harness->fetchRow('SELECT title FROM posts WHERE id = 1'));
		self::assertSame(['user_id' => 1, 'post_id' => 1], $harness->fetchRow('SELECT user_id, post_id FROM user_post'));
	}

	public function testFlushAppliesOverlayToQueryCreatedWritableObjectWithoutExplicitSync(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)');
		$harness->exec('CREATE TABLE user_post (user_id INTEGER, post_id INTEGER)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		[$users] = $this->m2mRegistry();
		$session = new Session($harness->commandExecutor);
		$query = $harness->database->query($users);
		$query->select($query->id, $query->name);

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);
		$user->newPostTitle = 'New post';

		$u = $harness->database->query($users);
		$extra = $u->select($u->posts->title->as('newPostTitle'))->projection();
		$session->update($user, $extra)->create('posts');
		$session->flush();

		self::assertSame(['name' => 'Ada'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
		self::assertSame(['title' => 'New post'], $harness->fetchRow('SELECT title FROM posts WHERE id = 1'));
		self::assertSame(['user_id' => 1, 'post_id' => 1], $harness->fetchRow('SELECT user_id, post_id FROM user_post'));
	}

	public function testFlushAppliesPendingUpdateIntentWithoutSync(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Old')");
		[$users] = $this->flatRegistry();
		$session = new Session($harness->commandExecutor);
		$row = new stdClass();
		$row->id = 1;
		$row->name = 'Updated without sync';

		$q = new SelectQuery($users);
		$map = $q->select($q->id, $q->name)->projection();
		$session->update($row, $map);
		$session->flush();

		self::assertSame(['name' => 'Updated without sync'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
		self::assertFalse($session->getContext()->getIntents()->has($row));
		self::assertSame([], $session->flush()->getCommandResults());
	}

	public function testSyncAllAppliesStagedCreateWithoutWritingUntilFlush(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		[$users] = $this->flatRegistry();
		$session = new Session($harness->commandExecutor);
		$object = (object) ['name' => 'Staged'];
		$query = new SelectQuery($users);
		$session->create($object, $query->select($query->name)->projection());

		$session->sync();

		self::assertTrue($session->getRepresentations()->has($object));
		self::assertFalse($session->getContext()->getIntents()->has($object));
		self::assertNull($harness->fetchRow('SELECT id FROM users'));
		$session->flush();
		self::assertSame(['name' => 'Staged'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
		self::assertSame([], $session->flush()->getCommandResults());
	}

	public function testStagedPatchOrderMatchesExplicitSyncOrder(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec("INSERT INTO users VALUES (1, 'Original')");
		[$users] = $this->flatRegistry();
		$query = new SelectQuery($users);
		$schema = $query->select($query->id, $query->name)->projection();

		foreach ([true, false] as $syncEach) {
			$harness->exec("UPDATE users SET name = 'Original'");
			$session = new Session($harness->commandExecutor);
			$objects = [(object) ['id' => 1, 'name' => 'Alice'], (object) ['id' => 1, 'name' => 'Bob']];
			foreach ($objects as $object) {
				$session->update($object, $schema);
				if ($syncEach) {
					$session->sync($object);
				}
			}
			$session->flush();

			self::assertSame(['name' => 'Bob'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
		}
	}

	public function testFlushRejectsConflictingWritableObjectsBeforeChangingTheDatabase(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec("INSERT INTO users VALUES (1, 'Original')");
		[$users] = $this->flatRegistry();
		$session = new Session($harness->commandExecutor);
		$query = $harness->database->query($users);
		$query->select($query->id, $query->name)->to(stdClass::class)->writable($session);
		$first = $query->fetchOne(1);
		$second = $query->fetchOne(1);
		$first->name = 'Alice';
		$second->name = 'Bob';

		try {
			$session->flush();
			self::fail('Expected conflicting edits to be rejected.');
		} catch (SyncException $exception) {
			self::assertStringContainsString('multiple values', $exception->getMessage());
		}
		self::assertSame(['name' => 'Original'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));

		$second->name = 'Alice';
		$session->flush();
		self::assertSame(['name' => 'Alice'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testFlushAdoptsStagedGraphAndRetriesGeneratedKeysAfterTransactionFailure(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)');
		$harness->exec('CREATE TABLE user_post (user_id INTEGER, post_id INTEGER, UNIQUE(user_id, post_id))');
		[$users] = $this->m2mRegistry();
		$executor = new class ($harness->commandExecutor) implements CommandExecutorInterface, TransactionalCommandExecutorInterface {
			private bool $fail = true;

			public function __construct(private CommandExecutorInterface $inner)
			{
			}

			public function execute(CommandInterface $command): CommandResult
			{
				return $this->inner->execute($command);
			}

			public function transaction(callable $callback): mixed
			{
				if (! $this->inner instanceof TransactionalCommandExecutorInterface) {
					throw new LogicException('Expected a transactional test executor.');
				}

				return $this->inner->transaction(function () use ($callback): mixed {
					$result = $callback();
					if ($this->fail) {
						$this->fail = false;

						throw new LogicException('failure before commit');
					}

					return $result;
				});
			}
		};
		$session = new Session($executor);
		$post = (object) ['title' => 'New post'];
		$owner = (object) ['id' => 1, 'name' => 'Ada', 'posts' => [$post]];
		$query = new SelectQuery($users);
		$query->select($query->id, $query->name);
		$query->posts->select('id', 'title');
		$session->create($post); // The child inherits its schema when the owner is attached.
		$session->create($owner, $query->projection());

		try {
			$session->flush();
			self::fail('Expected the first transaction to roll back.');
		} catch (LogicException $exception) {
			self::assertSame('failure before commit', $exception->getMessage());
		}
		self::assertNull($harness->fetchRow('SELECT id FROM users'));
		self::assertNull($harness->fetchRow('SELECT id FROM posts'));
		self::assertFalse($session->getRepresentations()->get($post)->requireSingleRecord()->hasKey());

		self::assertCount(3, $session->flush()->getCommandResults());
		self::assertSame(['title' => 'New post'], $harness->fetchRow('SELECT title FROM posts WHERE id = 1'));
		self::assertSame(['user_id' => 1, 'post_id' => 1], $harness->fetchRow('SELECT * FROM user_post'));
		self::assertFalse($session->getContext()->getIntents()->has($post));
		self::assertSame([], $session->flush()->getCommandResults());
	}

	public function testFlushDoesNotRecreateChildWithExplicitSchemaWhenOwnerWasStagedFirst(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, profile_id INTEGER, name TEXT)');
		$harness->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		[$users, $profiles] = $this->profileRegistry();
		$session = new Session($harness->commandExecutor);
		$profile = (object) ['name' => 'New profile'];
		$owner = (object) ['id' => 1, 'name' => 'Ada', 'profile' => $profile];
		$query = new SelectQuery($users);
		$query->select($query->id, $query->name);
		$query->profile->select('name');
		$profileQuery = new SelectQuery($profiles);
		$session->create($owner, $query->projection());
		$session->create($profile, $profileQuery->select($profileQuery->name)->projection());

		self::assertCount(2, $session->flush()->getCommandResults());
		self::assertSame(['total' => 1], $harness->fetchRow('SELECT COUNT(*) AS total FROM profiles'));
		self::assertSame(['profile_id' => 1], $harness->fetchRow('SELECT profile_id FROM users WHERE id = 1'));
	}

	public function testFlushUsesNestedUpdateIntentIdentityWhenChildHasNoReadableKey(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, profile_id INTEGER, name TEXT)');
		$harness->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec("INSERT INTO profiles VALUES (10, 'Old')");
		[$users] = $this->profileRegistry();
		$session = new Session($harness->commandExecutor);
		$profile = (object) ['name' => 'Updated profile'];
		$owner = (object) ['id' => 1, 'name' => 'Ada', 'profile' => $profile];
		$query = new SelectQuery($users);
		$query->select($query->id, $query->name);
		$query->profile->select('name');
		$session->update($profile)->identity(['id' => 10]);
		$session->create($owner, $query->projection());

		$session->flush();

		self::assertSame(['name' => 'Updated profile'], $harness->fetchRow('SELECT name FROM profiles WHERE id = 10'));
		self::assertSame(['profile_id' => 10], $harness->fetchRow('SELECT profile_id FROM users WHERE id = 1'));
	}

	public function testFlushRejectsUnresolvedPendingIntentInsteadOfSilentlyIgnoringIt(): void
	{
		$harness = SqliteMemoryHarness::create();
		$session = new Session($harness->commandExecutor);
		$object = (object) ['name' => 'Missing schema'];
		$session->create($object);

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('root RepresentationSchema');

		try {
			$session->flush();
		} finally {
			self::assertTrue($session->getContext()->getIntents()->has($object));
		}
	}

	public function testDetachIdentifiedChildFromUnloadedM2M(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT)');
		$harness->exec('CREATE TABLE user_post (user_id INTEGER, post_id INTEGER)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$harness->exec("INSERT INTO posts (id, title) VALUES (2, 'Keep'), (3, 'Drop')");
		$harness->exec('INSERT INTO user_post (user_id, post_id) VALUES (1, 2), (1, 3)');
		[$users, $posts] = $this->m2mRegistry(autoIncrementPosts: false);
		$session = new Session($harness->commandExecutor);
		$query = $harness->database->query($users);
		$query->select($query->id, $query->name);

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);

		$session->relation($user, 'posts')->detach($session->identify($posts, ['id' => 3]));
		$session->flush();

		self::assertSame(['post_id' => 2], $harness->fetchRow('SELECT post_id FROM user_post WHERE user_id = 1 AND post_id = 2'));
		self::assertNull($harness->fetchRow('SELECT post_id FROM user_post WHERE user_id = 1 AND post_id = 3'));
		self::assertSame(['title' => 'Drop'], $harness->fetchRow('SELECT title FROM posts WHERE id = 3'));
	}

	public function testExplicitRelationEditingAcrossAllRelationTypesWithSqlite(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, label TEXT, user_id INTEGER)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, user_id INTEGER)');
		$harness->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT)');
		$harness->exec('CREATE TABLE user_tag (user_id INTEGER, tag_id INTEGER)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Alice'), (2, 'Bob')");
		$harness->exec("INSERT INTO profiles (id, label, user_id) VALUES (10, 'Primary', 1), (11, 'Backup', NULL)");
		$harness->exec("INSERT INTO posts (id, title, user_id) VALUES (1, 'Keep', 1), (2, 'Drop', 1)");
		$harness->exec("INSERT INTO tags (id, label) VALUES (100, 'PHP'), (200, 'ORM'), (300, 'SQL')");
		$harness->exec('INSERT INTO user_tag (user_id, tag_id) VALUES (1, 100), (1, 200)');

		[$users, $posts] = $this->fullRelationRegistry();
		$session = new Session($harness->commandExecutor);

		$q = $harness->database->query($users);
		$q->select($q->id, $q->name);
		$q->posts->select('id', 'title', 'user_id');
		$q->profile->select('id', 'label', 'user_id');
		$q->tags->select('id', 'label');
		$alice = $q->where(x()->eq($q->id, 1))->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $alice);

		// HasMany attach + detach
		$newPost = (object) ['title' => 'Added'];
		$postCreateQuery = new SelectQuery($posts);
		$session->create($newPost, $postCreateQuery->select($postCreateQuery->title)->projection());
		$session->relation($alice, 'posts')
			->attach($newPost)
			->detach($alice->posts[1]);

		$postsDiff = $session->relation($alice, 'posts')->diff();
		self::assertCount(1, $postsDiff->getAdded());
		self::assertCount(1, $postsDiff->getRemoved());

		// HasOne loaded swap
		$session->relation($alice, 'profile')->set(11);
		$profileDiff = $session->relation($alice, 'profile')->diff();
		self::assertCount(1, $profileDiff->getAdded());
		self::assertCount(1, $profileDiff->getRemoved());
		self::assertFalse($profileDiff->isCleared());

		// M2M attach + detach by scalar key
		$session->relation($alice, 'tags')->attach(300)->detach(100);
		$tagsDiff = $session->relation($alice, 'tags')->diff();
		self::assertCount(1, $tagsDiff->getAdded());
		self::assertCount(1, $tagsDiff->getRemoved());

		$session->flush();

		self::assertTrue($session->relation($alice, 'posts')->diff()->isEmpty());
		self::assertTrue($session->relation($alice, 'profile')->diff()->isEmpty());
		self::assertTrue($session->relation($alice, 'tags')->diff()->isEmpty());
		self::assertSame(
			[
				['id' => 1, 'title' => 'Keep', 'user_id' => 1],
				['id' => 3, 'title' => 'Added', 'user_id' => 1],
			],
			$harness->connection->fetchAll('SELECT id, title, user_id FROM posts WHERE user_id = 1 ORDER BY id'),
		);
		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 2'));
		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM profiles WHERE id = 10'));
		self::assertSame(['user_id' => 1], $harness->fetchRow('SELECT user_id FROM profiles WHERE id = 11'));
		self::assertSame(
			[
				['user_id' => 1, 'tag_id' => 200],
				['user_id' => 1, 'tag_id' => 300],
			],
			$harness->connection->fetchAll('SELECT user_id, tag_id FROM user_tag WHERE user_id = 1 ORDER BY tag_id'),
		);

		// Follow-up: HasMany replace, HasOne clear, M2M replace on the still-tracked owner
		$session->relation($alice, 'posts')->replace([1]);
		$session->relation($alice, 'profile')->clear();
		$session->relation($alice, 'tags')->replace([100]);
		self::assertTrue($session->relation($alice, 'profile')->diff()->isCleared());

		$session->flush();

		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 3'));
		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM profiles WHERE id = 11'));
		self::assertSame(
			[['user_id' => 1, 'tag_id' => 100]],
			$harness->connection->fetchAll('SELECT user_id, tag_id FROM user_tag WHERE user_id = 1 ORDER BY tag_id'),
		);

		// BelongsTo on an unloaded child: set and clear
		$session2 = new Session($harness->commandExecutor);
		$pq = $harness->database->query($posts);
		$pq->select($pq->id, $pq->title, $pq->user_id);
		$post2 = $pq->where(x()->eq($pq->id, 2))->to(stdClass::class)->writable($session2)->fetchOne();
		self::assertInstanceOf(stdClass::class, $post2);

		$session2->relation($post2, 'author')->set(2);
		$session2->flush();
		self::assertSame(['user_id' => 2], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 2'));

		$session2->relation($post2, 'author')->clear();
		$clearDiff = $session2->relation($post2, 'author')->diff();
		self::assertTrue($clearDiff->isCleared());
		self::assertTrue($clearDiff->hasChanges());

		$session2->flush();
		self::assertTrue($session2->relation($post2, 'author')->diff()->isEmpty());
		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 2'));
	}

	public function testIdentifyScalarPrimaryKeyWithExplicitRelationEditingAgainstSqlite(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT)');
		$harness->exec('CREATE TABLE user_tag (user_id INTEGER, tag_id INTEGER)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Alice')");
		$harness->exec("INSERT INTO tags (id, label) VALUES (100, 'PHP'), (200, 'ORM'), (300, 'SQL')");
		$harness->exec('INSERT INTO user_tag (user_id, tag_id) VALUES (1, 100)');

		[$users, , $tags] = $this->fullRelationRegistry();
		$session = new Session($harness->commandExecutor);

		$user = $session->identify($users, 1);
		$tag = $session->identify($tags, 200);
		$session->relation($user, 'tags')
			->attach($tag)
			->attach(300)
			->detach(100);
		$session->flush();

		self::assertSame(
			[
				['user_id' => 1, 'tag_id' => 200],
				['user_id' => 1, 'tag_id' => 300],
			],
			$harness->connection->fetchAll('SELECT user_id, tag_id FROM user_tag WHERE user_id = 1 ORDER BY tag_id'),
		);
	}

	public function testFlushSynchronizesPendingJoinKeyBeforePlanningRelationWrites(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE departments (id INTEGER PRIMARY KEY, code TEXT)');
		$harness->exec('CREATE TABLE employees (id INTEGER PRIMARY KEY, department_code TEXT)');
		$harness->exec('INSERT INTO departments (id, code) VALUES (1, NULL)');
		$harness->exec('INSERT INTO employees (id, department_code) VALUES (10, NULL)');

		$registry = new Registry();
		$employees = $registry->collection('employees')->primaryKey('id')
			->field('id', 'int')->end()->field('department_code', 'string')->end();
		$departments = $registry->collection('departments')->primaryKey('id')
			->field('id', 'int')->end()->field('code', 'string')->end();
		$departments->hasMany('employees', 'employees')->innerKey('code')->outerKey('department_code');

		$session = new Session($harness->commandExecutor);
		$query = $harness->database->query($departments);
		$department = $query->select($query->id, $query->code)->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $department);
		$department->code = 'SUPPORT';
		$session->relation($department, 'employees')->attach($session->identify($employees, 10));

		$session->flush();

		self::assertSame(['code' => 'SUPPORT'], $harness->fetchRow('SELECT code FROM departments WHERE id = 1'));
		self::assertSame(['department_code' => 'SUPPORT'], $harness->fetchRow('SELECT department_code FROM employees WHERE id = 10'));
	}

	public function testRelationPersistenceGuardsRejectConflictsPkMutationAndCyclesWithoutTouchingSqlite(): void
	{
		// 1. Cross-owner HasMany attach conflict rolls back cleanly and valid owner flushes to SQLite.
		$conflictHarness = SqliteMemoryHarness::create();
		$conflictHarness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$conflictHarness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER)');
		$conflictHarness->exec("INSERT INTO users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
		$conflictHarness->exec("INSERT INTO posts (id, title, user_id) VALUES (10, 'Original', NULL)");
		[$users, $posts] = $this->fullRelationRegistry();
		$conflictSession = new Session($conflictHarness->commandExecutor);

		$user1 = $conflictSession->identify($users, 1);
		$user2 = $conflictSession->identify($users, 2);
		$post10 = $conflictSession->identify($posts, 10);

		$conflictSession->relation($user1, 'posts')->attach($post10);
		$user2Posts = $conflictSession->relation($user2, 'posts')->attach($post10);

		try {
			$conflictSession->flush();
			self::fail('Expected flush to reject conflicting HasMany attaches.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}

		self::assertCount(1, $user2Posts->diff()->getAdded());
		self::assertCount(1, $conflictSession->relation($user1, 'posts')->diff()->getAdded());
		self::assertSame(['user_id' => null], $conflictHarness->fetchRow('SELECT user_id FROM posts WHERE id = 10'));

		$conflictSession->relation($user1, 'posts')->detach($post10);
		$conflictSession->flush();
		self::assertSame(['user_id' => 2], $conflictHarness->fetchRow('SELECT user_id FROM posts WHERE id = 10'));

		// 2. Identifying HasOne existing-record PK mutation is rejected before modifying SQLite.
		$pkHarness = SqliteMemoryHarness::create();
		$pkHarness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$pkHarness->exec('CREATE TABLE profiles (user_id INTEGER PRIMARY KEY, bio TEXT)');
		$pkHarness->exec("INSERT INTO users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
		$pkHarness->exec("INSERT INTO profiles (user_id, bio) VALUES (1, 'Bio')");

		$pkRegistry = new Registry();
		$pkRegistry->collection('profiles')
			->table('profiles')
			->primaryKey('user_id')
			->field('user_id', 'int')->end()
			->field('bio', 'string')->end();
		$pkUsers = $pkRegistry->collection('users')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$pkUsers->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);

		$pkSession = new Session($pkHarness->commandExecutor);
		$pkQuery1 = $pkHarness->database->query($pkUsers);
		$pkQuery1->select($pkQuery1->id, $pkQuery1->name);
		$pkQuery1->profile->select('user_id', 'bio');
		$loadedUser1 = $pkQuery1->where(x()->eq($pkQuery1->id, 1))->to(stdClass::class)->writable($pkSession)->fetchOne();

		$pkQuery2 = $pkHarness->database->query($pkUsers);
		$pkQuery2->select($pkQuery2->id, $pkQuery2->name);
		$pkQuery2->profile->select('user_id', 'bio');
		$loadedUser2 = $pkQuery2->where(x()->eq($pkQuery2->id, 2))->to(stdClass::class)->writable($pkSession)->fetchOne();

		self::assertInstanceOf(stdClass::class, $loadedUser1);
		self::assertInstanceOf(stdClass::class, $loadedUser2);
		self::assertInstanceOf(stdClass::class, $loadedUser1->profile);
		self::assertNull($loadedUser2->profile);

		$profile = $pkSession->relation($loadedUser2, 'profile')->set($loadedUser1->profile);

		try {
			$pkSession->flush();
			self::fail('Expected flush to reject existing-record primary key mutation.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Cannot edit primary key field 'profiles.user_id' on existing record via relation write.", $exception->getMessage());
		}

		self::assertCount(1, $profile->diff()->getAdded());
		self::assertSame(['user_id' => 1, 'bio' => 'Bio'], $pkHarness->fetchRow('SELECT user_id, bio FROM profiles WHERE user_id = 1'));

		// 3. Generated-key BelongsTo cycle is rejected with rollback; acyclic order still flushes cleanly.
		$cycleHarness = SqliteMemoryHarness::create();
		$cycleHarness->exec('CREATE TABLE nodes (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER, label TEXT)');

		$cycleRegistry = new Registry();
		$nodes = $cycleRegistry->collection('nodes')
			->table('nodes')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('parent_id', 'int')->end()
			->field('label', 'string')->end();
		$nodes->belongsTo('parent', 'nodes')->innerKey('parent_id')->outerKey('id')->nullable(true);

		$cycleSession = new Session($cycleHarness->commandExecutor);
		$nodeQuery = new SelectQuery($nodes);
		$nodeSchema = $nodeQuery->select($nodeQuery->label)->projection();
		$nodeA = (object) ['label' => 'Node A'];
		$nodeB = (object) ['label' => 'Node B'];
		$cycleSession->create($nodeA, $nodeSchema);
		$cycleSession->create($nodeB, $nodeSchema);
		$cycleSession->sync();

		$cycleSession->relation($nodeA, 'parent')->set($nodeB);
		$nodeBParent = $cycleSession->relation($nodeB, 'parent')->set($nodeA);

		try {
			$cycleSession->flush();
			self::fail('Expected flush to reject a generated-key BelongsTo cycle.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Circular unresolved generated-key dependency detected across relation edits.', $exception->getMessage());
		}

		self::assertCount(1, $nodeBParent->diff()->getAdded());
		self::assertSame([], $cycleHarness->connection->fetchAll('SELECT id, parent_id, label FROM nodes'));

		$nodeBParent->clear();
		$cycleSession->flush();
		$rows = $cycleHarness->connection->fetchAll('SELECT id, parent_id, label FROM nodes ORDER BY id');
		self::assertCount(2, $rows);
		self::assertSame('Node B', $rows[0]['label']);
		self::assertNull($rows[0]['parent_id']);
		self::assertSame('Node A', $rows[1]['label']);
		self::assertSame($rows[0]['id'], $rows[1]['parent_id']);
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function fullRelationRegistry(): array
	{
		$registry = new Registry();
		$profiles = $registry->collection('profiles')
			->table('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->end();
		$posts = $registry->collection('posts')
			->table('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();
		$tags = $registry->collection('tags')
			->table('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end();
		$registry->collection('user_tag')
			->table('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$users = $registry->collection('users')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);
		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		$posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->nullable(true);

		return [$users, $posts, $tags];
	}

	/**
	 * @return array{0: CollectionInterface}
	 */
	private function flatRegistry(bool $autoIncrement = true): array
	{
		$registry = new Registry();
		$users = $registry->collection('users')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement($autoIncrement)->end()
			->field('name', 'string')->end()
			->field('email', 'string')->end();

		return [$users];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function profileRegistry(): array
	{
		$registry = new Registry();
		$profiles = $registry->collection('profiles')
			->table('profiles')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$users = $registry->collection('users')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('profile_id', 'int')->end()
			->field('name', 'string')->end();
		$users->belongsTo('profile', 'profiles')->innerKey('profile_id')->outerKey('id')->nullable(true);

		return [$users, $profiles];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function m2mRegistry(bool $autoIncrementPosts = true): array
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->table('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement($autoIncrementPosts)->end()
			->field('title', 'string')->end();
		$registry->collection('user_post')
			->table('user_post')
			->field('user_id', 'int')->end()
			->field('post_id', 'int')->end();
		$users = $registry->collection('users')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->relation('posts', M2MRelation::class)
			->collection('posts')
			->innerKey('id')
			->outerKey('id')
			->through('user_post')
				->innerKey('user_id')
				->outerKey('post_id')
				->end();

		return [$users, $posts];
	}
}
