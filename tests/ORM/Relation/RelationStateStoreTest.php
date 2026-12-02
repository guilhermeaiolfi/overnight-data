<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\Schema\RelationLoadKnowledge;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class RelationStateStoreTest extends TestCase
{
	use OrmFixture;

	public function testStoresAndRetrievesToManyRelationState(): void
	{
		$owner = RecordState::new($this->users());
		$collection = $this->relatedCollection($owner, 'posts');
		$store = new RelationStateStore();

		$store->add($collection);

		self::assertTrue($store->has($owner, 'posts'));
		self::assertSame($collection, $store->get($owner, 'posts'));
	}

	public function testStoresAndRetrievesToOneRelationState(): void
	{
		$owner = RecordState::new($this->users());
		$reference = $this->relatedReference($owner, 'author');
		$store = new RelationStateStore();

		$store->add($reference);

		self::assertTrue($store->has($owner, 'author'));
		self::assertSame($reference, $store->get($owner, 'author'));
	}

	public function testAddingSameInstanceTwiceIsIdempotentForToManyState(): void
	{
		$collection = $this->relatedCollection(RecordState::new($this->users()), 'posts');
		$store = new RelationStateStore();

		$store->add($collection);
		$store->add($collection);

		self::assertSame([$collection], $store->getAll());
	}

	public function testAddingSameInstanceTwiceIsIdempotentForToOneState(): void
	{
		$reference = $this->relatedReference(RecordState::new($this->users()), 'author');
		$store = new RelationStateStore();

		$store->add($reference);
		$store->add($reference);

		self::assertSame([$reference], $store->getAll());
	}

	public function testAddingDifferentToManyStateForSameOwnerAndRelationThrows(): void
	{
		$owner = RecordState::new($this->users());
		$store = new RelationStateStore();
		$store->add($this->relatedCollection($owner, 'posts'));

		$this->expectException(StateException::class);

		$store->add($this->relatedCollection($owner, 'posts'));
	}

	public function testAddingDifferentToOneStateForSameOwnerAndRelationThrows(): void
	{
		$owner = RecordState::new($this->users());
		$store = new RelationStateStore();
		$store->add($this->relatedReference($owner, 'author'));

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('already tracked');
		$this->expectExceptionMessage('author');

		$store->add($this->relatedReference($owner, 'author'));
	}

	public function testSameOwnerAndRelationCannotBeTrackedAsBothToManyAndToOne(): void
	{
		$owner = RecordState::new($this->users());
		$store = new RelationStateStore();
		$store->add($this->relatedCollection($owner, 'posts'));

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('already tracked');
		$this->expectExceptionMessage('posts');

		$store->add($this->relatedReference($owner, 'posts'));
	}

	public function testGetAllPreservesInsertionOrder(): void
	{
		$first = $this->relatedCollection(RecordState::new($this->users()), 'posts');
		$second = $this->relatedReference(RecordState::new($this->users()), 'author');
		$store = new RelationStateStore();

		$store->add($first);
		$store->add($second);

		self::assertSame([$first, $second], $store->getAll());
	}

	public function testGetChangedReturnsOnlyStatesWithChanges(): void
	{
		$unchangedCollection = $this->relatedCollection(RecordState::new($this->users()), 'posts');
		$changedCollection = $this->relatedCollection(RecordState::new($this->users()), 'comments');
		$changedCollection->add(new stdClass());
		$unchangedReference = $this->relatedReference(RecordState::new($this->users()), 'author');
		$changedReference = $this->relatedReference(RecordState::new($this->users()), 'profile');
		$changedReference->set(new stdClass());
		$store = new RelationStateStore();

		$store->add($unchangedCollection);
		$store->add($changedCollection);
		$store->add($unchangedReference);
		$store->add($changedReference);

		self::assertSame([$changedCollection, $changedReference], $store->getChanged());
	}

	public function testRemoveAndClearWork(): void
	{
		$owner = RecordState::new($this->users());
		$first = $this->relatedCollection($owner, 'posts');
		$second = $this->relatedReference(RecordState::new($this->users()), 'author');
		$store = new RelationStateStore();
		$store->add($first);
		$store->add($second);

		$store->remove($owner, 'posts');

		self::assertFalse($store->has($owner, 'posts'));
		self::assertSame([$second], $store->getAll());

		$store->clear();

		self::assertSame([], $store->getAll());
	}

	public function testEmptyRelationNameIsRejected(): void
	{
		$owner = RecordState::new($this->users());
		$store = new RelationStateStore();
		$store->add($this->relatedCollection($owner, 'posts'));

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('Relation name cannot be empty.');

		$store->has($owner, '');
	}

	public function testGetOrCreateCreatesAndReusesToMany(): void
	{
		$owner = RecordState::new($this->users());
		$store = new RelationStateStore();
		$schema = $this->postSchema();

		$first = $store->getOrCreate($owner, 'posts', RelationCardinality::MANY, $schema);
		$second = $store->getOrCreate($owner, 'posts', RelationCardinality::MANY, $schema);

		self::assertInstanceOf(ToManyRelationState::class, $first);
		self::assertSame($first, $second);
	}

	public function testGetOrCreateRejectsIncompatibleCardinality(): void
	{
		$owner = RecordState::new($this->users());
		$store = new RelationStateStore();
		$schema = $this->postSchema();
		$store->getOrCreate($owner, 'profile', RelationCardinality::SINGLE, $schema);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('incompatible cardinality');

		$store->getOrCreate($owner, 'profile', RelationCardinality::MANY, $schema);
	}

	public function testMergeManyBaselineCreatesUpgradesAndRejectsIncompatibleCardinality(): void
	{
		$owner = RecordState::new($this->users());
		$store = new RelationStateStore();
		$schema = $this->postSchema();
		$first = new stdClass();
		$second = new stdClass();

		$created = $store->mergeManyBaseline($owner, 'posts', $schema, [$first], RelationLoadKnowledge::Partial);
		self::assertTrue($created->isPartiallyLoaded());
		self::assertSame([$first], $created->getBaselineItems());

		$merged = $store->mergeManyBaseline($owner, 'posts', $schema, [$first, $second], RelationLoadKnowledge::Full);
		self::assertSame($created, $merged);
		self::assertTrue($merged->isFullyLoaded());
		self::assertSame([$first, $second], $merged->getBaselineItems());

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('incompatible cardinality');
		$store->mergeOneBaseline($owner, 'posts', $schema, null, true);
	}

	public function testMergeOneBaselineCreatesUpgradesAndRejectsIncompatibleCardinality(): void
	{
		$owner = RecordState::new($this->users());
		$store = new RelationStateStore();
		$schema = $this->postSchema();
		$profile = new stdClass();

		$created = $store->mergeOneBaseline($owner, 'profile', $schema, null, false);
		self::assertTrue($created->isUnloaded());
		self::assertFalse($created->isBaselineKnown());

		$merged = $store->mergeOneBaseline($owner, 'profile', $schema, $profile, true);
		self::assertSame($created, $merged);
		self::assertTrue($merged->isBaselineKnown());
		self::assertSame($profile, $merged->getBaselineTarget());

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('incompatible cardinality');
		$store->mergeManyBaseline($owner, 'profile', $schema, [], RelationLoadKnowledge::Full);
	}

	private function relatedCollection(RecordState $owner, string $relationName): ToManyRelationState
	{
		return new ToManyRelationState($owner, $relationName, $this->postSchema());
	}

	private function relatedReference(RecordState $owner, string $relationName): ToOneRelationState
	{
		return new ToOneRelationState($owner, $relationName, $this->postSchema());
	}
}
