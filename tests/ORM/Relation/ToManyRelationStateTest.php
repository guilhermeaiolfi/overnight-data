<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\Schema\RelationLoadKnowledge;
use PHPUnit\Framework\TestCase;
use stdClass;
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

	public function testExposesOwnerRelationNameLoadKnowledgeAndState(): void
	{
		$owner = RecordState::new($this->users());

		$collection = ToManyRelationState::full(
			$owner,
			'posts',
		);

		self::assertSame($owner, $collection->getOwner());
		self::assertSame('posts', $collection->getRelationName());
		self::assertSame(RelationLoadKnowledge::Full, $collection->getLoadKnowledge());
		self::assertTrue($collection->isFullyLoaded());
	}

	public function testPartialFactoryMarksEmptyCollectionPartiallyLoadedWithoutPendingAdds(): void
	{
		$owner = RecordState::new($this->users());

		$collection = ToManyRelationState::partial($owner, 'posts');

		self::assertTrue($collection->isPartiallyLoaded());
		self::assertFalse($collection->isFullyLoaded());
		self::assertSame([], $collection->getItems());
		self::assertSame([], $collection->getAdded());
		self::assertFalse($collection->hasChanges());
	}

	public function testRejectsEmptyRelationName(): void
	{
		$this->expectException(StateException::class);

		new ToManyRelationState(RecordState::new($this->users()), '');
	}

	public function testConstructorRejectsNonRecordStateItems(): void
	{
		try {
			new ToManyRelationState(
				RecordState::new($this->users()),
				'posts',
				['not-an-object']
			);
			self::fail('Expected non-object item to be rejected.');
		} catch (StateException $exception) {
			self::assertStringContainsString('RecordState', $exception->getMessage());
		}

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('RecordState');

		new ToManyRelationState(
			RecordState::new($this->users()),
			'posts',
			[new stdClass()]
		);
	}

	public function testConstructorWithUnloadedStateAndInitialItemsPromotesToPartiallyLoaded(): void
	{
		$item = $this->item();

		$collection = $this->relatedCollection(items: [$item]);

		self::assertTrue($collection->isPartiallyLoaded());
		self::assertSame([$item], $collection->getItems());
	}

	public function testInitialItemsAreKnownButNotMarkedAdded(): void
	{
		$item = $this->item();

		$collection = $this->relatedCollection(fullyLoaded: true, items: [$item]);

		self::assertSame([$item], $collection->getItems());
		self::assertSame([], $collection->getAdded());
	}

	public function testDuplicateInitialItemsByObjectIdentityAreNotDuplicated(): void
	{
		$item = $this->item();

		$collection = $this->relatedCollection(fullyLoaded: true, items: [$item, $item]);

		self::assertSame([$item], $collection->getItems());
		self::assertSame(1, $collection->countKnown());
	}

	public function testAddingRecordToUnloadedCollectionIsAllowedAndMarksPartiallyLoaded(): void
	{
		$item = $this->item();
		$collection = $this->relatedCollection();

		$collection->add($item);

		self::assertTrue($collection->isPartiallyLoaded());
		self::assertSame([$item], $collection->getItems());
		self::assertSame([$item], $collection->getAdded());
	}

	public function testAddingRecordToPartiallyLoadedCollectionKeepsPartiallyLoadedState(): void
	{
		$existing = $this->item();
		$item = $this->item();
		$collection = new ToManyRelationState(
			RecordState::new($this->users()),
			'posts',
			[$existing],
		);

		$collection->add($item);

		self::assertTrue($collection->isPartiallyLoaded());
		self::assertSame([$existing, $item], $collection->getItems());
		self::assertSame([$item], $collection->getAdded());
	}

	public function testAddingRecordToFullyLoadedCollectionKeepsFullyLoadedState(): void
	{
		$item = $this->item();
		$collection = $this->relatedCollection(fullyLoaded: true);

		$collection->add($item);

		self::assertTrue($collection->isFullyLoaded());
		self::assertSame([$item], $collection->getItems());
		self::assertSame([$item], $collection->getAdded());
	}

	public function testAddingSameRecordTwiceIsNoOp(): void
	{
		$item = $this->item();
		$collection = $this->relatedCollection();

		$collection->add($item);
		$collection->add($item);

		self::assertSame([$item], $collection->getItems());
		self::assertSame([$item], $collection->getAdded());
	}

	public function testRemovingKnownLoadedRecordRemovesItFromKnownItemsAndRecordsRemoval(): void
	{
		$item = $this->item();
		$collection = $this->relatedCollection(fullyLoaded: true, items: [$item]);

		$collection->remove($item);

		self::assertFalse($collection->contains($item));
		self::assertSame([], $collection->getItems());
		self::assertSame([$item], $collection->getRemoved());
	}

	public function testRemovingNewlyAddedRecordCancelsAdditionAndDoesNotRecordRemoval(): void
	{
		$item = $this->item();
		$collection = $this->relatedCollection();

		$collection->add($item);
		$collection->remove($item);

		self::assertSame([], $collection->getItems());
		self::assertSame([], $collection->getAdded());
		self::assertSame([], $collection->getRemoved());
	}

	public function testAddingRemovedBaselineRecordCancelsRemovalAndDoesNotMarkAddition(): void
	{
		$item = $this->item();
		$collection = $this->relatedCollection(fullyLoaded: true, items: [$item]);

		$collection->remove($item);
		$collection->add($item);

		self::assertSame([$item], $collection->getItems());
		self::assertSame([], $collection->getAdded());
		self::assertSame([], $collection->getRemoved());
		self::assertFalse($collection->hasChanges());
	}

	public function testRemovingUnknownRecordRecordsExplicitRemovalIntent(): void
	{
		$item = $this->item();
		$collection = $this->relatedCollection();

		$collection->remove($item);

		self::assertSame([], $collection->getItems());
		self::assertSame([$item], $collection->getRemoved());
	}

	public function testRemovingFromUnloadedCollectionDoesNotMarkFullyLoadedOrEmptyDatabaseSet(): void
	{
		$item = $this->item();
		$collection = $this->relatedCollection();

		$collection->remove($item);

		self::assertTrue($collection->isUnloaded());
		self::assertFalse($collection->isFullyLoaded());
		self::assertTrue($collection->isEmptyKnown());
		self::assertSame([$item], $collection->getRemoved());
	}

	public function testMarkFullyLoadedSetsFullStateButPreservesChanges(): void
	{
		$added = $this->item();
		$removed = $this->item();
		$collection = $this->relatedCollection();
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
		$added = $this->item();
		$collection = $this->relatedCollection();

		$collection->add($added);

		self::assertTrue($collection->hasChanges());
		self::assertSame([$added], $collection->getAdded());
		self::assertSame([], $collection->getRemoved());
	}

	public function testHasChangesIsTrueWhenRemovedIntentExists(): void
	{
		$removed = $this->item();
		$collection = $this->relatedCollection();

		$collection->remove($removed);

		self::assertTrue($collection->hasChanges());
		self::assertSame([], $collection->getAdded());
		self::assertSame([$removed], $collection->getRemoved());
	}

	public function testAccessorsExposeAddedAndRemovedRecords(): void
	{
		$added = $this->item();
		$removed = $this->item();
		$collection = $this->relatedCollection();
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
		$known = $this->item();
		$removed = $this->item();
		$collection = $this->relatedCollection(fullyLoaded: true);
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

	public function testStateHashRemainsStableAcrossMarkCleanAndPreservesMemberIdentity(): void
	{
		$posts = $this->posts();
		$item = RecordState::new($posts, ['title' => 'Draft']);
		$initialHash = $item->getStateHash();
		$collection = new ToManyRelationState(RecordState::new($this->users()), 'posts');
		$collection->add($item);
		self::assertFalse($collection->hasBaselineItem($item));

		$collection->clearChanges();
		self::assertTrue($collection->hasBaselineItem($item));

		$item->markClean($posts->getKey(7));
		self::assertSame($initialHash, $item->getStateHash());
		self::assertTrue($collection->hasBaselineItem($item));

		$collection->remove($item);
		self::assertSame([$item], $collection->getRemoved());
		$collection->add($item);
		self::assertSame([], $collection->getRemoved());
		self::assertSame([], $collection->getAdded());
		self::assertFalse($collection->hasChanges());
	}

	public function testReplaceRequiresFullyLoadedAndDiffsAdditionsAndRemovals(): void
	{
		$first = $this->item();
		$second = $this->item();
		$third = $this->item();

		$full = $this->relatedCollection(fullyLoaded: true, items: [$first, $second]);
		self::assertSame([$first, $second], $full->getBaselineItems());

		$full->replace([$second, $third]);

		self::assertSame([$second, $third], $full->getItems());
		self::assertSame([$third], $full->getAdded());
		self::assertSame([$first], $full->getRemoved());

		$partial = $this->relatedCollection(items: [$first]);
		$this->expectException(StateException::class);
		$this->expectExceptionMessage('not fully loaded');
		$partial->replace([$first]);
	}

	public function testMergeBaselinePromotesKnowledgeAndPreservesPendingEdits(): void
	{
		$first = $this->item();
		$second = $this->item();
		$added = $this->item();

		$collection = $this->relatedCollection();
		$collection->add($added);
		$collection->remove($first);

		// Unknown load knowledge leaves state untouched.
		$collection->mergeBaseline([$first], RelationLoadKnowledge::Unknown);
		self::assertFalse($collection->isFullyLoaded());
		self::assertSame([$added], $collection->getItems());

		// Partial load merges baseline items without restoring pending removals.
		$collection->mergeBaseline([$first], RelationLoadKnowledge::Partial);
		self::assertTrue($collection->isPartiallyLoaded());
		self::assertSame([$first], $collection->getBaselineItems());
		self::assertSame([$added], $collection->getItems());
		self::assertSame([$added], $collection->getAdded());
		self::assertSame([$first], $collection->getRemoved());

		// Full load promotes to full while keeping pending adds and removes.
		$collection->mergeBaseline([$first, $second], RelationLoadKnowledge::Full);
		self::assertTrue($collection->isFullyLoaded());
		self::assertSame([$first, $second], $collection->getBaselineItems());
		self::assertSame([$second, $added], $collection->getItems());
		self::assertSame([$added], $collection->getAdded());
		self::assertSame([$first], $collection->getRemoved());

		// Already-full with pending changes ignores subsequent full merges.
		$collection->mergeBaseline([$this->item()], RelationLoadKnowledge::Full);
		self::assertSame([$first, $second], $collection->getBaselineItems());
		self::assertSame([$second, $added], $collection->getItems());

		// Already-full ignores partial merges both with pending changes and when clean.
		$collection->mergeBaseline([$this->item()], RelationLoadKnowledge::Partial);
		self::assertSame([$first, $second], $collection->getBaselineItems());
		self::assertSame([$second, $added], $collection->getItems());

		$cleanFull = $this->relatedCollection(fullyLoaded: true, items: [$first]);
		$cleanFull->mergeBaseline([$second], RelationLoadKnowledge::Partial);
		self::assertSame([$first], $cleanFull->getBaselineItems());
		self::assertSame([$first], $cleanFull->getItems());
	}

	/**
	 * @param list<RecordState> $items
	 */
	private function relatedCollection(
		bool $fullyLoaded = false,
		array $items = [],
	): ToManyRelationState {
		if ($fullyLoaded) {
			return ToManyRelationState::full(RecordState::new($this->users()), 'posts', $items);
		}

		return new ToManyRelationState(RecordState::new($this->users()), 'posts', $items);
	}

	private function item(): RecordState
	{
		return RecordState::new($this->posts());
	}
}
