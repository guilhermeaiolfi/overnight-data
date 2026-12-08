<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\Schema\RelationLoadKnowledge;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class ToOneRelationStateTest extends TestCase
{
	use OrmFixture;

	public function testConstructorStoresOwnerRelationNameBaselineTargetAndCurrentTarget(): void
	{
		$owner = RecordState::new($this->users());
		$target = $this->targetRecord();

		$reference = new ToOneRelationState($owner, 'author', $target);

		self::assertSame($owner, $reference->getOwner());
		self::assertSame('author', $reference->getRelationName());
		self::assertSame(RelationLoadKnowledge::Full, $reference->getLoadKnowledge());
		self::assertSame($target, $reference->getBaselineTarget());
		self::assertSame($target, $reference->getTarget());
	}

	public function testRejectsEmptyRelationName(): void
	{
		$this->expectException(StateException::class);

		new ToOneRelationState(RecordState::new($this->users()), '');
	}

	public function testSetChangesCurrentTarget(): void
	{
		$target = $this->targetRecord();
		$reference = $this->reference();

		$reference->set($target);

		self::assertSame($target, $reference->getTarget());
	}

	public function testClearSetsCurrentTargetToNull(): void
	{
		$reference = $this->reference($this->targetRecord());

		$reference->clear();

		self::assertNull($reference->getTarget());
	}

	public function testHasTargetReflectsCurrentTarget(): void
	{
		$reference = $this->reference();

		self::assertFalse($reference->hasTarget());

		$reference->set($this->targetRecord());

		self::assertTrue($reference->hasTarget());
	}

	public function testHasChangesIsFalseForNullToNull(): void
	{
		self::assertFalse($this->reference()->hasChanges());
	}

	public function testHasChangesIsFalseForSameObject(): void
	{
		$target = $this->targetRecord();

		self::assertFalse($this->reference($target)->hasChanges());
	}

	public function testHasChangesIsTrueForNullToObject(): void
	{
		$reference = $this->reference();

		$reference->set($this->targetRecord());

		self::assertTrue($reference->hasChanges());
	}

	public function testHasChangesIsTrueForObjectToNull(): void
	{
		$reference = $this->reference($this->targetRecord());

		$reference->clear();

		self::assertTrue($reference->hasChanges());
	}

	public function testHasChangesIsTrueForObjectToDifferentObject(): void
	{
		$reference = $this->reference($this->targetRecord());

		$reference->set($this->targetRecord());

		self::assertTrue($reference->hasChanges());
	}

	public function testClearChangesRefreshesBaselineToCurrent(): void
	{
		$target = $this->targetRecord();
		$reference = $this->reference();
		$reference->set($target);

		$reference->clearChanges();

		self::assertSame($target, $reference->getBaselineTarget());
		self::assertFalse($reference->hasChanges());
	}

	public function testExistingOwnerWithoutTargetStartsUnloadedAndClearMarksPendingChange(): void
	{
		$users = $this->users();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$unloaded = new ToOneRelationState($owner, 'profile');

		self::assertTrue($unloaded->isUnloaded());
		self::assertFalse($unloaded->isBaselineKnown());
		self::assertSame(RelationLoadKnowledge::Unknown, $unloaded->getLoadKnowledge());
		self::assertFalse($unloaded->hasChanges());

		$unloaded->clear();

		self::assertTrue($unloaded->hasChanges());
		self::assertNull($unloaded->getTarget());

		$unloaded->clearChanges();

		self::assertFalse($unloaded->hasChanges());
		self::assertTrue($unloaded->isBaselineKnown());
		self::assertSame(RelationLoadKnowledge::Full, $unloaded->getLoadKnowledge());
		self::assertFalse($unloaded->isUnloaded());
	}

	public function testKnownFactoryMarksEmptyExistingOwnerBaselineKnown(): void
	{
		$users = $this->users();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$reference = ToOneRelationState::known($owner, 'profile');

		self::assertFalse($reference->isUnloaded());
		self::assertTrue($reference->isBaselineKnown());
		self::assertSame(RelationLoadKnowledge::Full, $reference->getLoadKnowledge());
		self::assertNull($reference->getBaselineTarget());
		self::assertFalse($reference->hasChanges());
	}

	public function testMergeBaselineUpgradesUnknownAndPreservesPendingEdits(): void
	{
		$users = $this->users();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$loadedTarget = $this->targetRecord();
		$pendingTarget = $this->targetRecord();

		// Unloaded & unchanged: unknown merge is ignored; known merge populates baseline and current target.
		$unchanged = new ToOneRelationState($owner, 'profile');
		$unchanged->mergeBaseline(null, false);
		self::assertFalse($unchanged->isBaselineKnown());

		$unchanged->mergeBaseline($loadedTarget, true);
		self::assertTrue($unchanged->isBaselineKnown());
		self::assertSame($loadedTarget, $unchanged->getBaselineTarget());
		self::assertSame($loadedTarget, $unchanged->getTarget());
		self::assertFalse($unchanged->hasChanges());

		// Unloaded with pending edit: merge fills baselineTarget without overwriting pending target.
		$edited = new ToOneRelationState($owner, 'profile');
		$edited->set($pendingTarget);
		$edited->mergeBaseline($loadedTarget, true);
		self::assertTrue($edited->isBaselineKnown());
		self::assertSame($loadedTarget, $edited->getBaselineTarget());
		self::assertSame($pendingTarget, $edited->getTarget());
		self::assertTrue($edited->hasChanges());

		// Already-known baseline with pending edit: subsequent merge does not overwrite baselineTarget.
		$edited->mergeBaseline($this->targetRecord(), true);
		self::assertSame($loadedTarget, $edited->getBaselineTarget());
		self::assertSame($pendingTarget, $edited->getTarget());
	}

	private function reference(?RecordState $target = null): ToOneRelationState
	{
		return new ToOneRelationState(RecordState::new($this->users()), 'author', $target);
	}

	private function targetRecord(): RecordState
	{
		return RecordState::new($this->posts());
	}
}
