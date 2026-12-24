<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Relation\Planning\ManyToManyPlanner;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class PivotLinkTest extends TestCase
{
	public function testSelfRelationUsesDirectedLogicalLinksWithoutDdlSpecifications(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE people (person_id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE follows (id INTEGER PRIMARY KEY, follower_id INTEGER, followed_id INTEGER, note TEXT, UNIQUE (follower_id, followed_id))');
		$db->sql('INSERT INTO people VALUES (1), (2), (3)');
		$db->sql("INSERT INTO follows VALUES (11, 1, 2, 'keep'), (12, 2, 1, 'reverse')");
		$definitions = new Definitions();
		$people = $definitions->collection('people')->primaryKey('id');
		$people->field('id', 'int')->column('person_id');
		$people->relation('following', LogicalFollowing::class)->collection('people')
			->metadata('orm.planner', ManyToManyPlanner::class)
			->innerKey('id')->outerKey('id')
			->through('follows')->innerKey('follower')->outerKey('followed');
		$people->manyToMany('followers', 'people')->innerKey('id')->outerKey('id')
			->through('follows')->innerKey('followed')->outerKey('follower');
		$pivot = $definitions->collection('follows')->primaryKey('id');
		$pivot->field('id', 'int')->autoIncrement(true);
		$pivot->field('follower', 'int')->column('follower_id');
		$pivot->field('followed', 'int')->column('followed_id');
		$pivot->unique(['follower', 'followed']);
		$pivot->field('note', 'string')->nullable(true);
		$registry = $definitions->build();
		$session = new Session($db, $registry);
		$users = $registry->getCollection('people');
		$links = $registry->getCollection('follows');
		$known = $session->identify($links, 11)->internalRecord();
		$owner = $session->identify($users, 1);
		$session->relation($owner, 'following')->replace([2, 3]);
		$session->create(['follower' => 1, 'followed' => 1, 'note' => 'later'], $links);
		self::assertTrue($session->flush());
		self::assertSame($known, $session->records()->find($links->getKey(11)));
		self::assertSame('keep', $known->fields()['note']);
		self::assertSame([
			['follower_id' => 1, 'followed_id' => 2, 'note' => 'keep'],
			['follower_id' => 2, 'followed_id' => 1, 'note' => 'reverse'],
			['follower_id' => 1, 'followed_id' => 3, 'note' => null],
			['follower_id' => 1, 'followed_id' => 1, 'note' => 'later'],
		], $db->fetchAll('SELECT follower_id, followed_id, note FROM follows ORDER BY id'));

		$read = new Session($db, $registry);
		$followers = $read->loadRelation($users->getRelation('followers'), [2]);
		self::assertCount(1, $followers);
		self::assertSame(1, $followers[0]->key()->getValue());
		$navigation = $read->navigate($users->getRelation('followers'), $read->identify($users, 2)->internalRecord());
		self::assertSame($followers, $navigation['members']);
		self::assertNotNull($read->records()->find($registry->getCollection('follows')->getKey(11)));
	}
}

final class LogicalFollowing extends M2MRelation
{
	public function getForeignKeySpecs(): array
	{
		return [];
	}
}
