<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Session;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class RelationPersistenceBugRegressionTest extends TestCase
{
	public function testHasManyDetachRejectsUnknownChildWhileM2MAllowsBlindDetach(): void
	{
		$db = $this->harness();
		$registry = $this->registry();
		$db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
		$db->exec("INSERT INTO posts (id, user_id, title) VALUES (99, 2, 'Grace post')");
		$db->exec("INSERT INTO tags (id, label) VALUES (3, 'php')");
		$db->exec('INSERT INTO user_tag (user_id, tag_id) VALUES (1, 3)');
		$users = $registry->getCollection('users');
		$session = new Session($db->commandExecutor);
		$q = $db->database->query($users);
		$user1 = $q->select($q->id, $q->name)->where(x()->eq($q->id, 1))->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user1);

		try {
			$session->detach(99, $user1, 'posts');
			self::fail('Expected unknown HasMany detach to throw StateException.');
		} catch (StateException) {
		}
		self::assertSame(['user_id' => 2], $db->fetchRow('SELECT user_id FROM posts WHERE id = 99'));

		$session->detach(3, $user1, 'tags');
		$session->flush();

		self::assertNull($db->fetchRow('SELECT * FROM user_tag WHERE user_id = 1 AND tag_id = 3'));
		self::assertSame(['id' => 3], $db->fetchRow('SELECT id FROM tags WHERE id = 3'));
	}

	public function testExplicitDetachTakesPrecedenceOverStaleDtosAndRejectsConflictingDtoEdit(): void
	{
		$db = $this->harness();
		$registry = $this->registry();
		$db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
		$db->exec("INSERT INTO posts (id, user_id, title) VALUES (10, 1, 'Keep'), (11, 1, 'Drop'), (20, 2, 'G1'), (21, 2, 'G2')");
		$users = $registry->getCollection('users');
		$session = new Session($db->commandExecutor);

		$fetchUser = static function (int $id) use ($db, $users, $session): stdClass {
			$q = $db->database->query($users);
			$q->posts->select('id', 'title');
			$dto = $q->select($q->id, $q->name)->where(x()->eq($q->id, $id))->to(stdClass::class)->writable($session)->fetchOne();
			self::assertInstanceOf(stdClass::class, $dto);

			return $dto;
		};

		$user1a = $fetchUser(1);
		$user1b = $fetchUser(1);
		$session->detach($user1a->posts[1], $user1a, 'posts');
		$session->sync();
		$session->flush();

		self::assertSame(['id' => 10], $db->fetchRow('SELECT id FROM posts WHERE id = 10'));
		self::assertNull($db->fetchRow('SELECT id FROM posts WHERE id = 11'));
		self::assertCount(2, $user1b->posts);

		$user2 = $fetchUser(2);
		$session->detach($user2->posts[1], $user2, 'posts');
		$user2->posts = [$user2->posts[0]];
		$session->sync($user2);

		$extra = (object) ['id' => 99, 'title' => 'Extra'];
		$session->identify($registry->getCollection('posts'), ['id' => 99], $extra);
		$user2->posts = [$user2->posts[0], $extra];

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('modified after an explicit relation edit');

		$session->sync($user2);
	}

	public function testHasOneRequiresKnownBaselineAndDeletesOldTargetBeforeInsertingReplacement(): void
	{
		$db = $this->harness();
		$registry = $this->registry();
		$db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$db->exec("INSERT INTO profiles (id, user_id, label) VALUES (5, 1, 'Old')");
		$users = $registry->getCollection('users');
		$profiles = $registry->getCollection('profiles');
		$session = new Session($db->commandExecutor);

		$q = $db->database->query($users);
		$unloaded = $q->select($q->id, $q->name)->where(x()->eq($q->id, 1))->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $unloaded);

		try {
			$session->detach(5, $unloaded, 'profile');
			self::fail('Expected unloaded existing HasOne detach to throw.');
		} catch (StateException) {
		}

		$ownerRecord = $session->getRepresentations()->get($unloaded)?->requireRootRecord();
		self::assertNotNull($ownerRecord);
		$session->getRelations()->getOrCreate($ownerRecord, 'profile', $users->getRelation('profile')->getCardinality(), RepresentationSchema::forPrimaryKey($profiles))
			->set($session->getRepresentations()->get($session->identify($profiles, ['id' => 9]))?->requireRootRecord());

		try {
			$session->flush();
			self::fail('Expected unbaselined HasOne change to throw on flush.');
		} catch (RelationPersistenceException) {
		}

		$db->exec('DELETE FROM profiles');
		$db->exec("INSERT INTO profiles (id, user_id, label) VALUES (5, 1, 'Old')");
		$freshSession = new Session($db->commandExecutor);
		$pq = new SelectQuery($profiles);
		$newProfile = (object) ['label' => 'New'];
		// Track replacement record BEFORE hydrating the old baseline so insertion order hits UNIQUE unless ordered.
		$freshSession->create($newProfile, $pq->select($pq->label)->projection());
		$freshSession->sync($newProfile);

		$uq = $db->database->query($users);
		$uq->profile->select('id', 'label');
		$loaded = $uq->select($uq->id, $uq->name)->where(x()->eq($uq->id, 1))->to(stdClass::class)->writable($freshSession)->fetchOne();
		self::assertInstanceOf(stdClass::class, $loaded);

		$loaded->profile = $newProfile;
		$freshSession->flush();

		self::assertNull($db->fetchRow('SELECT id FROM profiles WHERE id = 5'));
		self::assertSame(['label' => 'New'], $db->fetchRow('SELECT label FROM profiles WHERE user_id = 1'));
	}

	private function harness(): SqliteMemoryHarness
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, title TEXT)');
		$db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT)');
		$db->exec('CREATE TABLE user_tag (user_id INTEGER, tag_id INTEGER, PRIMARY KEY (user_id, tag_id))');
		$db->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER UNIQUE, label TEXT)');

		return $db;
	}

	private function registry(): Registry
	{
		$registry = new Registry();
		$registry->collection('posts')->table('posts')->primaryKey('id')->field('id', 'int')->autoIncrement(true)->end()->field('user_id', 'int')->end()->field('title', 'string')->end();
		$registry->collection('tags')->table('tags')->primaryKey('id')->field('id', 'int')->autoIncrement(true)->end()->field('label', 'string')->end();
		$registry->collection('user_tag')->table('user_tag')->field('user_id', 'int')->end()->field('tag_id', 'int')->end();
		$registry->collection('profiles')->table('profiles')->primaryKey('id')->field('id', 'int')->autoIncrement(true)->end()->field('user_id', 'int')->end()->field('label', 'string')->end();
		$users = $registry->collection('users')->table('users')->primaryKey('id')->field('id', 'int')->autoIncrement(true)->end()->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->exclusive(true);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->exclusive(true);
		$m2m = $users->relation('tags', M2MRelation::class)->collection('tags')->innerKey('id')->outerKey('id')->through('user_tag')->innerKey('user_id')->outerKey('tag_id')->end();
		self::assertInstanceOf(M2MRelation::class, $m2m);

		return $registry;
	}
}
