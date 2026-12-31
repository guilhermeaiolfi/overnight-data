<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\FlushStatus;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class SessionSaveApiSmokeTest extends TestCase
{
	public function testCreateFlatRecordViaProjectionFlush(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		[$users] = $this->flatRegistry();
		$session = $harness->database->session();
		$row = new stdClass();
		$row->name = 'Guilherme';

		$q = $session->query($users);
		$map = $q->select($q->name)->getRepresentationSchema();
		$session->create($row, $map);
		$session->flush();

		self::assertSame(['name' => 'Guilherme'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testUpdateFlatRecordViaProjectionFlush(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Old')");
		[$users] = $this->flatRegistry();
		$session = $harness->database->session();
		$row = new stdClass();
		$row->id = 1;
		$row->name = 'Updated name';

		$q = $session->query($users);
		$map = $q->select($q->id, $q->name)->getRepresentationSchema();
		$session->update($row, $map);
		$session->flush();

		self::assertSame(['name' => 'Updated name'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testIdentifyThenUpdateProjectionOnFlush(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Old')");
		[$users] = $this->flatRegistry();
		$session = $harness->database->session();

		$target = $session->identify($users, ['id' => 1]);
		$row = (object) ['name' => 'Updated after identify'];

		$q = new SelectQuery($users);
		$map = $q->select($q->id, $q->name)->getRepresentationSchema();
		$session->update($row, $map)->identity($target->getKey());
		$session->flush();

		self::assertSame(['name' => 'Updated after identify'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testUpdateFlatRecordWithExplicitIdentityWhenPkNotOnDto(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Old')");
		[$users] = $this->flatRegistry();
		$session = $harness->database->session();
		$row = new stdClass();
		$row->name = 'Patched by identity';

		$q = $session->query($users);
		$map = $q->select($q->name)->getRepresentationSchema();
		$session->update($row, $map)->identity(['id' => 1]);
		$session->flush();

		self::assertSame(['name' => 'Patched by identity'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testCreateWithAppAssignedPrimaryKeyInsertsThatKey(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		[$users] = $this->flatRegistry(autoIncrement: false);
		$session = $harness->database->session();
		$row = new stdClass();
		$row->id = 10;
		$row->name = 'Assigned';

		$q = $session->query($users);
		$map = $q->select($q->id, $q->name)->getRepresentationSchema();
		$session->create($row, $map);
		$session->flush();

		self::assertSame(['id' => 10, 'name' => 'Assigned'], $harness->fetchRow('SELECT id, name FROM users WHERE id = 10'));
	}

	public function testUpdateSkipsMissingSelectedPropertyAndWritesExplicitNull(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT)');
		$harness->exec("INSERT INTO users (id, name, email) VALUES (1, 'Old', 'old@example.test')");
		[$users] = $this->flatRegistry();
		$session = $harness->database->session();
		$row = new stdClass();
		$row->id = 1;
		$row->email = null;

		$q = $session->query($users);
		$map = $q->select($q->id, $q->name, $q->email)->getRepresentationSchema();
		$session->update($row, $map);
		$session->flush();

		self::assertSame(['name' => 'Old', 'email' => null], $harness->fetchRow('SELECT name, email FROM users WHERE id = 1'));
	}

	public function testAliasWritesFromAliasPath(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT)');
		[$users] = $this->flatRegistry();
		$session = $harness->database->session();
		$row = new stdClass();
		$row->displayName = 'Alias';

		$q = $session->query($users);
		$map = $q->select($q->name->as('displayName'))->getRepresentationSchema();
		$session->create($row, $map);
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
		$session = $harness->database->session();
		$user = new stdClass();
		$user->id = 1;
		$user->profileName = 'Public profile';

		$q = new SelectQuery($users);
		$map = $q->select($q->id, $q->profile->name->as('profileName'))->getRepresentationSchema();
		$session->update($user, $map)->create('profile');
		$session->flush();

		self::assertSame(['name' => 'Public profile'], $harness->fetchRow('SELECT name FROM profiles WHERE id = 1'));
		self::assertSame(['profile_id' => 1], $harness->fetchRow('SELECT profile_id FROM users WHERE id = 1'));
	}

	public function testFlatCreateM2MTarget(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)');
		$harness->exec('CREATE TABLE user_post (user_id INTEGER, post_id INTEGER, UNIQUE(user_id, post_id))');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		[$users] = $this->m2mRegistry();
		$session = $harness->database->session();
		$user = new stdClass();
		$user->id = 1;
		$user->newPostTitle = 'New M2M post';

		$q = new SelectQuery($users);
		$map = $q->select($q->id, $q->posts->title->as('newPostTitle'))->getRepresentationSchema();
		$session->update($user, $map)->create('posts');
		$session->flush();

		self::assertSame(['title' => 'New M2M post'], $harness->fetchRow('SELECT title FROM posts WHERE id = 1'));
		self::assertSame(['user_id' => 1, 'post_id' => 1], $harness->fetchRow('SELECT user_id, post_id FROM user_post'));
	}

	public function testFlushAppliesOverlayToQueryCreatedWritableObjectWithoutExplicitSync(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT)');
		$harness->exec('CREATE TABLE user_post (user_id INTEGER, post_id INTEGER, UNIQUE(user_id, post_id))');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		[$users] = $this->m2mRegistry();
		$session = $harness->database->session();
		$query = $harness->database->query($users);
		$query->select($query->id, $query->name);

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);
		$user->newPostTitle = 'New post';

		$u = $harness->database->query($users);
		$extra = $u->select($u->posts->title->as('newPostTitle'))->getRepresentationSchema();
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
		$session = $harness->database->session();
		$row = new stdClass();
		$row->id = 1;
		$row->name = 'Updated without sync';

		$q = new SelectQuery($users);
		$map = $q->select($q->id, $q->name)->getRepresentationSchema();
		$session->update($row, $map);
		$session->flush();

		self::assertSame(['name' => 'Updated without sync'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
		$finished = [];
		$session->on(FinishHook::Finished, static function (bool $committed, FlushStatus $status) use (&$finished): void {
			$finished[] = [$committed, $status->getError(), $status->getOutcomes()];
		});
		self::assertTrue($session->flush());
		self::assertSame([[false, null, []]], $finished);
	}

	public function testStagedCreateWritesOnlyOnFlushAndDoesNotReplay(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		[$users] = $this->flatRegistry();
		$session = $harness->database->session();
		$object = (object) ['name' => 'Staged'];
		$query = $session->query($users);
		$session->create($object, $query->select($query->name)->getRepresentationSchema());

		self::assertNull($harness->fetchRow('SELECT id FROM users'));
		self::assertTrue($session->flush());
		self::assertNotNull($session->representations->getRecord($object));
		self::assertTrue($session->flush());
		self::assertSame([['name' => 'Staged']], $harness->sql->fetchAll('SELECT name FROM users'));
	}

	public function testArrayPatchesApplyInStagingOrder(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec("INSERT INTO users VALUES (1, 'Original')");
		[$users] = $this->flatRegistry();
		$session = $harness->database->session();

		$session->update(['name' => 'Alice'], $users)->identity(1);
		$session->update(['name' => 'Bob'], $users)->identity(1);

		self::assertSame(['name' => 'Original'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
		self::assertTrue($session->flush());
		self::assertSame(['name' => 'Bob'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testFlushRejectsConflictingWritableObjectsBeforeChangingTheDatabase(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec("INSERT INTO users VALUES (1, 'Original')");
		[$users] = $this->flatRegistry();
		$session = $harness->database->session();
		$query = $harness->database->query($users);
		$query->select($query->id, $query->name)->to(stdClass::class)->writable($session);
		$first = $query->fetchOne(1);
		$second = $query->fetchOne(1);
		$first->name = 'Alice';
		$second->name = 'Bob';

		try {
			$session->flush();
			self::fail('Expected conflicting edits to be rejected.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('Sync conflict on users.name', $exception->getMessage());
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
		[$users, $posts] = $this->m2mRegistry();
		$session = $harness->database->session();
		$attempts = 0;
		$session->on(ReportHook::BeforeCommit, static function (array $outcomes) use (&$attempts): void {
			self::assertCount(3, $outcomes);
			if (++$attempts === 1) {
				throw new LogicException('failure before commit');
			}
		});
		$post = (object) ['title' => 'New post'];
		$owner = (object) ['id' => 1, 'name' => 'Ada', 'posts' => [$post]];
		$query = new SelectQuery($users);
		$query->select($query->id, $query->name);
		$query->posts->select('id', 'title');
		$postIntent = $session->create($post, $posts);
		$session->create($owner, $query->getRepresentationSchema());

		try {
			$session->flush();
			self::fail('Expected the first transaction to roll back.');
		} catch (LogicException $exception) {
			self::assertSame('failure before commit', $exception->getMessage());
		}
		self::assertNull($harness->fetchRow('SELECT id FROM users'));
		self::assertNull($harness->fetchRow('SELECT id FROM posts'));
		self::assertNull($harness->fetchRow('SELECT post_id FROM user_post'));
		self::assertFalse($postIntent->hasKey());
		self::assertFalse(property_exists($post, 'id'));

		self::assertTrue($session->flush());
		self::assertSame(['title' => 'New post'], $harness->fetchRow('SELECT title FROM posts WHERE id = 1'));
		self::assertSame(['user_id' => 1, 'post_id' => 1], $harness->fetchRow('SELECT * FROM user_post'));
		self::assertTrue($session->flush());
		self::assertSame(2, $attempts);
	}

	public function testFlushDoesNotRecreateChildWithExplicitSchemaWhenOwnerWasStagedFirst(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, profile_id INTEGER, name TEXT)');
		$harness->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		[$users, $profiles] = $this->profileRegistry();
		$session = $harness->database->session();
		$profile = (object) ['name' => 'New profile'];
		$owner = (object) ['id' => 1, 'name' => 'Ada', 'profile' => $profile];
		$query = new SelectQuery($users);
		$query->select($query->id, $query->name);
		$query->profile->select('name');
		$profileQuery = new SelectQuery($profiles);
		$session->create($owner, $query->getRepresentationSchema());
		$session->create($profile, $profileQuery->select($profileQuery->name)->getRepresentationSchema());

		$session->on(ReportHook::Committed, static function (array $outcomes): void {
			self::assertCount(2, $outcomes);
		});
		self::assertTrue($session->flush());
		self::assertSame(['total' => 1], $harness->fetchRow('SELECT COUNT(*) AS total FROM profiles'));
		self::assertSame(['profile_id' => 1], $harness->fetchRow('SELECT profile_id FROM users WHERE id = 1'));
	}

	public function testFlushUsesNestedUpdateIntentIdentityWhenChildHasNoReadableKey(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, profile_id INTEGER, name TEXT)');
		$harness->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec("INSERT INTO profiles VALUES (10, 'Old')");
		[$users, $profiles] = $this->profileRegistry();
		$session = $harness->database->session();
		$profile = (object) ['name' => 'Updated profile'];
		$owner = (object) ['id' => 1, 'name' => 'Ada', 'profile' => $profile];
		$query = new SelectQuery($users);
		$query->select($query->id, $query->name);
		$query->profile->select('name');
		$session->update($profile, $profiles)->identity(['id' => 10]);
		$session->create($owner, $query->getRepresentationSchema());

		$session->flush();

		self::assertSame(['name' => 'Updated profile'], $harness->fetchRow('SELECT name FROM profiles WHERE id = 10'));
		self::assertSame(['profile_id' => 10], $harness->fetchRow('SELECT profile_id FROM users WHERE id = 1'));
	}

	public function testFlushRejectsUnresolvedPendingIntentInsteadOfSilentlyIgnoringIt(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		[$users] = $this->flatRegistry();
		$session = $harness->database->session();
		$session->update((object) ['name' => 'Missing identity'], $users);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('identity');

		try {
			$session->flush();
		} finally {
			self::assertNull($harness->fetchRow('SELECT id FROM users'));
		}
	}

	public function testDetachIdentifiedChildFromUnloadedM2M(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT)');
		$harness->exec('CREATE TABLE user_post (user_id INTEGER, post_id INTEGER, UNIQUE(user_id, post_id))');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$harness->exec("INSERT INTO posts (id, title) VALUES (2, 'Keep'), (3, 'Drop')");
		$harness->exec('INSERT INTO user_post (user_id, post_id) VALUES (1, 2), (1, 3)');
		[$users, $posts] = $this->m2mRegistry(autoIncrementPosts: false);
		$session = $harness->database->session();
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
		$harness->exec('CREATE TABLE user_tag (user_id INTEGER, tag_id INTEGER, UNIQUE(user_id, tag_id))');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Alice'), (2, 'Bob')");
		$harness->exec("INSERT INTO profiles (id, label, user_id) VALUES (10, 'Primary', 1), (11, 'Backup', NULL)");
		$harness->exec("INSERT INTO posts (id, title, user_id) VALUES (1, 'Keep', 1), (2, 'Drop', 1)");
		$harness->exec("INSERT INTO tags (id, label) VALUES (100, 'PHP'), (200, 'ORM'), (300, 'SQL')");
		$harness->exec('INSERT INTO user_tag (user_id, tag_id) VALUES (1, 100), (1, 200)');

		[$users, $posts] = $this->fullRelationRegistry();
		$session = $harness->database->session();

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
		$newPost = $session->create($newPost, $postCreateQuery->select($postCreateQuery->title)->getRepresentationSchema());
		$session->relation($alice, 'posts')
			->attach($newPost)
			->detach($alice->posts[1]);


		// HasOne loaded swap
		$session->relation($alice, 'profile')->set(11);

		// M2M attach + detach by scalar key
		$session->relation($alice, 'tags')->attach(300)->detach(100);

		$session->flush();

		self::assertSame(
			[
				['id' => 1, 'title' => 'Keep', 'user_id' => 1],
				['id' => 3, 'title' => 'Added', 'user_id' => 1],
			],
			$harness->sql->fetchAll('SELECT id, title, user_id FROM posts WHERE user_id = 1 ORDER BY id'),
		);
		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 2'));
		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM profiles WHERE id = 10'));
		self::assertSame(['user_id' => 1], $harness->fetchRow('SELECT user_id FROM profiles WHERE id = 11'));
		self::assertSame(
			[
				['user_id' => 1, 'tag_id' => 200],
				['user_id' => 1, 'tag_id' => 300],
			],
			$harness->sql->fetchAll('SELECT user_id, tag_id FROM user_tag WHERE user_id = 1 ORDER BY tag_id'),
		);

		// Follow-up: HasMany replace, HasOne clear, M2M replace on the still-tracked owner
		$session->relation($alice, 'posts')->replace([1]);
		$session->relation($alice, 'profile')->clear();
		$session->relation($alice, 'tags')->replace([100]);

		$session->flush();

		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 3'));
		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM profiles WHERE id = 11'));
		self::assertSame(
			[['user_id' => 1, 'tag_id' => 100]],
			$harness->sql->fetchAll('SELECT user_id, tag_id FROM user_tag WHERE user_id = 1 ORDER BY tag_id'),
		);

		// BelongsTo on an unloaded child: set and clear
		$session2 = $harness->database->session();
		$pq = $harness->database->query($posts);
		$pq->select($pq->id, $pq->title, $pq->user_id);
		$post2 = $pq->where(x()->eq($pq->id, 2))->to(stdClass::class)->writable($session2)->fetchOne();
		self::assertInstanceOf(stdClass::class, $post2);

		$session2->relation($post2, 'author')->set(2);
		$session2->flush();
		self::assertSame(['user_id' => 2], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 2'));

		$session2->relation($post2, 'author')->clear();

		$session2->flush();
		self::assertSame(['user_id' => null], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 2'));
	}

	public function testIdentifyScalarPrimaryKeyWithExplicitRelationEditingAgainstSqlite(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT)');
		$harness->exec('CREATE TABLE user_tag (user_id INTEGER, tag_id INTEGER, UNIQUE(user_id, tag_id))');
		$harness->exec("INSERT INTO users (id, name) VALUES (1, 'Alice')");
		$harness->exec("INSERT INTO tags (id, label) VALUES (100, 'PHP'), (200, 'ORM'), (300, 'SQL')");
		$harness->exec('INSERT INTO user_tag (user_id, tag_id) VALUES (1, 100)');

		[$users, , $tags] = $this->fullRelationRegistry();
		$session = $harness->database->session();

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
			$harness->sql->fetchAll('SELECT user_id, tag_id FROM user_tag WHERE user_id = 1 ORDER BY tag_id'),
		);
	}

	#[TestWith([null])]
	#[TestWith(['OLD'])]
	public function testFlushSynchronizesPendingJoinKeyBeforePlanningRelationWrites(?string $oldCode): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE departments (id INTEGER PRIMARY KEY, code TEXT)');
		$harness->exec('CREATE TABLE employees (id INTEGER PRIMARY KEY, department_code TEXT)');
		$harness->sql->sql('INSERT INTO departments (id, code) VALUES (1, ?)', [$oldCode]);
		$harness->exec('INSERT INTO employees (id, department_code) VALUES (10, NULL)');

		$definitions = new Definitions();
		$employees = $definitions->collection('employees')->primaryKey('id')
			->field('id', 'int')->end()->field('department_code', 'string')->end();
		$departments = $definitions->collection('departments')->primaryKey('id')
			->field('id', 'int')->end()->field('code', 'string')->end();
		$departments->hasMany('employees', 'employees')->innerKey('code')->outerKey('department_code');
		$registry = $definitions->build();
		$employees = $registry->getCollection('employees');
		$departments = $registry->getCollection('departments');

		$session = $harness->database->session();
		$query = $session->query($departments);
		$department = $query->select($query->id, $query->code)->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $department);
		$department->code = 'SUPPORT';
		$session->relation($department, 'employees')->attach($session->identify($employees, 10));

		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame(['code' => $oldCode], $harness->fetchRow('SELECT code FROM departments WHERE id = 1'));
		self::assertSame(['department_code' => null], $harness->fetchRow('SELECT department_code FROM employees WHERE id = 10'));
		self::assertTrue($session->flush());

		self::assertSame(['code' => 'SUPPORT'], $harness->fetchRow('SELECT code FROM departments WHERE id = 1'));
		self::assertSame(['department_code' => 'SUPPORT'], $harness->fetchRow('SELECT department_code FROM employees WHERE id = 10'));
	}

	public function testRelationPersistenceRejectsPrimaryKeyMutation(): void
	{
		// Identifying HasOne existing-record PK mutation is rejected before modifying SQLite.
		$pkHarness = SqliteMemoryHarness::create();
		$pkHarness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$pkHarness->exec('CREATE TABLE profiles (user_id INTEGER PRIMARY KEY, bio TEXT)');
		$pkHarness->exec("INSERT INTO users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
		$pkHarness->exec("INSERT INTO profiles (user_id, bio) VALUES (1, 'Bio')");

		$definitions = new Definitions();
		$definitions->collection('profiles')
			->table('profiles')
			->primaryKey('user_id')
			->field('user_id', 'int')->end()
			->field('bio', 'string')->end();
		$pkUsers = $definitions->collection('users')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$pkUsers->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);
		$pkRegistry = $definitions->build();
		$pkUsers = $pkRegistry->getCollection('users');

		$pkSession = $pkHarness->database->session();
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

		$pkSession->relation($loadedUser2, 'profile')->set($loadedUser1->profile);

		try {
			$pkSession->flush();
			self::fail('Expected flush to reject existing-record primary key mutation.');
		} catch (LogicException $exception) {
			self::assertStringContainsString("Cannot modify primary key column 'profiles.user_id'", $exception->getMessage());
		}

		self::assertSame(['user_id' => 1, 'bio' => 'Bio'], $pkHarness->fetchRow('SELECT user_id, bio FROM profiles WHERE user_id = 1'));

	}

	public function testGeneratedKeyCycleRollsBackAndCanBeCorrectedInTheSameSession(): void
	{
		$cycleHarness = SqliteMemoryHarness::create();
		$cycleHarness->exec('CREATE TABLE nodes (id INTEGER PRIMARY KEY AUTOINCREMENT, parent_id INTEGER, label TEXT)');

		$definitions = new Definitions();
		$nodes = $definitions->collection('nodes')
			->table('nodes')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('parent_id', 'int')->end()
			->field('label', 'string')->end();
		$nodes->belongsTo('parent', 'nodes')->innerKey('parent_id')->outerKey('id')->nullable(true);
		$cycleRegistry = $definitions->build();
		$nodes = $cycleRegistry->getCollection('nodes');

		$cycleSession = $cycleHarness->database->session();
		$nodeQuery = new SelectQuery($nodes);
		$nodeSchema = $nodeQuery->select($nodeQuery->label)->getRepresentationSchema();
		$nodeA = (object) ['label' => 'Node A'];
		$nodeB = (object) ['label' => 'Node B'];
		$nodeA = $cycleSession->create($nodeA, $nodeSchema);
		$nodeB = $cycleSession->create($nodeB, $nodeSchema);

		$cycleSession->relation($nodeA, 'parent')->set($nodeB);
		$nodeBParent = $cycleSession->relation($nodeB, 'parent')->set($nodeA);

		try {
			$cycleSession->flush();
			self::fail('Expected flush to reject a generated-key BelongsTo cycle.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('Cyclic foreign-key dependency detected among unconfirmed records', $exception->getMessage());
		}

		self::assertSame([], $cycleHarness->sql->fetchAll('SELECT id, parent_id, label FROM nodes'));

		$nodeBParent->clear();
		self::assertTrue($cycleSession->flush());
		$rows = $cycleHarness->sql->fetchAll('SELECT id, parent_id, label FROM nodes ORDER BY id');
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
		$definitions = new Definitions();
		$profiles = $definitions->collection('profiles')
			->table('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->end();
		$posts = $definitions->collection('posts')
			->table('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();
		$tags = $definitions->collection('tags')
			->table('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end();
		$definitions->collection('user_tag')
			->table('user_tag')
			->unique(['user_id', 'tag_id'])
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$users = $definitions->collection('users')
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
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$tags = $registry->getCollection('tags');
		$users = $registry->getCollection('users');

		return [$users, $posts, $tags];
	}

	/**
	 * @return array{0: CollectionInterface}
	 */
	private function flatRegistry(bool $autoIncrement = true): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement($autoIncrement)->end()
			->field('name', 'string')->end()
			->field('email', 'string')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		return [$users];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function profileRegistry(): array
	{
		$definitions = new Definitions();
		$profiles = $definitions->collection('profiles')
			->table('profiles')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$users = $definitions->collection('users')
			->table('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('profile_id', 'int')->end()
			->field('name', 'string')->end();
		$users->belongsTo('profile', 'profiles')->innerKey('profile_id')->outerKey('id')->nullable(true);
		$registry = $definitions->build();
		$profiles = $registry->getCollection('profiles');
		$users = $registry->getCollection('users');

		return [$users, $profiles];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function m2mRegistry(bool $autoIncrementPosts = true): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->table('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement($autoIncrementPosts)->end()
			->field('title', 'string')->end();
		$definitions->collection('user_post')
			->table('user_post')
			->unique(['user_id', 'post_id'])
			->field('user_id', 'int')->end()
			->field('post_id', 'int')->end();
		$users = $definitions->collection('users')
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
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');

		return [$users, $posts];
	}
}
