<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Query;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Query\Relation\Loader\BelongsToLoader;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

final class WritableNestedFlatRelatedFieldExportTest extends TestCase
{
	public function testFlatRelatedCreationRequiresADirectPathWhileNestedUpdatesAcceptAKey(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$authors = $registry->getCollection('authors');
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, userId INTEGER, authorId INTEGER, title TEXT)');
		$db->exec('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT)');
		$db->exec("INSERT INTO users VALUES (1, 'Ada')");
		$db->exec("INSERT INTO posts VALUES (10, 1, NULL, 'Hello')");
		$nested = new RepresentationSchema($users);
		$nested->addField(new RepresentationFieldSchema('id', $users, 'id'));
		$nested->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$nested->addField(new RepresentationFieldSchema('authorName', $authors, 'name', sourcePath: ['posts', 'author']));
		$session = $db->database->session($registry);
		$session->update(['id' => 1, 'name' => 'Changed', 'authorName' => 'Orphan'], $nested)->create('posts.author');

		try {
			$session->flush();
			self::fail('Flush accepted a creation without a direct relation to the owner.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('posts.author', $error->getMessage());
		}
		self::assertSame([], $db->sql->fetchAll('SELECT * FROM authors'));
		self::assertSame(['name' => 'Ada'], $db->fetchRow('SELECT name FROM users WHERE id = 1'));
		self::assertSame(['authorId' => null], $db->fetchRow('SELECT authorId FROM posts WHERE id = 10'));

		$direct = new RepresentationSchema($posts);
		$direct->addField(new RepresentationFieldSchema('id', $posts, 'id'));
		$direct->addField(new RepresentationFieldSchema('authorName', $authors, 'name', sourcePath: ['author']));
		$session = $db->database->session($registry);
		$session->update(['id' => 10, 'authorName' => 'Ana'], $direct)->create('author');
		self::assertTrue($session->flush());
		$link = $db->fetchRow('SELECT authorId FROM posts WHERE id = 10');
		self::assertNotNull($link);
		self::assertIsInt($link['authorId']);
		$session->update(['id' => 1, 'authorName' => 'Grace'], $nested)->update('posts.author', $link['authorId']);
		self::assertTrue($session->flush());
		self::assertSame([['name' => 'Grace']], $db->sql->fetchAll('SELECT name FROM authors'));
	}

	public function testWritableNestedFlatAuthorNameFlushesUpdateToAuthors(): void
	{
		$registry = $this->makeRegistry();
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, userId INTEGER, authorId INTEGER, title TEXT)');
		$db->exec('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT)');
		$db->exec("INSERT INTO users VALUES (1, 'Ada')");
		$db->exec("INSERT INTO posts VALUES (10, 1, 7, 'Hello')");
		$db->exec("INSERT INTO authors VALUES (7, 'Ana'), (8, 'Other')");
		$session = $db->database->session($registry);
		$query = $session->query($registry->getCollection('users'));

		$query->select($query->id, $query->name);
		$query->posts
			->select(
				$query->posts->id,
				$query->posts->author->name->as('authorName'),
			)
			->separate();

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();

		self::assertInstanceOf(stdClass::class, $user);
		self::assertCount(1, $user->posts);
		$post = $user->posts[0];
		self::assertInstanceOf(stdClass::class, $post);
		self::assertSame(10, $post->id);
		self::assertSame('Ana', $post->authorName);
		self::assertFalse(property_exists($user, 'author.id'));
		self::assertFalse(property_exists($post, 'author.id'));
		self::assertFalse(property_exists($post, 'author'));

		$post->authorName = 'Grace';
		self::assertTrue($session->flush());
		self::assertSame([['id' => 7, 'name' => 'Grace'], ['id' => 8, 'name' => 'Other']], $db->sql->fetchAll('SELECT id, name FROM authors ORDER BY id'));
		self::assertSame(['title' => 'Hello', 'authorId' => 7], $db->fetchRow('SELECT title, authorId FROM posts WHERE id = 10'));
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();

		$authors = $definitions->collection('authors');
		$authors->field('id', 'int');
		$authors->field('name', 'string');
		$authors->primaryKey('id');

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->field('userId', 'int');
		$posts->field('authorId', 'int');
		$posts->field('title', 'string');
		$posts->primaryKey('id');
		$posts->belongsTo('author', 'authors')
			->innerKey('authorId')
			->outerKey('id')
			->metadata('query.loader', BelongsToLoader::class)
			->end();

		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->primaryKey('id');
		$users->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('userId')
			->metadata('query.loader', HasManyLoader::class)
			->end();
		$registry = $definitions->build();

		return $registry;
	}
}
