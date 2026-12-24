<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\Definition\Definitions;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class HasManyPlannerTest extends TestCase
{
	#[TestWith([false])]
	#[TestWith([true])]
	public function testUnloadedDetachOnlyAffectsChildrenOfTheIdentifiedOwner(bool $exclusive): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER)');
		$harness->exec('INSERT INTO users VALUES (10), (99)');
		$harness->exec('INSERT INTO posts VALUES (1, 10), (2, 99)');

		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(! $exclusive)->exclusive($exclusive);
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int');
		$registry = $definitions->build();
		$session = $harness->database->session($registry);
		$relation = $session->relation($session->identify($registry->getCollection('users'), 10), 'posts');

		$relation->detach(1, 2);
		self::assertTrue($session->flush());
		self::assertSame($exclusive ? null : ['user_id' => null], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 1'));
		self::assertSame(['user_id' => 99], $harness->fetchRow('SELECT user_id FROM posts WHERE id = 2'));
	}

	public function testAddingToAPartialCompositeRelationKeepsUnseenChildrenLinked(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (tenant INTEGER, id INTEGER, PRIMARY KEY (tenant, id))');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, tenant_ref INTEGER, user_ref INTEGER, title TEXT)');
		$harness->exec('INSERT INTO users VALUES (7, 10), (8, 10)');
		$harness->exec("INSERT INTO posts VALUES (1, 7, 10, 'Visible'), (2, 7, 10, 'Unseen'), (3, 8, 10, 'Other tenant')");
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('tenant', 'id')
			->field('tenant', 'int')->end()->field('id', 'int')->end()
			->hasMany('posts', 'posts')->innerKey(['tenant', 'id'])->outerKey(['tenant_ref', 'user_ref'])->nullable(true);
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_ref', 'int')->end()->field('user_ref', 'int')->end()->field('title', 'string');
		$registry = $definitions->build();
		$session = $harness->database->session($registry);
		$query = $session->query($registry->getCollection('users'));
		$query->posts->select('id', 'title')->where($query->posts->title->eq('Visible'));
		$owner = $query->to(stdClass::class)->writable($session)->fetchOne(['tenant' => 7, 'id' => 10]);
		self::assertInstanceOf(stdClass::class, $owner);
		self::assertSame([1], array_column($owner->posts, 'id'));

		$owner->posts[] = (object) ['title' => 'New'];
		self::assertTrue($session->flush());
		self::assertSame([
			['id' => 1, 'tenant_ref' => 7, 'user_ref' => 10, 'title' => 'Visible'],
			['id' => 2, 'tenant_ref' => 7, 'user_ref' => 10, 'title' => 'Unseen'],
			['id' => 3, 'tenant_ref' => 8, 'user_ref' => 10, 'title' => 'Other tenant'],
			['id' => 4, 'tenant_ref' => 7, 'user_ref' => 10, 'title' => 'New'],
		], $harness->sql->fetchAll('SELECT id, tenant_ref, user_ref, title FROM posts ORDER BY id'));
	}

	public function testSqliteNonPkDetachChecksCurrentOwnershipBeforeUpdatingOwner(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, code TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, author_code TEXT)');
		$harness->exec("INSERT INTO users VALUES (10, 'alice'), (99, 'bob')");
		$harness->exec("INSERT INTO posts VALUES (1, 'alice'), (2, 'bob')");

		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_code', 'string')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$users->hasMany('posts', 'posts')
			->innerKey('code')
			->outerKey('author_code')
			->nullable(true);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$session = $harness->database->session($registry);
		$owner = $session->identify($users, 10);
		$session->load($users, ['id' => 10, 'code' => 'alice']);
		$session->relation($owner, 'posts')->detach(1);
		$session->update(['id' => 10, 'code' => 'alice-new'], $users);
		self::assertTrue($session->flush());
		self::assertSame(['author_code' => null], $harness->fetchRow('SELECT author_code FROM posts WHERE id = 1'));
		self::assertSame(['code' => 'alice-new'], $harness->fetchRow('SELECT code FROM users WHERE id = 10'));

		$session->relation($owner, 'posts')->detach(2);
		self::assertTrue($session->flush());
		self::assertSame(['author_code' => 'bob'], $harness->fetchRow('SELECT author_code FROM posts WHERE id = 2'));
		self::assertSame(['code' => 'alice-new'], $harness->fetchRow('SELECT code FROM users WHERE id = 10'));
	}

	public function testNonPrimaryKeyDetachCannotUnlinkAnotherOwnersChildWithAStaleOwnerKey(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY, code TEXT UNIQUE, parent_code TEXT)');
		$harness->exec("INSERT INTO categories VALUES (1, 'original', NULL), (2, 'child', NULL), (3, 'foreign', NULL)");
		$definitions = new Definitions();
		$definitions->collection('categories')->primaryKey('id')->field('id', 'int')->end()
			->field('code', 'string')->end()->field('parent_code', 'string')->end()
			->hasMany('children', 'categories')->innerKey('code')->outerKey('parent_code')->nullable(true);
		$registry = $definitions->build();
		$categories = $registry->getCollection('categories');
		$session = $harness->database->session($registry);
		$owner = $session->load($categories, ['id' => 1, 'code' => 'original', 'parent_code' => null]);

		$harness->exec("UPDATE categories SET code = 'moved' WHERE id = 1");
		$harness->exec("UPDATE categories SET code = 'original' WHERE id = 3");
		$harness->exec("UPDATE categories SET parent_code = 'original' WHERE id = 2");

		$session->relation($owner, 'children')->detach(2);

		try {
			$session->flush();
		} finally {
			self::assertSame(['parent_code' => 'original'], $harness->fetchRow('SELECT parent_code FROM categories WHERE id = 2'));
		}
	}

	public function testUnloadedSelfTableNonPrimaryKeyDetachUnlinksTheChild(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY, code TEXT, parent_code TEXT)');
		$harness->exec("INSERT INTO categories VALUES (1, 'root', NULL), (2, 'child', 'root')");

		$definitions = new Definitions();
		$categories = $definitions->collection('categories')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end()
			->field('parent_code', 'string')->end();
		$categories->hasMany('children', 'categories')
			->innerKey('code')
			->outerKey('parent_code')
			->nullable(true);
		$registry = $definitions->build();
		$categories = $registry->getCollection('categories');

		$session = $harness->database->session($registry);
		$session->relation($session->identify($categories, 1), 'children')->detach(2);
		self::assertTrue($session->flush());
		self::assertSame(['parent_code' => null], $harness->fetchRow('SELECT parent_code FROM categories WHERE id = 2'));
	}
}
