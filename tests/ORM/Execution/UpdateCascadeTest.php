<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Record\RelationCoverage;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class UpdateCascadeTest extends TestCase
{
	#[TestWith(['cold'])]
	#[TestWith(['loaded'])]
	#[TestWith(['partial'])]
	#[TestWith(['bulk'])]
	public function testReusingAnOwnerCodeCannotSkipTheNewLink(string $mode): void
	{
		$db = Database::sqliteMemory();
		$db->sql('PRAGMA foreign_keys = ON');
		$db->sql('CREATE TABLE people (id INTEGER PRIMARY KEY, code INTEGER NOT NULL UNIQUE)');
		$db->sql('CREATE TABLE links (
			person INTEGER REFERENCES people(code) ON UPDATE CASCADE,
			other INTEGER REFERENCES people(id) ON UPDATE CASCADE,
			PRIMARY KEY (person, other)
		)');
		$db->sql('INSERT INTO people VALUES (1, 10), (2, 20)');
		$db->sql('INSERT INTO links VALUES (10, 2)');

		$definitions = new Definitions();
		$people = $definitions->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$people->field('code', 'int');
		$people->unique('code');
		$people->manyToMany('friends', 'people')->onUpdate('cascade')
			->innerKey('code')->outerKey('id')->through('links')->innerKey('person')->outerKey('other');
		$links = $definitions->collection('links')->primaryKey('person', 'other');
		$links->field('person', 'int');
		$links->field('other', 'int');

		$registry = $definitions->build();
		$session = new Session($db, $registry);
		$people = $registry->getCollection('people');
		$links = $registry->getCollection('links');
		$owner = $session->load($people, $mode === 'partial' ? ['id' => 1] : ['id' => 1, 'code' => 10]);
		if ($mode !== 'cold') {
			$session->loadRelation($people->getRelation('friends'), [10]);
		}
		$old = $session->recordStore->query($links)->where('person', 10);
		$initial = $old->getAll();
		$coverage = $old->getCoverage();
		if ($mode === 'bulk') {
			$bulk = $session->bulk($people);
			$bulk->where($bulk->field('id')->eq(1))->update(['code' => 11]);
		} else {
			$session->update(['id' => 1, 'code' => 11], $people);
		}
		$session->relation($owner, 'friends')->replace([]);
		$pair = ['person' => 10, 'other' => 2];
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([$pair], $db->fetchAll('SELECT * FROM links'));
		self::assertSame($initial, $old->getAll());
		self::assertSame($coverage, $old->getCoverage());

		self::assertTrue($session->flush());
		self::assertSame([], $db->fetchAll('SELECT * FROM links'));
		self::assertTrue($old->isEmpty());
		self::assertNotSame(RelationCoverage::Full, $old->getCoverage());
		$session->create(['id' => 3, 'code' => 10], $people);
		$session->flush();
		$session->relation($session->identify($people, 3), 'friends')->attach(2);
		self::assertTrue($session->flush());
		self::assertSame([$pair], $db->fetchAll('SELECT * FROM links'));
		self::assertSame($pair, $old->getOne()->getFields());
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testHooksSeeCascadesWithoutExpandingPartialRecords(bool $throughUnloadedTable): void
	{
		$db = Database::sqliteMemory();
		$db->sql('PRAGMA foreign_keys = ON');
		$db->sql('CREATE TABLE authors (id INTEGER PRIMARY KEY, code INTEGER UNIQUE)');
		$db->sql('INSERT INTO authors VALUES (1, 10)');
		$definitions = new Definitions();
		$authors = $definitions->collection('authors')->primaryKey('id');
		$authors->field('id', 'int');
		$authors->field('code', 'int');
		$authors->unique('code');
		$source = 'authors';
		if ($throughUnloadedTable) {
			$source = 'profiles';
			$db->sql('CREATE TABLE profiles (code INTEGER PRIMARY KEY REFERENCES authors(code) ON UPDATE CASCADE)');
			$db->sql('INSERT INTO profiles VALUES (10)');
			$profiles = $definitions->collection('profiles')->primaryKey('code');
			$profiles->field('code', 'int');
			$profiles->belongsTo('author', 'authors')->innerKey('code')->outerKey('code')->onUpdate('cascade');
		}
		$db->sql("CREATE TABLE posts (id INTEGER PRIMARY KEY, author_code INTEGER REFERENCES $source(code) ON UPDATE CASCADE)");
		$db->sql('INSERT INTO posts VALUES (7, 10), (8, 10)');
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('authorCode', 'int')->column('author_code');
		$posts->belongsTo('writer', $source)->innerKey('authorCode')->outerKey('code')->onUpdate('cascade');
		$registry = Registry::fromArray($definitions->build()->toArray());
		$session = new Session($db, $registry);
		$posts = $registry->getCollection('posts');
		$before = $session->load($posts, ['id' => 7, 'authorCode' => 10]);
		$partial = $session->load($posts, ['id' => 8]);
		$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $tx) use ($posts): void {
			self::assertSame(11, $tx->getRecord($posts->getKey(7))->get('authorCode'));
			self::assertSame(11, $tx->query($posts)->fetchOne(7)['authorCode']);
		});
		$session->update(['id' => 1, 'code' => 11], $registry->getCollection('authors'));
		self::assertTrue($session->flush());
		self::assertSame(10, $before->get('authorCode'));
		self::assertSame(11, $session->recordStore->getCurrent($before)->get('authorCode'));
		self::assertFalse($session->recordStore->getCurrent($partial)->has('authorCode'));
	}
}
