<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Database\Database;
use ON\Database\Exception\QueryExecutionException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class RelationWriteOrderTest extends TestCase
{
	public function testScalarEditAndRelationAttachPublishTogether(): void
	{
		[$database, $session, $users, $posts] = $this->fixture();
		$post = $session->query($posts)->to(stdClass::class)->writable($session)->fetchOne(5);
		self::assertInstanceOf(stdClass::class, $post);
		$post->title = 'New';
		$session->relation($session->identify($users, 1), 'posts')->attach($post);
		$writes = [];
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$writes): void {
			$writes[] = count($outcomes);
		});

		self::assertTrue($session->flush());
		self::assertSame(['id' => 5, 'user_id' => 1, 'title' => 'New'], $database->fetchOne('SELECT * FROM posts WHERE id = 5'));
		self::assertSame(1, $post->user_id);
		self::assertTrue($session->flush());
		self::assertSame([1], $writes);
	}

	public function testRelationAttachSuppliesForeignKeyForNewRecord(): void
	{
		[$database, $session, $users, $posts] = $this->fixture();
		$draft = $session->create(['title' => 'Draft', 'user_id' => null], $posts);
		$session->relation($session->identify($users, 1), 'posts')->attach($draft);

		self::assertTrue($session->flush());
		self::assertSame(['id' => 6, 'user_id' => 1, 'title' => 'Draft'], $database->fetchOne('SELECT * FROM posts WHERE id = 6'));
		self::assertSame(6, $draft->getKey()->getValue());
	}

	public function testConflictingScalarAndRelationForeignKeysDoNotWrite(): void
	{
		[$database, $session, $users, $posts] = $this->fixture();
		$post = $session->query($posts)->to(stdClass::class)->writable($session)->fetchOne(5);
		self::assertInstanceOf(stdClass::class, $post);
		$post->title = 'Conflict';
		$post->user_id = 2;
		$session->relation($session->identify($users, 1), 'posts')->attach($post);

		try {
			$session->flush();
			self::fail('Expected conflicting foreign-key contributions to fail.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString('user_id', $failure->getMessage());
		}

		self::assertSame(['id' => 5, 'user_id' => null, 'title' => 'Old'], $database->fetchOne('SELECT * FROM posts WHERE id = 5'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testSelfReferenceUsesTheGeneratedKeyOfTheSameUpdate(bool $databaseGenerated): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE nodes (id INTEGER PRIMARY KEY, label TEXT, code INTEGER UNIQUE, parent_code INTEGER)');
		$db->sql("INSERT INTO nodes VALUES (1, 'before', 10, NULL)");
		$definitions = new Definitions();
		$nodes = $definitions->collection('nodes')->primaryKey('id');
		$nodes->field('id', 'int');
		$nodes->field('label', 'string');
		$nodes->field('code', 'int')->generator($databaseGenerated ? DatabaseGenerator::class : NextNodeCode::class, null, When::UPDATE);
		$nodes->field('parent_code', 'int')->nullable(true);
		$nodes->belongsTo('parent', 'nodes')->innerKey('parent_code')->outerKey('code')->nullable(true);
		$registry = $definitions->build();
		$session = new Session($db, $registry);
		$node = $session->query($registry->getCollection('nodes'))->to(stdClass::class)->writable($session)->fetchOne(1);
		$node->label = 'after';
		$session->relation($node, 'parent')->set($node);
		if ($databaseGenerated) {
			$db->sql('CREATE TRIGGER bump AFTER UPDATE ON nodes BEGIN UPDATE nodes SET code = OLD.code + 1 WHERE id = NEW.id; END');

			try {
				$session->flush();
				self::fail('A database-generated self-reference cannot be assigned before readback.');
			} catch (RuntimeException $error) {
				self::assertStringContainsString('database-generated', $error->getMessage());
			}
			self::assertSame('before', $db->fetchOne('SELECT label FROM nodes')['label']);

			return;
		}
		self::assertTrue($session->flush());
		self::assertSame(['code' => 11, 'parent_code' => 11], $db->fetchOne('SELECT code, parent_code FROM nodes'));
	}

	public function testSelfReferencingNodeCodeUpdateSetsParentToSelfInOneFlush(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('PRAGMA foreign_keys = ON');
		self::assertSame(1, $db->fetchOne('PRAGMA foreign_keys')['foreign_keys']);
		$db->sql('CREATE TABLE nodes (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE, parent_code TEXT REFERENCES nodes(code))');
		$db->sql("INSERT INTO nodes (id, code, parent_code) VALUES (1, 'old', NULL)");

		$definitions = new Definitions();
		$nodes = $definitions->collection('nodes')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end()
			->field('parent_code', 'string')->nullable(true)->end();
		$nodes->belongsTo('parent', 'nodes')->innerKey('parent_code')->outerKey('code')->nullable(true);
		$registry = $definitions->build();
		$nodes = $registry->getCollection('nodes');

		$session = new Session($db, $registry);
		$node = $session->query($nodes)->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $node);
		$node->code = 'new';
		$session->relation($node, 'parent')->set($node);
		$writes = [];
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$writes): void {
			$writes[] = count($outcomes);
		});
		$db->sql("CREATE TRIGGER reject_node AFTER UPDATE ON nodes BEGIN SELECT RAISE(ABORT, 'retry node'); END");

		try {
			$session->flush();
			self::fail('Expected the first write to abort.');
		} catch (QueryExecutionException $failure) {
			self::assertStringContainsString('retry node', $failure->getMessage());
		}
		self::assertSame([], $writes);
		self::assertNull($node->parent_code);
		self::assertSame(['id' => 1, 'code' => 'old', 'parent_code' => null], $db->fetchOne('SELECT * FROM nodes WHERE id = 1'));

		$db->sql('DROP TRIGGER reject_node');
		self::assertTrue($session->flush());
		self::assertSame([1], $writes);
		self::assertSame('new', $node->parent_code);

		self::assertSame(['id' => 1, 'code' => 'new', 'parent_code' => 'new'], $db->fetchOne('SELECT * FROM nodes WHERE id = 1'));
	}

	public function testMutableJoinKeyOrdersDetachBeforeUpdateAndAttachAfterUpdate(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('PRAGMA foreign_keys = ON');
		$db->sql('CREATE TABLE people (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY, person_code TEXT REFERENCES people(code) ON UPDATE CASCADE)');
		$db->sql('CREATE TABLE person_tag (person_code TEXT NOT NULL REFERENCES people(code) ON UPDATE CASCADE, tag_id INTEGER NOT NULL REFERENCES tags(id), PRIMARY KEY (person_code, tag_id))');
		$db->sql("INSERT INTO people VALUES (1, 'old')");
		$db->sql('INSERT INTO tags VALUES (1), (2)');
		$db->sql("INSERT INTO notes VALUES (1, 'old'), (2, NULL)");
		$db->sql("INSERT INTO person_tag VALUES ('old', 1)");

		$definitions = new Definitions();
		$people = $definitions->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$people->field('code', 'string');
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int');
		$notes = $definitions->collection('notes')->primaryKey('id');
		$notes->field('id', 'int');
		$notes->field('person_code', 'string')->nullable(true);
		$pivot = $definitions->collection('person_tag')->primaryKey('person_code', 'tag_id');
		$pivot->field('person_code', 'string');
		$pivot->field('tag_id', 'int');
		$people->hasMany('notes', 'notes')->innerKey('code')->outerKey('person_code')->nullable(true);
		$people->relation('tags', M2MRelation::class)->collection('tags')->innerKey('code')->outerKey('id')
			->through('person_tag')->innerKey('person_code')->outerKey('tag_id');
		$registry = $definitions->build();
		$session = new Session($db, $registry);
		$person = $session->query($registry->getCollection('people'))->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $person);
		$tags = $registry->getCollection('tags');
		$notes = $registry->getCollection('notes');
		$person->code = 'new';
		$session->relation($person, 'tags')->detach($session->identify($tags, 1))->attach($session->identify($tags, 2));
		$session->relation($person, 'notes')->detach($session->identify($notes, 1))->attach($session->identify($notes, 2));
		$writes = [];
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$writes): void {
			$writes = array_map(static fn (Outcome $outcome): string => $outcome->command->kind->value . ':' . $outcome->command->getCollection()->getName(), $outcomes);
		});

		self::assertTrue($session->flush());
		self::assertCount(5, $writes);
		self::assertSame(['delete:person_tag', 'update:notes'], array_slice($writes, 0, 2));
		self::assertSame('update:people', $writes[2]);
		self::assertEqualsCanonicalizing(['create:person_tag', 'update:notes'], array_slice($writes, 3));
		self::assertSame([['person_code' => 'new', 'tag_id' => 2]], $db->fetchAll('SELECT * FROM person_tag'));
		self::assertSame([['id' => 1, 'person_code' => null], ['id' => 2, 'person_code' => 'new']], $db->fetchAll('SELECT * FROM notes ORDER BY id'));
	}

	public function testDetachRequiresConfirmedJoinKeyEvenWithPendingEndpointUpdate(): void
	{
		[$db, $session, $users, $tags] = $this->sharedJoinFixture();
		$user = $session->query($users)->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $user);
		$tag = $session->identify($tags, 2);
		$session->relation($user, 'tags')->detach($tag);
		$session->relation($tag, 'tenant')->set(20);

		try {
			$session->flush();
			self::fail('Expected the detach to require a confirmed tenant.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString("with unconfirmed shared key", $failure->getMessage());
		}
		self::assertSame(10, $db->fetchOne('SELECT tenant_id FROM tags WHERE id = 2')['tenant_id']);
		self::assertSame(['tenant_id' => 10, 'user_id' => 1, 'tag_id' => 2], $db->fetchOne('SELECT * FROM user_tag'));
	}

	public function testDetachUsesOriginalSharedJoinKeyBeforeBothEndpointsChange(): void
	{
		[$db, $session, $users, $tags] = $this->sharedJoinFixture();
		$user = $session->query($users)->to(stdClass::class)->writable($session)->fetchOne(1);
		$tag = $session->query($tags)->to(stdClass::class)->writable($session)->fetchOne(2);
		self::assertInstanceOf(stdClass::class, $user);
		self::assertInstanceOf(stdClass::class, $tag);
		$user->tenant_id = 20;
		$tag->tenant_id = 20;
		$session->relation($user, 'tags')->detach($tag);

		self::assertTrue($session->flush());
		self::assertSame([], $db->fetchAll('SELECT * FROM user_tag'));
		self::assertSame(20, $db->fetchOne('SELECT tenant_id FROM users')['tenant_id']);
		self::assertSame(20, $db->fetchOne('SELECT tenant_id FROM tags')['tenant_id']);
	}

	public function testSharedJoinKeyMustAgreeAfterEndpointUpdatesAndCanRetry(): void
	{
		[$db, $session, $users, $tags] = $this->sharedJoinFixture();
		$db->sql('DELETE FROM user_tag');
		$db->sql('UPDATE tags SET tenant_id = 20');
		$user = $session->query($users)->to(stdClass::class)->writable($session)->fetchOne(1);
		$tag = $session->query($tags)->to(stdClass::class)->writable($session)->fetchOne(2);
		self::assertInstanceOf(stdClass::class, $user);
		self::assertInstanceOf(stdClass::class, $tag);
		$session->relation($user, 'tags')->attach($tag);

		try {
			$session->flush();
			self::fail('Expected conflicting confirmed join values.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString("Shared column agreement failed on 'user_tag.tenant_id'", $failure->getMessage());
		}
		$user->tenant_id = 20;
		$tag->tenant_id = 10;

		try {
			$session->flush();
			self::fail('Expected conflicting pending join values.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString('tenant_id', $failure->getMessage());
		}
		self::assertSame([], $db->fetchAll('SELECT * FROM user_tag'));
		self::assertSame(10, $db->fetchOne('SELECT tenant_id FROM users')['tenant_id']);
		self::assertSame(20, $db->fetchOne('SELECT tenant_id FROM tags')['tenant_id']);

		$tag->tenant_id = 20;
		self::assertTrue($session->flush());
		self::assertSame(['tenant_id' => 20, 'user_id' => 1, 'tag_id' => 2], $db->fetchOne('SELECT * FROM user_tag'));
	}

	public function testGeneratedSharedJoinKeysMustAgreeBeforePivotInsert(): void
	{
		[$db, $session, $users, $tags] = $this->sharedJoinFixture();
		$user = $session->create(['id' => 3], $users);
		$tag = $session->create(['id' => 3], $tags);
		$session->relation($user, 'tags')->attach($tag);
		self::assertTrue($session->flush());
		self::assertSame(['tenant_id' => 10, 'user_id' => 3, 'tag_id' => 3], $db->fetchOne('SELECT * FROM user_tag WHERE user_id = 3'));

		$user = $session->create(['id' => 4], $users);
		$tag = $session->create(['id' => 4, 'tenant_id' => 20], $tags);
		$session->relation($user, 'tags')->attach($tag);

		try {
			$session->flush();
			self::fail('Expected generated and explicit join values to conflict.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString("Shared column agreement failed on 'user_tag.tenant_id'", $failure->getMessage());
		}
		self::assertSame([], $db->fetchAll('SELECT * FROM users WHERE id = 4'));
		self::assertSame([], $db->fetchAll('SELECT * FROM tags WHERE id = 4'));
		self::assertSame([], $db->fetchAll('SELECT * FROM user_tag WHERE user_id = 4'));
	}

	/** @return array{Database, Session, CollectionInterface, CollectionInterface} */
	private function sharedJoinFixture(): array
	{
		$db = Database::sqliteMemory();
		$db->sql('PRAGMA foreign_keys = ON');
		$db->sql('CREATE TABLE tenants (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL DEFAULT 10, UNIQUE (tenant_id, id))');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL DEFAULT 10 REFERENCES tenants(id), UNIQUE (tenant_id, id))');
		$db->sql('CREATE TABLE user_tag (tenant_id INTEGER NOT NULL, user_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (tenant_id, user_id, tag_id), FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id), FOREIGN KEY (tenant_id, tag_id) REFERENCES tags (tenant_id, id))');
		$db->sql('INSERT INTO tenants VALUES (10), (20)');
		$db->sql('INSERT INTO users VALUES (1, 10)');
		$db->sql('INSERT INTO tags VALUES (2, 10)');
		$db->sql('INSERT INTO user_tag VALUES (10, 1, 2)');

		$definitions = new Definitions();
		$definitions->collection('tenants')->primaryKey('id')->field('id', 'int');
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('tenant_id', 'int')->generator(DatabaseGenerator::class);
		$tags = $definitions->collection('tags')->primaryKey('id');
		$tags->field('id', 'int');
		$tags->field('tenant_id', 'int')->generator(DatabaseGenerator::class);
		$tags->belongsTo('tenant', 'tenants')->innerKey('tenant_id')->outerKey('id');
		$pivot = $definitions->collection('user_tag')->primaryKey('tenant_id', 'user_id', 'tag_id');
		$pivot->field('tenant_id', 'int');
		$pivot->field('user_id', 'int');
		$pivot->field('tag_id', 'int');
		$users->relation('tags', M2MRelation::class)->collection('tags')->innerKey(['tenant_id', 'id'])->outerKey(['tenant_id', 'id'])
			->through('user_tag')->innerKey(['tenant_id', 'user_id'])->outerKey(['tenant_id', 'tag_id']);
		$registry = $definitions->build();

		return [$db, new Session($db, $registry), $registry->getCollection('users'), $registry->getCollection('tags')];
	}

	private function fixture(): array
	{
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER REFERENCES users(id), title TEXT NOT NULL)');
		$database->sql("INSERT INTO users VALUES (1, 'Ada'), (2, 'Grace')");
		$database->sql("INSERT INTO posts VALUES (5, NULL, 'Old')");

		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int')->autoIncrement(true);
		$posts->field('user_id', 'int')->nullable(true);
		$posts->field('title', 'string');
		$registry = $definitions->build();

		return [$database, new Session($database, $registry), $registry->getCollection('users'), $registry->getCollection('posts')];
	}
}

final class NextNodeCode implements PhpFieldGeneratorInterface
{
	public function generate(GenerationContext $context): mixed
	{
		return $context->originalValues['code'] + 1;
	}
}
