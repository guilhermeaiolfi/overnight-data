<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToOneRelationState;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class ToOneRelationStateTest extends TestCase
{
	use OrmFixture;

	public function testConstructorStoresOwnerRelationNameRelatedSchemaBaselineTargetAndCurrentTarget(): void
	{
		$owner = RecordState::new($this->users());
		$schema = $this->postSchema();
		$target = $this->postRecord();

		$reference = new ToOneRelationState($owner, 'author', $schema, $target);

		self::assertSame($owner, $reference->getOwner());
		self::assertSame('author', $reference->getRelationName());
		self::assertSame($schema, $reference->getRelatedSchema());
		self::assertSame($target, $reference->getBaselineTarget());
		self::assertSame($target, $reference->getTarget());
	}

	public function testRejectsEmptyRelationName(): void
	{
		$this->expectException(StateException::class);

		new ToOneRelationState(RecordState::new($this->users()), '', $this->postSchema());
	}

	public function testSetChangesCurrentTarget(): void
	{
		$target = $this->postRecord();
		$reference = $this->reference();

		$reference->set($target);

		self::assertSame($target, $reference->getTarget());
	}

	public function testClearSetsCurrentTargetToNull(): void
	{
		$reference = $this->reference($this->postRecord());

		$reference->clear();

		self::assertNull($reference->getTarget());
	}

	public function testHasTargetReflectsCurrentTarget(): void
	{
		$reference = $this->reference();

		self::assertFalse($reference->hasTarget());

		$reference->set($this->postRecord());

		self::assertTrue($reference->hasTarget());
	}

	public function testHasChangesIsFalseForNullToNull(): void
	{
		self::assertFalse($this->reference()->hasChanges());
	}

	public function testHasChangesIsFalseForSameRecord(): void
	{
		$target = $this->postRecord();

		self::assertFalse($this->reference($target)->hasChanges());
	}

	public function testHasChangesIsTrueForNullToRecord(): void
	{
		$reference = $this->reference();

		$reference->set($this->postRecord());

		self::assertTrue($reference->hasChanges());
	}

	public function testHasChangesIsTrueForRecordToNull(): void
	{
		$reference = $this->reference($this->postRecord());

		$reference->clear();

		self::assertTrue($reference->hasChanges());
	}

	public function testHasChangesIsTrueForRecordToDifferentRecord(): void
	{
		$reference = $this->reference($this->postRecord());

		$reference->set($this->postRecord());

		self::assertTrue($reference->hasChanges());
	}

	public function testClearChangesRefreshesBaselineToCurrent(): void
	{
		$target = $this->postRecord();
		$reference = $this->reference();
		$reference->set($target);

		$reference->clearChanges();

		self::assertSame($target, $reference->getBaselineTarget());
		self::assertFalse($reference->hasChanges());
	}

	public function testCleanOwnerStartsUnloadedWhenTargetIsOmittedAndKnownMarksBaselineKnown(): void
	{
		$users = $this->users();
		$owner = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$unloaded = new ToOneRelationState($owner, 'author', $this->postSchema());
		$knownEmpty = ToOneRelationState::known($owner, 'author', $this->postSchema());

		self::assertTrue($unloaded->isUnloaded());
		self::assertFalse($unloaded->isBaselineKnown());
		self::assertFalse($knownEmpty->isUnloaded());
		self::assertTrue($knownEmpty->isBaselineKnown());

		$unloaded->clear();
		self::assertTrue($unloaded->hasChanges());
		$unloaded->clearChanges();
		self::assertTrue($unloaded->isBaselineKnown());
		self::assertFalse($unloaded->hasChanges());
	}

	public function testMergeLoadedBaselineUpgradesUnloadedStateAndPreservesPendingEdit(): void
	{
		$users = $this->users();
		$posts = $this->posts();
		$owner = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$baseline = RecordState::clean($posts->getKey(10), ['id' => 10, 'title' => 'Loaded']);
		$pending = RecordState::clean($posts->getKey(11), ['id' => 11, 'title' => 'Pending']);

		$state = new ToOneRelationState($owner, 'author', $this->postSchema());
		$state->mergeLoadedBaseline(null, false);
		self::assertTrue($state->isUnloaded());

		$state->mergeLoadedBaseline($baseline, true);
		self::assertTrue($state->isBaselineKnown());
		self::assertSame($baseline, $state->getBaselineTarget());
		self::assertSame($baseline, $state->getTarget());
		self::assertFalse($state->hasChanges());

		$state->set($pending);
		$state->mergeLoadedBaseline($this->postRecord(), true);
		self::assertSame($baseline, $state->getBaselineTarget());
		self::assertSame($pending, $state->getTarget());
		self::assertTrue($state->hasChanges());
	}

	public function testSnapshotRestoresExactBaselineTargetKnowledgeAndAssignedFlag(): void
	{
		$users = $this->users();
		$owner = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$state = new ToOneRelationState($owner, 'author', $this->postSchema());
		$snapshot = $state->createSnapshot();

		$state->mergeLoadedBaseline($this->postRecord(), true);
		$state->set($this->postRecord());
		$state->restoreSnapshot($snapshot);

		self::assertTrue($state->isUnloaded());
		self::assertNull($state->getBaselineTarget());
		self::assertNull($state->getTarget());
		self::assertFalse($state->hasChanges());
	}

	public function testGetRelatedSchemaReturnsExactSchemaInstance(): void
	{
		$schema = $this->postSchema();

		self::assertSame($schema, (new ToOneRelationState(RecordState::new($this->users()), 'author', $schema))->getRelatedSchema());
	}

	private function reference(?RecordState $target = null): ToOneRelationState
	{
		return new ToOneRelationState(RecordState::new($this->users()), 'author', $this->postSchema(), $target);
	}

	private function postRecord(): RecordState
	{
		return RecordState::new($this->posts());
	}
}
