<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class WriteScopeDiscoveryTest extends TestCase
{
	public function testWriteScopePlanningCoversNestedTargetsAndJunctionMembershipInRealSqliteFlush(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1)');
		$db->sql('CREATE TABLE post_tags (post_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, active INTEGER NOT NULL DEFAULT 1, PRIMARY KEY (post_id, tag_id))');

		$definitions = new Definitions();
		$definitions->collection('posts')->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('active', 'int')->default(1)->end()
			->relation('tags', M2MRelation::class)->collection('tags')
				->innerKey('id')->outerKey('id')
				->through('post_tags')->innerKey('post_id')->outerKey('tag_id')->end()->end();
		$definitions->collection('tags')->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->field('active', 'int')->default(1)->end();
		$definitions->collection('post_tags')->policy(AllowAllPolicy::class)
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->field('active', 'int')->default(1)->end();

		$registry = $definitions->build();
		$scopes = ScopeSet::empty();
		foreach (['posts', 'tags', 'post_tags'] as $name) {
			$scopes = $scopes->with($registry->getCollection($name), new Scope(
				'active',
				static fn (FieldSourceInterface $source) => $source->field('active')->eq(1),
			));
		}
		$runtime = DataRuntime::fromDatabase($db)->withScopes($scopes)->forUser(null);
		$session = $runtime->session($registry);
		$session->create(['title' => 'Tagged', 'tags' => [['name' => 'PHP']]], $registry->getCollection('posts'));
		$session->flush();

		self::assertSame([['title' => 'Tagged']], $db->fetchAll('SELECT title FROM posts'));
		self::assertSame([['name' => 'PHP']], $db->fetchAll('SELECT name FROM tags'));
		self::assertSame([['post_id' => 1, 'tag_id' => 1, 'active' => 1]], $db->fetchAll('SELECT * FROM post_tags'));

		$denied = $runtime->session($registry);
		$denied->create(['title' => 'Denied', 'tags' => [['name' => 'Hidden', 'active' => 0]]], $registry->getCollection('posts'));

		try {
			$denied->flush();
			self::fail('A nested insert must satisfy the target scope.');
		} catch (AccessDeniedException $error) {
			self::assertTrue($error->isGuest());
		}
		self::assertSame([['title' => 'Tagged']], $db->fetchAll('SELECT title FROM posts'));
		self::assertSame([['name' => 'PHP']], $db->fetchAll('SELECT name FROM tags'));
		self::assertSame([['post_id' => 1, 'tag_id' => 1, 'active' => 1]], $db->fetchAll('SELECT * FROM post_tags'));

		// Now verify that detaching an inactive junction row through Session::flush()
		// enforces post_tags' planned scope (WHERE active = 1), leaving inactive junction row untouched!
		$db->sql('INSERT INTO tags (id, name, active) VALUES (2, \'ArchivedLink\', 1)');
		$db->sql('INSERT INTO post_tags (post_id, tag_id, active) VALUES (1, 2, 0)');

		$posts = $registry->getCollection('posts');
		$tags = $registry->getCollection('tags');
		$postTags = $registry->getCollection('post_tags');
		self::assertInstanceOf(CollectionInterface::class, $posts);
		self::assertInstanceOf(CollectionInterface::class, $tags);
		self::assertInstanceOf(CollectionInterface::class, $postTags);

		$session = $runtime->session($registry);
		$postRep = $session->identify($posts, 1);
		$tagRep = $session->identify($tags, 2);
		$session->relation($postRep, 'tags')->detach($tagRep);

		$applied = null;
		$session->forCollection($postTags)->on(ReportHook::Committed, static function (array $outcomes) use (&$applied): void {
			self::assertCount(1, $outcomes);
			$applied = $outcomes[0]->applied();
		});
		self::assertTrue($session->flush());
		self::assertFalse($applied);

		self::assertSame(1, $db->fetchOne('SELECT COUNT(*) AS total FROM post_tags WHERE post_id = 1 AND tag_id = 2 AND active = 0')['total'] ?? null);

		$session = $runtime->session($registry);
		$session->create(['title' => 'Second', 'tags' => [['name' => 'A']]], $posts);
		$session->create(['title' => 'Third', 'tags' => [['name' => 'B']]], $posts);
		$session->flush();
		self::assertSame(
			[['title' => 'Tagged', 'name' => 'PHP'], ['title' => 'Second', 'name' => 'A'], ['title' => 'Third', 'name' => 'B']],
			$db->fetchAll('SELECT p.title, t.name FROM post_tags j JOIN posts p ON p.id = j.post_id JOIN tags t ON t.id = j.tag_id WHERE j.active = 1 ORDER BY p.id'),
		);
	}

	public function testCompanionDeleteAddedByBeforeFlushCannotBypassItsScope(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT)');
		$db->sql('CREATE TABLE attachments (id INTEGER PRIMARY KEY, active INTEGER)');
		$db->sql('INSERT INTO attachments VALUES (1, 0)');
		$definitions = new Definitions();
		$definitions->collection('posts')->policy(AllowAllPolicy::class)
			->primaryKey('id')->field('id', 'int')->autoIncrement(true)->end()->field('title', 'string');
		$definitions->collection('attachments')
			->primaryKey('id')->field('id', 'int')->end()->field('active', 'int');
		$registry = $definitions->build();

		try {
			$attachments = $registry->getCollection('attachments');
			$scopes = ScopeSet::empty()->with($attachments, new Scope('active', static fn (FieldSourceInterface $source) => $source->field('active')->eq(1)));
			$session = DataRuntime::fromDatabase($db)->withScopes($scopes)->session($registry);
			$session->on(FlushHook::Before, static function () use ($session, $attachments): void {
				$session->delete($session->identify($attachments, 1));
			});
			$session->create(['title' => 'New'], $registry->getCollection('posts'));
			$session->flush();
			self::fail('The inactive attachment must be protected even with policy checks disabled.');
		} catch (UnexpectedValueException $error) {
			self::assertSame("delete command on 'attachments' violated ExpectedAffectedRows (exactly): got 0.", $error->getMessage());
		}
		self::assertSame(1, $db->fetchOne('SELECT COUNT(*) AS total FROM attachments')['total'] ?? null);
		self::assertSame(0, $db->fetchOne('SELECT COUNT(*) AS total FROM posts')['total'] ?? null);
	}

	public function testTwoIndependentUpdatesEachApplyRootScopes(): void
	{
		$db = Database::sqliteMemory();
		$db->sql("CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, status TEXT NOT NULL)");
		$db->sql("INSERT INTO items (id, title, status) VALUES (1, 'RootDraft', 'draft'), (2, 'ChildDraft', 'draft'), (3, 'ChildPub', 'published')");

		$definitions = new Definitions();
		$definitions->collection('items')
			->policy(AllowAllPolicy::class)

			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('status', 'string')->end();

		$registry = $definitions->build();
		$items = $registry->getCollection('items');
		self::assertInstanceOf(CollectionInterface::class, $items);

		$nested = ScopeSet::empty()->with($items, new Scope('visibility', static fn (FieldSourceInterface $source) => $source->field('status')->eq('published')));
		$root = ScopeSet::empty()->with($items, new Scope('visibility', static fn (FieldSourceInterface $source) => $source->field('status')->eq('draft')));
		$scopes = (new ScopeContext($nested))->withRootScopes($items, $root);
		$session = DataRuntime::fromDatabase($db)->withScopeContext($scopes)->forUser(null)->session($registry);
		$rootObj = (object) ['title' => 'RootUpdated'];
		$childObj = (object) ['title' => 'ChildUpdated'];
		$schema = new RepresentationSchema($items);
		$schema->addField(new RepresentationFieldSchema('id', $items, 'id'));
		$schema->addField(new RepresentationFieldSchema('title', $items, 'title'));
		$session->update($rootObj, $schema)->identity($items->getKey(1));
		$session->update($childObj, $schema)->identity($items->getKey(2));
		$session->on(ReportHook::Committed, static function (array $outcomes): void {
			self::assertCount(2, $outcomes);
		});
		self::assertTrue($session->flush());

		self::assertSame('RootUpdated', $db->fetchOne('SELECT title FROM items WHERE id = 1')['title'] ?? null);
		self::assertSame('ChildUpdated', $db->fetchOne('SELECT title FROM items WHERE id = 2')['title'] ?? null);
	}
}
