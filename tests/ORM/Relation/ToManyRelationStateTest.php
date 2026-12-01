<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToManyRelationState;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class ToManyRelationStateTest extends TestCase
{
	use OrmFixture;

	public function testCreatesUnloadedCollectionByDefault(): void
	{
		$collection = $this->relatedCollection();

		self::assertTrue($collection->isUnloaded());
		self::assertFalse($collection->isPartiallyLoaded());
		self::assertFalse($collection->isFullyLoaded());
	}

	public function testExposesOwnerRelationNameRelatedSchemaAndState(): void
	{
		$owner = RecordState::new($this->users());
		$schema = $this->postSchema();

		$collection = ToManyRelationState::full(
			$owner,
			'posts',
			$schema
		);

		self::assertSame($owner, $collection->getOwner());
		self::assertSame('posts', $collection->getRelationName());
		self::assertSame($schema, $collection->getRelatedSchema());
		self::assertTrue($collection->isFullyLoaded());
	}

	public function testPartialFactoryMarksEmptyCollectionPartiallyLoadedWithoutPendingAdds(): void
	{
		$owner = RecordState::new($this->users());
		$schema = $this->postSchema();

		$collection = ToManyRelationState::partial($owner, 'posts', $schema);

		self::assertTrue($collection->isPartiallyLoaded());
		self::assertFalse($collection->isFullyLoaded());
		self::assertSame([], $collection->getItems());
		self::assertSame([], $collection->getAdded());
		self::assertFalse($collection->hasChanges());
	}

	public function testRejectsEmptyRelationName(): void
	{
		$this->expectException(StateException::class);

		new ToManyRelationState(RecordState::new($this->users()), '', $this->postSchema());
	}

	public function testConstructorRejectsNonRecordStateItems(): void
	{
		$this->expectException(StateException::class);

		new ToManyRelationState(
			RecordState::new($this->users()),
			'posts',
			$this->postSchema(),
			['not-a-record'],
		);
	}

	public function testConstructorWithUnloadedStateAndInitialItemsPromotesToPartiallyLoaded(): void
	{
		$item = $this->postRecord();

		$collection = $this->relatedCollection(items: [$item]);

		self::assertTrue($collection->isPartiallyLoaded());
		self::assertSame([$item], $collection->getItems());
	}

	public function testInitialItemsAreKnownButNotMarkedAdded(): void
	{
		$item = $this->postRecord();

		$collection = $this->relatedCollection(fullyLoaded: true, items: [$item]);

		self::assertSame([$item], $collection->getItems());
		self::assertSame([], $collection->getAdded());
	}

	public function testDuplicateInitialItemsByIdentityAreNotDuplicated(): void
	{
		$item = $this->postRecord();

		$collection = $this->relatedCollection(fullyLoaded: true, items: [$item, $item]);

		self::assertSame([$item], $collection->getItems());
		self::assertSame(1, $collection->countKnown());
	}

	public function testAddingRecordToUnloadedCollectionIsAllowedAndMarksPartiallyLoaded(): void
	{
		$item = $this->postRecord();
		$collection = $this->relatedCollection();

		$collection->add($item);

		self::assertTrue($collection->isPartiallyLoaded());
		self::assertSame([$item], $collection->getItems());
		self::assertSame([$item], $collection->getAdded());
	}

	public function testAddingRecordToPartiallyLoadedCollectionKeepsPartiallyLoadedState(): void
	{
		$existing = $this->postRecord();
		$item = $this->postRecord();
		$collection = new ToManyRelationState(
			RecordState::new($this->users()),
			'posts',
			$this->postSchema(),
			[$existing],
		);

		$collection->add($item);

		self::assertTrue($collection->isPartiallyLoaded());
		self::assertSame([$existing, $item], $collection->getItems());
		self::assertSame([$item], $collection->getAdded());
	}

	public function testAddingRecordToFullyLoadedCollectionKeepsFullyLoadedState(): void
	{
		$item = $this->postRecord();
		$collection = $this->relatedCollection(fullyLoaded: true);

		$collection->add($item);

		self::assertTrue($collection->isFullyLoaded());
		self::assertSame([$item], $collection->getItems());
		self::assertSame([$item], $collection->getAdded());
	}

	public function testAddingSameRecordTwiceIsNoOp(): void
	{
		$item = $this->postRecord();
		$collection = $this->relatedCollection();

		$collection->add($item);
		$collection->add($item);

		self::assertSame([$item], $collection->getItems());
		self::assertSame([$item], $collection->getAdded());
	}

	public function testRemovingKnownLoadedRecordRemovesItFromKnownItemsAndRecordsRemoval(): void
	{
		$item = $this->postRecord();
		$collection = $this->relatedCollection(fullyLoaded: true, items: [$item]);

		$collection->remove($item);

		self::assertFalse($collection->contains($item));
		self::assertSame([], $collection->getItems());
		self::assertSame([$item], $collection->getRemoved());
	}

	public function testRemovingNewlyAddedRecordCancelsAdditionAndDoesNotRecordRemoval(): void
	{
		$item = $this->postRecord();
		$collection = $this->relatedCollection();

		$collection->add($item);
		$collection->remove($item);

		self::assertSame([], $collection->getItems());
		self::assertSame([], $collection->getAdded());
		self::assertSame([], $collection->getRemoved());
	}

	public function testAddingRemovedBaselineRecordCancelsRemovalAndDoesNotMarkAddition(): void
	{
		$item = $this->postRecord();
		$collection = $this->relatedCollection(fullyLoaded: true, items: [$item]);

		$collection->remove($item);
		$collection->add($item);

		self::assertSame([$item], $collection->getItems());
		self::assertSame([], $collection->getAdded());
		self::assertSame([], $collection->getRemoved());
		self::assertFalse($collection->hasChanges());
	}

	public function testRemovingUnknownMemberOnHasManyThrowsStateException(): void
	{
		$collection = $this->relatedCollection();

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("has-many relation 'posts'");

		$collection->remove($this->postRecord());
	}

	public function testRemovingUnknownMemberTwiceOnHasManyIsIdempotentOnceRemovedFromKnownBaseline(): void
	{
		$item = $this->postRecord();
		$collection = $this->relatedCollection(items: [$item]);

		$collection->remove($item);
		$collection->remove($item);

		self::assertSame([$item], $collection->getRemoved());
	}

	public function testRemovingUnknownMemberOnM2MRecordsExplicitRemovalIntentWithoutMarkingFull(): void
	{
		[$users, $tags] = $this->usersWithM2M();
		$item = RecordState::clean($tags->getKey(3), ['id' => 3]);
		$collection = new ToManyRelationState(RecordState::new($users), 'tags', $this->postSchema());

		$collection->remove($item);

		self::assertTrue($collection->isUnloaded());
		self::assertFalse($collection->isFullyLoaded());
		self::assertTrue($collection->isEmptyKnown());
		self::assertSame([$item], $collection->getRemoved());
	}

	public function testMarkFullyLoadedSetsFullStateButPreservesChanges(): void
	{
		[$users, $tags] = $this->usersWithM2M();
		$added = RecordState::new($tags);
		$removed = RecordState::clean($tags->getKey(3), ['id' => 3]);
		$collection = new ToManyRelationState(RecordState::new($users), 'tags', $this->postSchema());
		$collection->add($added);
		$collection->remove($removed);

		$collection->markFullyLoaded();

		self::assertTrue($collection->isFullyLoaded());
		self::assertSame([$added], $collection->getAdded());
		self::assertSame([$removed], $collection->getRemoved());
	}

	public function testMarkPartiallyLoadedSetsPartialState(): void
	{
		$collection = $this->relatedCollection();

		$collection->markPartiallyLoaded();

		self::assertTrue($collection->isPartiallyLoaded());
	}

	public function testMarkPartiallyLoadedDoesNotDowngradeFullyLoadedState(): void
	{
		$collection = $this->relatedCollection(fullyLoaded: true);

		$collection->markPartiallyLoaded();

		self::assertTrue($collection->isFullyLoaded());
	}

	public function testHasChangesIsTrueWhenAddedIntentExists(): void
	{
		$added = $this->postRecord();
		$collection = $this->relatedCollection();

		$collection->add($added);

		self::assertTrue($collection->hasChanges());
		self::assertSame([$added], $collection->getAdded());
		self::assertSame([], $collection->getRemoved());
	}

	public function testHasChangesIsTrueWhenRemovedIntentExists(): void
	{
		$removed = $this->postRecord();
		$collection = $this->relatedCollection(items: [$removed]);

		$collection->remove($removed);

		self::assertTrue($collection->hasChanges());
		self::assertSame([], $collection->getAdded());
		self::assertSame([$removed], $collection->getRemoved());
	}

	public function testAccessorsExposeAddedAndRemovedRecords(): void
	{
		$added = $this->postRecord();
		$removed = $this->postRecord();
		$collection = $this->relatedCollection(items: [$removed]);
		$collection->add($added);
		$collection->remove($removed);

		self::assertTrue($collection->hasChanges());
		self::assertSame([$added], $collection->getAdded());
		self::assertSame([$removed], $collection->getRemoved());
	}

	public function testHasChangesIsFalseWhenNoAddedOrRemovedIntentExists(): void
	{
		self::assertFalse($this->relatedCollection()->hasChanges());
	}

	public function testClearChangesClearsAddedAndRemovedButKeepsKnownItems(): void
	{
		$known = $this->postRecord();
		$removed = $this->postRecord();
		$collection = $this->relatedCollection(fullyLoaded: true, items: [$removed]);
		$collection->add($known);
		$collection->remove($removed);

		$collection->clearChanges();

		self::assertSame([$known], $collection->getItems());
		self::assertSame([], $collection->getAdded());
		self::assertSame([], $collection->getRemoved());
		self::assertFalse($collection->hasChanges());
		self::assertTrue($collection->isFullyLoaded());
	}

	public function testIsEmptyKnownOnlyDescribesInMemoryItemsNotDatabaseEmptiness(): void
	{
		$collection = $this->relatedCollection();

		self::assertTrue($collection->isUnloaded());
		self::assertTrue($collection->isEmptyKnown());
	}

	public function testRelatedSchemaReturnsReusableTemplateAndIsNotMutatedByAddOrRemove(): void
	{
		$schema = $this->postSchema();
		$item = $this->postRecord();
		$collection = new ToManyRelationState(RecordState::new($this->users()), 'posts', $schema);

		$collection->add($item);
		$collection->remove($item);

		self::assertSame($schema, $collection->getRelatedSchema());
		self::assertSame('posts', $schema->getField('title')->getCollectionName());
	}

	/**
	 * @param list<RecordState> $items
	 */
	private function relatedCollection(
		bool $fullyLoaded = false,
		array $items = [],
	): ToManyRelationState {
		if ($fullyLoaded) {
			return ToManyRelationState::full(RecordState::new($this->users()), 'posts', $this->postSchema(), $items);
		}

		return new ToManyRelationState(RecordState::new($this->users()), 'posts', $this->postSchema(), $items);
	}

	private function postRecord(): RecordState
	{
		return RecordState::new($this->posts());
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function usersWithM2M(): array
	{
		$registry = new Registry();
		$tags = $registry->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$registry->collection('user_tag')->field('user_id', 'int')->end()->field('tag_id', 'int')->end()->end();
		$users = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();

		return [$users, $tags];
	}
}
