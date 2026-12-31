<?php

declare(strict_types=1);

namespace Tests\ON\Data\Record;

use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\MorphToRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Definition\Relation\RelationResultSourceInterface;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\DeferredRef;
use ON\Data\Query\Relation\Loader\BelongsToLoader;
use ON\Data\Query\Relation\Loader\M2MLoader;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage as Coverage;
use ON\Database\Database;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class LinkNavigationTest extends TestCase
{
	public function testNestedPathsResolveByRoleEvenWhenEveryStepUsesTheSameCollection(): void
	{
		$defs = new Definitions();
		$people = $defs->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$people->belongsTo('manager', 'people')->innerKey('managerId')->outerKey('id');
		foreach (['twoUp' => 'manager', 'threeUp' => 'twoUp', 'cycle' => 'back', 'back' => 'cycle'] as $name => $via) {
			$people->relation($name, ManagerChain::class)->collection('people')->innerKey('managerId')->outerKey('id')
				->metadata('via', $via);
		}
		$people = $defs->build()->getCollection('people');
		$relation = $people->getRelation('threeUp');
		$path = $relation->getRelationPath();
		self::assertSame($people->getField('id'), $relation->resolveMember('id')->member);
		self::assertSame([$people->getRelation('twoUp'), $people->getRelation('manager')], $relation->resolveMember('id')->via);
		self::assertSame([
			$relation->resolveSchema(),
			$people->getRelation('twoUp')->resolveSchema(),
			$people->getRelation('manager')->resolveSchema(),
		], $path->navigationPath());
		self::assertSame([$people], $path->membershipCollections());
		self::assertSame(['id', 'managerId'], $path->observationFields(1));
		$store = new RecordStore();
		$owner = $store->ingest($people, ['id' => 1, 'managerId' => 2]);
		$store->ingest($people, ['id' => 2, 'managerId' => 3]);
		$store->ingest($people, ['id' => 3, 'managerId' => 4]);
		$loader = new BelongsToLoader();
		self::assertSame(Coverage::Partial, $store->followPath($owner, $path->navigationPath())['coverage']);
		$result = $store->ingest($people, ['id' => 4]);
		self::assertSame(['members' => [$result], 'coverage' => Coverage::Full], $store->followPath($owner, $path->navigationPath()));

		$query = new SelectQuery($people);
		self::assertSame($query->manager->manager->id, $query->resolvePath('manager.manager.id'));
		foreach (['join', 'correlate'] as $operation) {
			try {
				$loader->$operation($query->threeUp);
				self::fail('A one-link loader must never truncate a chain.');
			} catch (RelationLoaderException $error) {
				self::assertStringContainsString('got 3', $error->getMessage());
			}
		}

		$this->expectException(RelationException::class);
		$people->getRelation('cycle')->resolveMember('id');
	}

	public function testAResultLinkMustStartOnThePreviousTarget(): void
	{
		$definitions = new Definitions();
		$people = $definitions->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$people->belongsTo('manager', 'people')->innerKey('managerId')->outerKey('id');
		$people->relation('broken', DisconnectedChain::class)->collection('people')->innerKey('managerId')->outerKey('id');
		$teams = $definitions->collection('teams')->primaryKey('id');
		$teams->field('id', 'int');
		$teams->belongsTo('manager', 'people')->innerKey('managerId')->outerKey('id');
		$path = $definitions->build()->getCollection('people')->getRelation('broken')->getRelationPath();
		$this->expectException(RelationException::class);
		$this->expectExceptionMessage("Disconnected relation path at 'broken'");
		$path->fixedStep();
	}

	public function testDynamicLastStepResolvesOnlyWithItsOwnRow(): void
	{
		$defs = new Definitions();
		$people = $defs->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$people->field('kind', 'string');
		$people->field('subjectId', 'int');
		$people->relation('subject', MorphToRelation::class)->innerKey('subjectId')->discriminator('kind')->targets(['person' => 'people']);
		$people->relation('viaManager', ManagerChain::class)->collection('people')->innerKey('managerId')->outerKey('id')
			->metadata('via', 'subject');
		$people = $defs->build()->getCollection('people');
		$query = new SelectQuery($people);
		$ref = $query->viaManager;
		self::assertInstanceOf(DeferredRef::class, $ref->name);
		$path = $ref->getRelationPath();
		self::assertSame([$people], $path->membershipCollections());
		self::assertSame([], (new RelationPath($people->getRelation('subject')))->membershipCollections());
		self::assertSame(['id', 'kind', 'subjectId'], $path->observationFields(0));
		self::assertSame($people, $path->resolveStep(1, ['kind' => 'person'])->target);
		self::assertSame([], $path->navigationPath());
		$this->expectException(RelationException::class);
		$this->expectExceptionMessage("Relation 'subject' requires its source row");
		$path->resolveStep(1);
	}

	public function testPivotLoaderRejectsThirdStepAndNavigationRespectsIntermediateFilters(): void
	{
		$defs = new Definitions();
		$people = $defs->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$people->belongsTo('manager', 'people')->innerKey('managerId')->outerKey('id');
		$people->manyToMany('friends', 'people')->innerKey('id')->outerKey('id')
			->through('links')->innerKey('owner')->outerKey('friend')->where(['active' => true]);
		$people->relation('viaManager', ManagerChain::class)->collection('people')->innerKey('managerId')->outerKey('id')
			->metadata('via', 'friends');
		$people->manyToMany('managers', 'people')->innerKey('id')->outerKey('id')
			->through('links')->innerKey('owner')->outerKey('friend');
		$links = $defs->collection('links')->primaryKey('owner', 'friend');
		$links->field('owner', 'int');
		$links->field('friend', 'int');
		$links->field('active', 'bool');
		$links->relation('friendManager', ManagerChain::class)->collection('people')->innerKey('friend')->outerKey('id')
			->metadata('via', 'manager');
		$people = $defs->build()->getCollection('people');
		$store = new RecordStore();
		$owner = $store->ingest($people, ['id' => 1, 'managerId' => null]);
		$path = new RelationPath($people->getRelation('viaManager'));
		self::assertSame([$people, $people->getRegistry()->getCollection('links')], $path->membershipCollections());
		self::assertSame(Coverage::Unknown, $store->followPath($owner, $path->navigationPath())['coverage']);
		$query = new SelectQuery($people);
		$this->expectException(RelationLoaderException::class);
		$this->expectExceptionMessage('got 3');
		(new M2MLoader())->correlate($query->managers);
	}

	public function testDirectLinksUseLogicalCompositeKeysAndRequireEvidence(): void
	{
		$definitions = new Definitions();
		$authors = $definitions->collection('authors')->primaryKey('id')->unique(['code', 'region']);
		$authors->field('id', 'int');
		$authors->field('region', 'string')->column('region_code');
		$authors->field('code', 'int')->column('author_code');
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('area', 'string');
		$posts->field('writer', 'int')->column('writer_code');
		$posts->belongsTo('author', 'authors')->innerKey(['area', 'writer'])->outerKey(['region', 'code']);
		$authors->hasMany('posts', 'posts')->innerKey(['region', 'code'])->outerKey(['area', 'writer']);
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$authors = $registry->getCollection('authors');
		$relation = $posts->getRelation('author');
		self::assertInstanceOf(RelationSchemaResolverInterface::class, $relation);
		$link = $relation->resolveSchema();
		$index = new RecordStore();
		$post = $index->identify($posts->getKey(1));
		self::assertSame(Coverage::Unknown, $index->follow($post, $link)['coverage']);
		$index->ingest($posts, ['id' => 1, 'writer' => null]);
		self::assertSame(Coverage::Unknown, $index->follow($post, $link)['coverage']);
		$index->ingest($posts, ['id' => 1, 'area' => 'BR', 'writer' => null]);
		self::assertSame(['members' => [], 'coverage' => Coverage::Full], $index->follow($post, $link));
		$index->ingest($posts, ['id' => 1, 'writer' => 9]);
		self::assertSame(Coverage::Partial, $index->follow($post, $link)['coverage']);
		$author = $index->ingest($authors, ['id' => 8, 'region' => 'BR', 'code' => 9]);
		self::assertSame(['members' => [$author], 'coverage' => Coverage::Full], $index->follow($post, $link));
		$inverse = $authors->getRelation('posts');
		self::assertInstanceOf(RelationSchemaResolverInterface::class, $inverse);
		self::assertSame(['members' => [$index->getCurrent($post)], 'coverage' => Coverage::Partial], $index->follow($author, $inverse->resolveSchema()));
		$index->markCoverage(new RecordSlice($posts, ['area', 'writer'], ['BR', 9]), Coverage::Full);
		self::assertSame(['members' => [$index->getCurrent($post)], 'coverage' => Coverage::Full], $index->follow($author, $inverse->resolveSchema()));
		$index->transaction(static function (RecordStore $working) use ($index, $author, $inverse): void {
			$working->remove($author, rememberDeletion: true);
			self::assertSame(['members' => [], 'coverage' => Coverage::Unknown], $working->follow($author, $inverse->resolveSchema()));
			self::assertSame(Coverage::Full, $index->follow($author, $inverse->resolveSchema())['coverage']);
		});
		self::assertSame(Coverage::Unknown, $index->follow($author, $inverse->resolveSchema())['coverage']);

		$this->expectException(LogicException::class);
		$index->follow($author, $link);
	}

	public function testUndeclaredUniqueTargetOnlyHasPartialEvidence(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id')->field('id', 'int')->end();
		$items->field('parentCode', 'int');
		$items->field('code', 'int');
		$items->belongsTo('parent', 'items')->innerKey('parentCode')->outerKey('code');
		$registry = $definitions->build();
		$items = $registry->getCollection('items');
		$session = new Session(Database::sqliteMemory(), $registry);
		$item = $session->load($items, ['id' => 1, 'parentCode' => 9]);
		$parent = $session->load($items, ['id' => 2, 'code' => 9]);
		self::assertSame(['members' => [$parent], 'coverage' => Coverage::Partial], $session->navigate($items->getRelation('parent'), $item));
	}

	public function testFilteredAndDerivedSelectionsCannotBorrowFullMembership(): void
	{
		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id')->field('id', 'int')->end();
		$owners->hasMany('images', 'images')->innerKey('id')->outerKey('owner');
		$owners->hasMany('filtered', 'images')->innerKey('id')->outerKey('owner')->where(['id' => 16]);
		$owners->relation('latest', FirstOfManyRelation::class)->collection('images')->innerKey('id')->outerKey('owner');
		$owners->hasOne('only', 'images')->innerKey('id')->outerKey('owner');
		$definitions->collection('images')->primaryKey('id')->field('id', 'int')->end()->field('owner', 'int');
		$registry = $definitions->build();
		$session = new Session(Database::sqliteMemory(), $registry);
		$owners = $registry->getCollection('owners');
		$images = $registry->getCollection('images');
		$owner = $session->load($owners, ['id' => 1]);
		foreach ([14, 15, 16] as $id) {
			$session->load($images, ['id' => $id, 'owner' => 1]);
		}
		$session->recordStore->markCoverage(new RecordSlice($images, ['owner'], [1]), Coverage::Full);
		self::assertCount(3, $session->navigate($owners->getRelation('images'), $owner)['members']);
		foreach (['filtered', 'latest'] as $name) {
			self::assertSame(['members' => [], 'coverage' => Coverage::Unknown], $session->navigate($owners->getRelation($name), $owner));
		}
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('more than one target');
		$session->navigate($owners->getRelation('only'), $owner);
	}

	public function testCompletePivotSliceWithMissingTargetIsPartial(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$users->manyToMany('friends', 'users')->innerKey('id')->outerKey('id')
			->through('links')->innerKey('owner')->outerKey('friend');
		$definitions->collection('links')->primaryKey('id')->field('id', 'int')->end()
			->field('owner', 'int')->end()->field('friend', 'int');
		$registry = $definitions->build();
		$session = new Session(Database::sqliteMemory(), $registry);
		$users = $registry->getCollection('users');
		$links = $registry->getCollection('links');
		$relation = $users->getRelation('friends');
		$owner = $session->load($users, ['id' => 1]);
		$session->load($links, ['id' => 10, 'owner' => 1, 'friend' => 2]);
		$session->recordStore->markCoverage(new RecordSlice($links, ['owner'], [1]), Coverage::Full);
		self::assertSame(['members' => [], 'coverage' => Coverage::Partial], $session->navigate($relation, $owner));
		$session->load($links, ['id' => 11, 'owner' => 1, 'friend' => null]);
		$friend = $session->load($users, ['id' => 2]);
		self::assertSame(['members' => [$friend], 'coverage' => Coverage::Full], $session->navigate($relation, $owner));
	}
}

class ManagerChain extends BelongsToRelation implements RelationResultSourceInterface
{
	public function hasResultFilter(): bool
	{
		return false;
	}

	public function getResultRelation(): RelationInterface
	{
		return $this->getCollection()->getRelation($this->getMetadata('via'));
	}
}

final class DisconnectedChain extends ManagerChain
{
	public function getResultRelation(): RelationInterface
	{
		return $this->collectionLookup()->getCollection('teams')->getRelation('manager');
	}
}
