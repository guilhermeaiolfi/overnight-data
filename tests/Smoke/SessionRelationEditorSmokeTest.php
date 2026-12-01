<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Session;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class SessionRelationEditorSmokeTest extends TestCase
{
	public function testHasManyAndM2MEditorOperationsPersistInSqlite(): void
	{
		$db = $this->harness();
		$registry = $this->registry();
		$db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$db->exec("INSERT INTO posts (id, user_id, title) VALUES (10, 1, 'Keep'), (11, 1, 'Drop'), (12, NULL, 'Adopt')");
		$db->exec("INSERT INTO tags (id, label) VALUES (3, 'old'), (4, 'new')");
		$db->exec('INSERT INTO user_tag (user_id, tag_id) VALUES (1, 3)');
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$tags = $registry->getCollection('tags');
		$session = new Session($db->commandExecutor);

		$q = $db->database->query($users);
		$q->posts->select('id', 'title');
		$user = $q->select($q->id, $q->name)->where(x()->eq($q->id, 1))->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);

		$session->relation($user, 'posts')->replace([
			$user->posts[0],
			$session->identify($posts, ['id' => 12]),
		]);
		$tagsEditor = $session->relation($user, 'tags');
		$tagsEditor->detach($session->identify($tags, ['id' => 3]));
		$tagsEditor->attach($session->identify($tags, ['id' => 4]));
		$session->flush();

		self::assertSame(['user_id' => 1], $db->fetchRow('SELECT user_id FROM posts WHERE id = 10'));
		self::assertNull($db->fetchRow('SELECT id FROM posts WHERE id = 11'));
		self::assertSame(['user_id' => 1], $db->fetchRow('SELECT user_id FROM posts WHERE id = 12'));
		self::assertNull($db->fetchRow('SELECT * FROM user_tag WHERE user_id = 1 AND tag_id = 3'));
		self::assertSame(['tag_id' => 4], $db->fetchRow('SELECT tag_id FROM user_tag WHERE user_id = 1 AND tag_id = 4'));
	}

	public function testHasOneAndBelongsToEditorOperationsPersistInSqlite(): void
	{
		$db = $this->harness();
		$registry = $this->registry();
		$db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
		$db->exec("INSERT INTO profiles (id, user_id, label) VALUES (5, 1, 'Old')");
		$db->exec("INSERT INTO posts (id, user_id, title) VALUES (10, 1, 'Post')");
		$users = $registry->getCollection('users');
		$profiles = $registry->getCollection('profiles');
		$posts = $registry->getCollection('posts');
		$session = new Session($db->commandExecutor);

		$pq = new SelectQuery($profiles);
		$newProfile = (object) ['label' => 'New'];
		$session->create($newProfile, $pq->select($pq->label)->projection());
		$session->sync($newProfile);

		$uq = $db->database->query($users);
		$uq->profile->select('id', 'label');
		$user = $uq->select($uq->id, $uq->name)->where(x()->eq($uq->id, 1))->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);

		$session->relation($user, 'profile')->set($newProfile);
		$post = $session->identify($posts, ['id' => 10]);
		$user2 = $session->identify($users, ['id' => 2]);
		$session->relation($post, 'author')->set($user2);
		$session->flush();

		self::assertNull($db->fetchRow('SELECT id FROM profiles WHERE id = 5'));
		self::assertSame(['label' => 'New'], $db->fetchRow('SELECT label FROM profiles WHERE user_id = 1'));
		self::assertSame(['user_id' => 2], $db->fetchRow('SELECT user_id FROM posts WHERE id = 10'));

		$session->relation($user, 'profile')->clear();
		$session->flush();

		self::assertNull($db->fetchRow('SELECT id FROM profiles WHERE user_id = 1'));
	}

	public function testPreFlushRelationDiffAndSessionEffectsMatchSqliteFlushOutcomes(): void
	{
		$db = $this->harness();
		$registry = $this->registry();
		$db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$db->exec("INSERT INTO posts (id, user_id, title) VALUES (10, 1, 'Drop')");
		$db->exec("INSERT INTO tags (id, label) VALUES (4, 'Tag')");
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$tags = $registry->getCollection('tags');
		$session = new Session($db->commandExecutor);

		$q = $db->database->query($users);
		$q->posts->select('id', 'title');
		$user = $q->select($q->id, $q->name)->where(x()->eq($q->id, 1))->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);

		$pq = new SelectQuery($posts);
		$newPost = (object) ['title' => 'New'];
		$session->create($newPost, $pq->select($pq->title)->projection());
		$session->sync($newPost);
		$tag = $session->identify($tags, ['id' => 4]);

		$postsDiff = $session->relation($user, 'posts')->replace([$newPost]);
		$tagsDiff = $session->relation($user, 'tags')->attach($tag);
		$effects = $session->relationEffects();

		$newPostRecord = $session->getRepresentations()->get($newPost)?->requireRootRecord();
		$oldPostRecord = $session->getRepresentations()->get($user->posts[0])?->requireRootRecord();
		self::assertSame([$newPostRecord], $postsDiff->createdTargets);
		self::assertSame([$oldPostRecord], $postsDiff->deletedTargets);
		self::assertSame([['user_id' => 1, 'tag_id' => 4]], $tagsDiff->throughInserts);
		self::assertSame($effects->createdRecords, $postsDiff->createdTargets);
		self::assertSame($effects->deletedRecords, $postsDiff->deletedTargets);
		self::assertSame($effects->throughInserts, $tagsDiff->throughInserts);

		$session->flush();

		self::assertNull($db->fetchRow('SELECT id FROM posts WHERE id = 10'));
		self::assertSame(['user_id' => 1], $db->fetchRow("SELECT user_id FROM posts WHERE title = 'New'"));
		self::assertSame(['tag_id' => 4], $db->fetchRow('SELECT tag_id FROM user_tag WHERE user_id = 1 AND tag_id = 4'));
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
		$posts = $registry->collection('posts')->table('posts')->primaryKey('id')->field('id', 'int')->autoIncrement(true)->end()->field('user_id', 'int')->end()->field('title', 'string')->end();
		$posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->nullable(true);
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
