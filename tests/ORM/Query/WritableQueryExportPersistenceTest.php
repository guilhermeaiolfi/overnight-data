<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Query;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Record\RelationCoverage;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class WritableQueryExportPersistenceTest extends TestCase
{
	public function testWritableScalarEditFlushesUpdate(): void
	{
		[$db, $session, $users] = $this->fixture();
		$user = $session->query($users)->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $user);

		$user->name = 'Ada Lovelace';
		self::assertTrue($session->flush());

		self::assertSame(['name' => 'Ada Lovelace'], $db->fetchRow('SELECT name FROM users WHERE id = 1'));
		self::assertSame(['name' => 'Grace'], $db->fetchRow('SELECT name FROM users WHERE id = 2'));
	}

	public function testUntouchedWritableRefetchPreservesPendingEdit(): void
	{
		[$db, $session, $users] = $this->fixture();
		$query = $session->query($users)->to(stdClass::class)->writable($session);
		$first = $query->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $first);
		$first->name = 'Ada Lovelace';

		$second = $query->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $second);
		self::assertSame('Ada', $second->name);
		self::assertTrue($session->flush());

		self::assertSame(['name' => 'Ada Lovelace'], $db->fetchRow('SELECT name FROM users WHERE id = 1'));
		self::assertSame('Ada Lovelace', $second->name);
	}

	public function testWritableRelatedObjectScalarEditFlushesUpdate(): void
	{
		[$db, $session, $users] = $this->fixture();
		$query = $session->query($users);
		$query->posts->select('id', 'title')->where($query->posts->id->eq(10));
		$user = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $user);
		self::assertCount(1, $user->posts);

		$user->posts[0]->title = 'Updated';
		self::assertTrue($session->flush());
		self::assertSame(['title' => 'Updated', 'user_id' => 1], $db->fetchRow('SELECT title, user_id FROM posts WHERE id = 10'));
		self::assertSame(['title' => 'Second'], $db->fetchRow('SELECT title FROM posts WHERE id = 11'));
	}

	public function testWritableRelationAddFlushesInsertWithForeignKeyPropagation(): void
	{
		[$db, $session, $users, $posts] = $this->fixture();
		$query = $session->query($users);
		$query->posts->select('title');
		$user = $query->to(stdClass::class)->writable($session)->fetchOne(2);
		self::assertInstanceOf(stdClass::class, $user);
		self::assertSame([], $user->posts);
		self::assertSame(RelationCoverage::Full, $session->representations->getRepresentation($user)?->getRelation('posts')->getCoverage());

		$post = $session->create((object) ['title' => 'New post'], $posts);
		$session->relation($user, 'posts')->attach($post);
		self::assertTrue($session->flush());

		self::assertSame([['title' => 'New post', 'user_id' => 2]], $db->sql->fetchAll('SELECT title, user_id FROM posts WHERE user_id = 2'));
	}

	public function testFullRelationLoadPersistsExplicitReplace(): void
	{
		[$db, $session, $users] = $this->fixture();
		$query = $session->query($users);
		$query->posts->select('id', 'title');
		$user = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $user);
		self::assertCount(2, $user->posts);
		self::assertSame(RelationCoverage::Full, $session->representations->getRepresentation($user)?->getRelation('posts')->getCoverage());

		$session->relation($user, 'posts')->replace([10]);
		self::assertTrue($session->flush());
		self::assertSame([['id' => 10]], $db->sql->fetchAll('SELECT id FROM posts WHERE user_id = 1'));
		self::assertSame(['user_id' => null], $db->fetchRow('SELECT user_id FROM posts WHERE id = 11'));
	}

	public function testPartialRelationEditsKeepUnseenRowsLinked(): void
	{
		[$db, $session, $users] = $this->fixture();
		$query = $session->query($users);
		$query->posts->select('id', 'title')->where($query->posts->title->eq('First'));
		$user = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $user);
		self::assertCount(1, $user->posts);
		self::assertSame(RelationCoverage::Partial, $session->representations->getRepresentation($user)?->getRelation('posts')->getCoverage());

		$user->posts = [];
		self::assertTrue($session->flush());
		self::assertSame([['id' => 11]], $db->sql->fetchAll('SELECT id FROM posts WHERE user_id = 1'));
		self::assertSame(['user_id' => null], $db->fetchRow('SELECT user_id FROM posts WHERE id = 10'));
	}

	public function testRefetchUpgradesRelationBaselinesWithoutClobberingPendingEdits(): void
	{
		[$db, $session, $users, $posts] = $this->fixture();
		$partialQuery = $session->query($users);
		$partialQuery->posts->select('id', 'title')->where($partialQuery->posts->title->eq('First'));
		$partialQuery->profile->separate()->select('id', 'label')->where($partialQuery->profile->label->eq('Missing'));
		$partial = $partialQuery->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $partial);
		self::assertCount(1, $partial->posts);
		self::assertNull($partial->profile);

		$session->relation($partial, 'posts')->attach($session->create(['title' => 'Pending'], $posts));
		$session->relation($partial, 'profile')->set(99);

		$fullQuery = $session->query($users);
		$fullQuery->posts->select('id', 'title', 'user_id');
		$fullQuery->profile->select('id', 'label', 'user_id');
		$full = $fullQuery->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $full);
		self::assertCount(2, $full->posts);
		self::assertSame(5, $full->profile->id);
		self::assertSame(RelationCoverage::Full, $session->representations->getRepresentation($full)?->getRelation('posts')->getCoverage());

		self::assertTrue($session->flush());
		self::assertSame(['user_id' => 1], $db->fetchRow("SELECT user_id FROM posts WHERE title = 'Pending'"));
		self::assertSame(['id' => 99], $db->fetchRow('SELECT id FROM profiles WHERE user_id = 1'));
	}

	public function testFilteredHasOneReturningNullDoesNotClearUnseenTarget(): void
	{
		[$db, $session, $users] = $this->fixture();
		$query = $session->query($users);
		$query->profile->separate()->select('id', 'label')->where($query->profile->label->eq('Missing'));
		$user = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $user);
		self::assertNull($user->profile);
		$baseline = $session->representations->getRepresentation($user)?->getRelationBaselines()['profile'];
		self::assertNotNull($baseline);
		self::assertNotSame(RelationCoverage::Full, $baseline['coverage']);
		self::assertSame([], $baseline['members']);
		self::assertTrue($session->flush());
		self::assertSame(['id' => 5], $db->fetchRow('SELECT id FROM profiles WHERE user_id = 1'));
	}

	/** @return array{SqliteMemoryHarness, Session, CollectionInterface, CollectionInterface} */
	private function fixture(): array
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER)');
		$db->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, label TEXT, user_id INTEGER UNIQUE)');
		$db->exec("INSERT INTO users VALUES (1, 'Ada'), (2, 'Grace')");
		$db->exec("INSERT INTO posts VALUES (10, 'First', 1), (11, 'Second', 1)");
		$db->exec("INSERT INTO profiles VALUES (5, 'Private', 1), (99, 'New', NULL)");

		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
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
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		return [$db, $db->database->session($registry), $users, $registry->getCollection('posts')];
	}
}
