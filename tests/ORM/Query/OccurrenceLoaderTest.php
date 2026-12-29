<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Query;

use Closure;
use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\Loader\AbstractLoader;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class OccurrenceLoaderTest extends TestCase
{
	public function testEnrichmentKeepsProjectionColumnsOffTheCanonicalRecord(): void
	{
		[$posts] = $this->fixture();
		$tags = $posts->tags;
		$tags->select($tags->creator->name->as('created.by'));
		self::assertSame(['Ada', 'Ada'], array_column(array_column($posts->fetchAll()[0]['tags'], 'created'), 'by'));
	}

	public function testFreshTargetsShareSeparateDescendantsAndKeepDistinctLinks(): void
	{
		[$posts] = $this->fixture();
		$posts->tags->select('position', 'name')->creator->select('name')->separate();
		[$one, $two, $empty] = $posts->fetchAll();

		$shared = ['name' => 'PHP', 'creator' => ['name' => 'Ada']];
		self::assertSame([['position' => 1] + $shared, ['position' => 2] + $shared], $one['tags']);
		self::assertSame([['position' => 3] + $shared], $two['tags']);
		self::assertSame([], $empty['tags']);
	}

	public function testIndependentPivotInputCanLeaveDestinationPlanningToItsOwnLoader(): void
	{
		[$posts, $session] = $this->fixture('catalog');
		$tags = $posts->tags->select('position', 'name')->separate();
		$tags->creator->select('name');
		[$first, $second, $empty] = $posts->to(stdClass::class)->writable($session)->fetchAll();
		self::assertSame([2, 1], array_column($first->tags, 'position'));
		self::assertSame(['PHP', 'PHP'], array_column($first->tags, 'name'));
		self::assertSame('Ada', $second->tags[0]->creator->name);
		self::assertSame([], $empty->tags);
		self::assertSame(12, $session->representations->getTracked($first->tags[0])->occurrence->get('id'));
	}

	public function testPrivateDestinationJoinLeavesPublicConditionsAndOrderOnItemStatement(): void
	{
		[$posts] = $this->fixture('autoJoin');
		$tags = $posts->tags;
		$tags->select('name', 'position')->where($tags->position->lte(2))->orderBy($tags->position->desc())->separate();

		[$first, $second] = $posts->fetchAll();
		self::assertSame([2, 1], array_column($first['tags'], 'position'));
		self::assertSame(['PHP', 'PHP'], array_column($first['tags'], 'name'));
		self::assertSame([], $second['tags']);
	}

	public function testSingularSelectionTracksTheFirstLinkAndItsSharedTarget(): void
	{
		[$posts, $session] = $this->fixture();
		$posts->firstTag->select('position', 'name')->creator->select('name')->separate();
		[$one, $two, $empty] = $posts->to(stdClass::class)->writable($session)->fetchAll();
		self::assertNull($empty->firstTag);
		self::assertSame('Ada', $two->firstTag->creator->name);
		self::assertSame(1, $one->firstTag->position);
		self::assertSame(3, $two->firstTag->position);
		$first = $session->representations->getTracked($one->firstTag);
		$second = $session->representations->getTracked($two->firstTag);
		self::assertSame($first->getRootRecord(), $second->getRootRecord());
		self::assertSame(11, $first->occurrence->get('id'));
		self::assertSame(13, $second->occurrence->get('id'));

		$two->firstTag->position = 4;
		self::assertTrue($session->flush());
		self::assertSame(4, $posts->fetchOne(2)->firstTag->position);
		self::assertSame(1, $one->firstTag->position);
	}

	public function testFlatFieldReadsThroughTheLoadedSingularOccurrence(): void
	{
		[$posts] = $this->fixture();
		$posts->select($posts->firstTag->name->as('tagName'));
		$posts->firstTag->select('position');
		self::assertSame(['PHP', 'PHP', null], array_column($posts->fetchAll(), 'tagName'));
	}

	public function testHiddenOccurrencesPromoteTheSharedDescendantOnce(): void
	{
		foreach (['firstTag', 'tags'] as $name) {
			[$posts] = $this->fixture();
			$posts->relation($name)->hidden()->creator->select('name')->separate();
			$creator = ['name' => 'Ada'];
			self::assertSame(
				$name === 'firstTag' ? [$creator, $creator, null] : [[$creator], [$creator], []],
				array_column($posts->fetchAll(), 'creator'),
			);
		}
	}

	public function testHiddenParentPromotesSingularAndPluralOccurrencesWithTheirFields(): void
	{
		[, , $authors] = $this->fixture();
		$posts = $authors->posts->hidden();
		$posts->firstTag->select('position');
		$posts->tags->select('position');
		$row = $authors->fetchOne();
		self::assertSame([1, 3], array_column($row['firstTag'], 'position'));
		self::assertSame([1, 2, 3], array_column($row['tags'], 'position'));
	}

	public function testLaterLoadReplacesAnEarlierValueOnTheSharedTag(): void
	{
		[$posts, $session] = $this->fixture('name');
		$posts->tags->select('name', 'position');
		[$first, $second] = $posts->to(stdClass::class)->writable($session)->fetchAll();

		self::assertSame('PHP', $first->tags[0]->name);
		self::assertSame('PHP', $second->tags[0]->name);
	}

	#[TestWith(['owner', 'Mismatched link'])]
	#[TestWith(['target', 'Mismatched link'])]
	#[TestWith(['unknown', 'Unknown logical field'])]
	public function testInvalidFragmentsCannotReachTheSession(string $fault, string $message): void
	{
		[$posts, $session] = $this->fixture($fault);
		$posts->tags->select('name', 'position');

		try {
			$posts->to(stdClass::class)->writable($session)->fetchAll();
			self::fail('Expected invalid attachment to fail.');
		} catch (InvalidArgumentException|RuntimeException $error) {
			self::assertStringContainsString($message, $error->getMessage());
		}
		foreach (['posts', 'tags', 'links'] as $name) {
			self::assertSame([], $session->recordStore->query($posts->getCollection()->getRegistry()->getCollection($name))->getAll());
		}
	}

	private function fixture(string $fault = ''): array
	{
		$defs = new Definitions();
		$authors = $defs->collection('authors')->primaryKey('id');
		$authors->field('id', 'int');
		$authors->field('name', 'string');
		$authors->hasMany('posts', 'posts')->innerKey('id')->outerKey('author');
		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('author', 'int');
		$tags = $defs->collection('tags')->primaryKey('id');
		$tags->field('id', 'int');
		$tags->field('name', 'string');
		$tags->field('creatorId', 'int')->column('creator_id');
		$tags->belongsTo('creator', 'authors')->innerKey('creatorId')->outerKey('id');
		$links = $defs->collection('links')->primaryKey('id');
		$links->field('id', 'int');
		$links->field('postId', 'int')->column('post_id');
		$links->field('tagId', 'int')->column('tag_id');
		$links->field('position', 'int')->column('rank');
		if ($fault !== 'autoJoin') {
			$links->belongsTo('tag', 'tags')->innerKey('tagId')->outerKey('id');
		}
		foreach (['tags' => M2MRelation::class, 'firstTag' => FirstTagRelation::class] as $name => $type) {
			$posts->relation($name, $type)->metadata('query.loader', $fault === 'catalog' ? CatalogItems::class : OrderedTagLoader::class)->metadata('fault', $fault)
				->collection('tags')->innerKey('id')->outerKey('id')
				->through('links')->innerKey('postId')->outerKey('tagId')->expose('position', writable: true);
		}
		$registry = $defs->build();
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, author INTEGER)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT, creator_id INTEGER)');
		$db->sql('CREATE TABLE links (id INTEGER PRIMARY KEY, post_id INTEGER, tag_id INTEGER, rank INTEGER)');
		$db->sql("INSERT INTO authors VALUES (5, 'Ada')");
		$db->sql('INSERT INTO posts VALUES (1, 5), (2, 5), (3, 5)');
		$db->sql("INSERT INTO tags VALUES (10, 'PHP', 5)");
		$db->sql('INSERT INTO links VALUES (11, 1, 10, 1), (12, 1, 10, 2), (13, 2, 10, 3)');
		$session = new Session($db, $registry);
		$query = $session->query($registry->getCollection('posts'));

		return [$query->orderBy($query->id->asc()), $session, $session->query($registry->getCollection('authors'))];
	}
}

