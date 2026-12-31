<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Behavior\BehaviorSet;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Database\Schema\RegistrySchemaBuilder;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Operation\Execution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Relation\Planning\ManyToManyPlanner;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class PivotLinkTest extends TestCase
{
	public function testInternalCollectionUsesEndpointDatabaseAndParticipatesInRuntimeBehaviors(): void
	{
		$defs = new Definitions();
		$posts = $defs->collection('posts')->database('app')->primaryKey('id');
		$posts->field('id', 'int');
		$defs->collection('tags')->database('app')->primaryKey('id')->field('id', 'int');
		$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('post_id')->outerKey('tag_id');
		$registry = $defs->build();
		$schema = (new RegistrySchemaBuilder())->build($registry, databases: 'app');
		self::assertCount(2, $schema->getTable('post_tags')->foreignKeys);
		$execution = new Execution(new SimpleServiceResolver());
		self::assertFalse($execution->appliesTo($registry));
		$execution = new Execution($execution->services, behaviors: BehaviorSet::empty()->forCollection('post_tags', SoftDeletes::class));
		self::assertTrue($execution->appliesTo($registry));
	}

	public function testExplicitPivotKeepsItsPublicSurfaceAndGeneratedFieldNames(): void
	{
		$defs = new Definitions();
		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$defs->collection('tags')->primaryKey('id')->field('id', 'int');
		$defs->collection('users')->primaryKey('id')->field('id', 'int');
		$pivot = $defs->collection('post_tags')->primaryKey('post_id', 'tag_id');
		$pivot->field('post_id', 'int');
		$pivot->field('tag_id', 'int');
		$pivot->belongsTo('creator', 'users')->innerKey('post')->outerKey('id');
		$relation = $posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id');
		$relation->through('post_tags')->innerKey('post_id')->outerKey('tag_id');
		self::assertCount(2, $relation->getForeignKeySpecs());
		$registry = $defs->build();
		$built = $registry->getCollection('post_tags');
		self::assertTrue($built->hasField('post'));
		self::assertCount(1, $built->getRelations());
		self::assertTrue($built->hasRelation('creator'));
		$through = $registry->getCollection('posts')->getRelation('tags')->getThrough();
		self::assertSame($built, $through->resolveSchema()->source);
		self::assertSame($registry->getCollection('tags'), $through->resolveSchema()->target);
	}

	public function testImplicitCollectionIsInternalAndSurvivesRestore(): void
	{
		$defs = new Definitions();
		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int')->column('post_key');
		$defs->collection('tags')->primaryKey('id')->field('id', 'int')->column('tag_key');
		$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('post_id')->outerKey('tag_id');
		$built = $defs->build();
		self::assertFalse($defs->hasCollection('post_tags'));
		$registry = Registry::fromArray($built->toArray());
		self::assertSame($built->toArray(), $registry->toArray());
		self::assertFalse($registry->hasCollection('post_tags'));
		self::assertNull($registry->getCollection('post_tags'));
		self::assertSame(['posts', 'tags'], array_keys($registry->getCollections()));
		$posts = $registry->getCollection('posts');
		self::assertFalse($posts->hasRelation('postTags'));
		$relation = $posts->getRelation('tags');
		$pivot = $relation->resolveSchema()->target;
		self::assertTrue($pivot->isGenerated());
		self::assertSame(['post_id', 'tag_id'], $pivot->getPrimaryKey());
		self::assertInstanceOf(BelongsToRelation::class, $pivot->getRelation('post'));
		self::assertSame($pivot->getRelation('tag'), $relation->getThrough()->getTargetRelation());
		self::assertSame($pivot->getRelation('tag')->resolveSchema(), $relation->getThrough()->resolveSchema());

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (post_key INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE tags (tag_key INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE post_tags (post_id INTEGER, tag_id INTEGER, PRIMARY KEY(post_id, tag_id))');
		$db->sql('INSERT INTO posts VALUES (1)');
		$db->sql('INSERT INTO tags VALUES (2)');
		$session = new Session($db, $registry);
		$session->relation($session->identify($posts, 1), 'tags')->attach(2);
		self::assertTrue($session->flush());
		$read = new Session($db, $registry);
		self::assertSame(2, $read->loadRelation($relation, [1])[0]->getKey()->getValue());
		self::assertSame(1, $read->recordStore->query($pivot)->count());
	}

	public function testGeneratedCompositeSelfLinksReuseExactEndpointInReverse(): void
	{
		$defs = new Definitions();
		$people = $defs->collection('people')->primaryKey('tenant', 'id');
		$people->field('tenant', 'int');
		$people->field('id', 'string')->maxLength(32);
		foreach (['following' => ['people', 'other'], 'followers' => ['other', 'people']] as $name => [$from, $to]) {
			$people->manyToMany($name, 'people')->innerKey(['tenant', 'id'])->outerKey(['tenant', 'id'])
				->through('links')->innerKey(['tenant', $from])->outerKey(['tenant', $to]);
		}
		$people = $defs->build()->getCollection('people');
		$forward = $people->getRelation('following')->getThrough();
		$reverse = $people->getRelation('followers')->getThrough();
		$pivot = $forward->getCollection();
		self::assertCount(2, $pivot->getRelations());
		self::assertSame(['tenant', 'people', 'other'], $pivot->getPrimaryKey());
		self::assertSame(32, $pivot->getField('people')->getMaxLength());
		self::assertSame(['tenant', 'other'], $forward->getTargetRelation()->getInnerKeys());
		self::assertSame(['tenant', 'people'], $reverse->getTargetRelation()->getInnerKeys());
	}

	#[TestWith(['cold'])]
	#[TestWith(['identified'])]
	#[TestWith(['loaded'])]
	#[TestWith(['delete'])]
	#[TestWith(['bulk delete'])]
	public function testReplacementUsesMembershipAtExecution(string $prior): void
	{
		$pdo = new class ('sqlite::memory:') extends PDO {
			public array $statements = [];

			public function prepare(string $query, array $options = []): PDOStatement|false
			{
				$this->statements[] = $query;

				return parent::prepare($query, $options);
			}
		};
		$db = Database::fromPdo($pdo);
		$db->sql('CREATE TABLE people (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE links (person INTEGER, other INTEGER, note TEXT, PRIMARY KEY(person, other))');
		$db->sql('INSERT INTO people VALUES (1), (2)');
		$db->sql("INSERT INTO links VALUES (1, 2, 'keep')");
		$definitions = new Definitions();
		$people = $definitions->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$people->manyToMany('friends', 'people')->innerKey('id')->outerKey('id')
			->through('links')->innerKey('person')->outerKey('other');
		$links = $definitions->collection('links')->primaryKey('person', 'other');
		$links->field('person', 'int');
		$links->field('other', 'int');
		$links->field('note', 'string')->nullable(true);
		$registry = $definitions->build();
		$session = new Session($db, $registry);
		$links = $registry->getCollection('links');
		$owner = $session->identify($registry->getCollection('people'), 1);
		$pair = ['person' => 1, 'other' => 2];
		if ($prior === 'identified') {
			$db->sql('DELETE FROM links');
			$session->identify($links, $pair);
		} elseif ($prior !== 'cold') {
			$existing = $session->load($links, $pair);
			if ($prior === 'delete') {
				$session->delete($existing);
			} elseif ($prior === 'bulk delete') {
				$bulk = $session->bulk($links);
				$bulk->where($bulk->field('person')->eq(1))->delete();
			}
		}
		$session->relation($owner, 'friends')->replace([2]);
		$pdo->statements = [];
		self::assertTrue($session->flush());
		if ($prior === 'cold' || $prior === 'loaded') {
			self::assertSame([], preg_grep('/^SELECT/i', $pdo->statements));
			self::assertCount($prior === 'cold' ? 1 : 0, preg_grep('/^INSERT/i', $pdo->statements));
		}
		self::assertSame($pair, $session->recordStore->find($links->getKey($pair))->getFields());
		self::assertSame([$pair + ['note' => in_array($prior, ['cold', 'loaded'], true) ? 'keep' : null]], $db->fetchAll('SELECT * FROM links'));
	}

	public function testProjectionLoadsOnlyTheMappedEndpointAndWritesItsFields(): void
	{
		$defs = new Definitions();
		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$tags = $defs->collection('tags')->primaryKey('id');
		$tags->field('id', 'int');
		$tags->field('name', 'string');
		$pivot = $defs->collection('post_tags')->primaryKey('postId', 'tagId');
		$pivot->field('postId', 'int')->column('post_id');
		$pivot->field('tagId', 'int')->column('tag_id');
		$pivot->field('otherId', 'int')->column('other_id');
		$pivot->belongsTo('other', 'tags')->innerKey('otherId')->outerKey('id');
		$pivot->belongsTo('selected', 'tags')->innerKey('tagId')->outerKey('id');
		$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('postId')->outerKey('tagId');
		$registry = Registry::fromArray($defs->build()->toArray());
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql('CREATE TABLE post_tags (post_id INTEGER, tag_id INTEGER, other_id INTEGER, PRIMARY KEY(post_id, tag_id))');
		$db->sql('INSERT INTO posts VALUES (1)');
		$db->sql("INSERT INTO tags VALUES (2, 'target'), (3, 'unselected')");
		$db->sql('INSERT INTO post_tags VALUES (1, 2, 3)');
		$session = new Session($db, $registry);
		$pivot = $registry->getCollection('post_tags');
		$tags = $registry->getCollection('tags');
		$plain = $session->query($pivot)->to(stdClass::class)->fetchOne();
		self::assertFalse(property_exists($plain, 'selected'));
		$query = $session->query($registry->getCollection('posts'));
		$query->select($query->id);
		$query->tags->select('name');
		$entry = $query->getRepresentationSchema()->getRelation('tags');
		self::assertSame($query->tags->getRelationPath(), $entry->getRelationPath());
		self::assertSame($pivot->getRelation('selected'), $entry->getRelationPath()->steps[1]);
		self::assertSame(['postId', 'tagId'], $entry->getRelationPath()->observationFields(0));
		self::assertSame($tags, $entry->getRelatedSchema()->getCollection());
		$post = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertSame(['name' => 'target'], (array) $post->tags[0]);
		self::assertSame(1, $session->recordStore->query($tags)->count());
		self::assertSame(1, $session->recordStore->query($pivot)->count());
		$post->tags[0]->name = 'changed';
		self::assertTrue($session->flush());
		self::assertSame(['changed', 'unselected'], array_column($db->fetchAll('SELECT name FROM tags ORDER BY id'), 'name'));
		self::assertSame(3, $db->fetchOne('SELECT other_id FROM post_tags')['other_id']);
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testSelfRelationUsesDirectedLogicalLinksWithoutDdlSpecifications(bool $readNote): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE people (person_id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE follows (id INTEGER PRIMARY KEY, follower_id INTEGER, followed_id INTEGER, note TEXT, stamp TEXT DEFAULT CURRENT_TIMESTAMP, UNIQUE (follower_id, followed_id))');
		$db->sql('INSERT INTO people VALUES (1), (2), (3)');
		$db->sql("INSERT INTO follows VALUES (11, 1, 2, 'keep', '2001-01-01 00:00:00'), (12, 2, 1, 'reverse', '2002-01-01 00:00:00')");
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
		$pivot->field('stamp', 'string')->generator(DatabaseGenerator::class);
		$pivot->field('note', 'string')->nullable(true);
		$registry = $definitions->build();
		$session = new Session($db, $registry);
		$users = $registry->getCollection('people');
		$links = $registry->getCollection('follows');
		self::assertFalse($links->isGenerated());
		if ($readNote) {
			$session->forCollection($links)->on(CommandHook::Enrich, static function (Command $command): void {
				if ($command->kind === ChangeOperation::Create) {
					$command->returning->add('note');
				}
			});
		}
		$known = $session->identify($links, 11)->getInternalRecord();
		$owner = $session->identify($users, 1);
		$session->relation($owner, 'following')->replace([2, 3]);
		$session->create(['follower' => 1, 'followed' => 1, 'note' => 'later'], $links);
		self::assertTrue($session->flush());
		self::assertSame($known->getIdentity(), $session->recordStore->find($links->getKey(11))->getIdentity());
		$recovered = $session->recordStore->getCurrent($known);
		self::assertSame('2001-01-01 00:00:00', $recovered->get('stamp'));
		$created = $session->recordStore->find($links->getKey(13));
		self::assertSame($db->fetchOne('SELECT stamp FROM follows WHERE id = 13')['stamp'], $created->get('stamp'));
		self::assertSame($readNote, $created->has('note'));
		self::assertSame($readNote, $recovered->has('note'));
		if ($readNote) {
			self::assertSame('keep', $recovered->get('note'));
		}
		self::assertSame([
			['follower_id' => 1, 'followed_id' => 2, 'note' => 'keep'],
			['follower_id' => 2, 'followed_id' => 1, 'note' => 'reverse'],
			['follower_id' => 1, 'followed_id' => 3, 'note' => null],
			['follower_id' => 1, 'followed_id' => 1, 'note' => 'later'],
		], $db->fetchAll('SELECT follower_id, followed_id, note FROM follows ORDER BY id'));

		$read = new Session($db, $registry);
		$followers = $read->loadRelation($users->getRelation('followers'), [2]);
		self::assertCount(1, $followers);
		self::assertSame(1, $followers[0]->getKey()->getValue());
		$navigation = $read->navigate($users->getRelation('followers'), $read->identify($users, 2)->getInternalRecord());
		self::assertSame($followers, $navigation['members']);
		self::assertNotNull($read->recordStore->find($registry->getCollection('follows')->getKey(11)));
	}
}

final class LogicalFollowing extends M2MRelation
{
	public function getForeignKeySpecs(): array
	{
		return [];
	}
}