final class FirstTagRelation extends M2MRelation
{
	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::SINGLE;
	}
}

final class CatalogItems extends AbstractLoader
{
	public function fetch(Load $load): ?Closure
	{
		$load->setRows([[12, 1, 2], [11, 1, 1], [13, 2, 3]]);

		return null;
	}

	public function load(Load $load): void
	{
		foreach ($load->getRows() as [$id, $post, $position]) {
			$load->put(['id' => $id, 'postId' => $post, 'tagId' => 10, 'position' => $position]);
		}
	}
}

/** Read in link order, building a fresh destination for every row. */
final class OrderedTagLoader extends AbstractLoader
{
	public function fetch(Load $branch): ?Closure
	{
		$role = $branch->getSelection()->getDefinition();
		$links = $role->getRelationPath()->resolveStep(0);
		$tags = $role->getRelationPath()->resolveStep(1);
		$query = $branch->getSelection()->getQuery()->related($links->target);
		if ($role->getMetadata('fault') === 'autoJoin') {
			$branch->bindSource($query);

			return function (Load $items): void {
				$this->applySeparateQueryOptions($items->getResult());
				$this->executeSeparateByReferences($items);
			};
		}
		$query->orderBy($query->position->asc());
		$target = $query->join($tags->target);
		RelationKeyQuery::addJoinConditions($tags->keys, $target, $query);
		$branch->bindSource($query);
		$branch->getResult()->bindSource($target);

		return fn () => $this->executeSeparateByReferences($branch);
	}

	public function load(Load $branch): void
	{
		$fault = $branch->getRelation()->getMetadata('fault');
		if ($fault === 'autoJoin') {
			parent::load($branch);

			return;
		}
		$seen = [];
		foreach ($branch->getRows() as $row) {
			if (! $branch->returnsMany()) {
				$link = $branch->extract($row);
				if (isset($seen[$link['postId']])) {
					continue;
				}
				$seen[$link['postId']] = true;
			}
			$owner = $fault === 'owner' ? $branch->getParent()->getRecords()[1] : null;
			$item = $branch->putRow($row, owner: $owner);
			$tags = $branch->getResult();
			$tags->put(['id' => $fault === 'target' ? 20 : 10], owner: $item);
			if ($fault === 'name' || $fault === 'unknown') {
				$tags->put(['id' => 10, $fault => null]);
			}
		}
	}
}
