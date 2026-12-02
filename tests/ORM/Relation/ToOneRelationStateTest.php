<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToOneRelationState;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class ToOneRelationStateTest extends TestCase
{
	use OrmFixture;

	public function testConstructorStoresOwnerRelationNameRelatedSchemaBaselineTargetAndCurrentTarget(): void
	{
		$owner = RecordState::new($this->users());
		$schema = $this->postSchema();
		$target = new stdClass();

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
		$target = new stdClass();
		$reference = $this->reference();

		$reference->set($target);

		self::assertSame($target, $reference->getTarget());
	}

	public function testClearSetsCurrentTargetToNull(): void
	{
		$reference = $this->reference(new stdClass());

		$reference->clear();

		self::assertNull($reference->getTarget());
	}

	public function testHasTargetReflectsCurrentTarget(): void
	{
		$reference = $this->reference();

		self::assertFalse($reference->hasTarget());

		$reference->set(new stdClass());

		self::assertTrue($reference->hasTarget());
	}

	public function testHasChangesIsFalseForNullToNull(): void
	{
		self::assertFalse($this->reference()->hasChanges());
	}

	public function testHasChangesIsFalseForSameObject(): void
	{
		$target = new stdClass();

		self::assertFalse($this->reference($target)->hasChanges());
	}

	public function testHasChangesIsTrueForNullToObject(): void
	{
		$reference = $this->reference();

		$reference->set(new stdClass());

		self::assertTrue($reference->hasChanges());
	}

	public function testHasChangesIsTrueForObjectToNull(): void
	{
		$reference = $this->reference(new stdClass());

		$reference->clear();

		self::assertTrue($reference->hasChanges());
	}

	public function testHasChangesIsTrueForObjectToDifferentObject(): void
	{
		$reference = $this->reference(new stdClass());

		$reference->set(new stdClass());

		self::assertTrue($reference->hasChanges());
	}

	public function testClearChangesRefreshesBaselineToCurrent(): void
	{
		$target = new stdClass();
		$reference = $this->reference();
		$reference->set($target);

		$reference->clearChanges();

		self::assertSame($target, $reference->getBaselineTarget());
		self::assertFalse($reference->hasChanges());
	}

	public function testGetRelatedSchemaReturnsExactSchemaInstance(): void
	{
		$schema = $this->postSchema();

		self::assertSame($schema, (new ToOneRelationState(RecordState::new($this->users()), 'author', $schema))->getRelatedSchema());
	}

	public function testExistingOwnerWithoutTargetStartsUnloadedAndClearMarksPendingChange(): void
	{
		$users = $this->users();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$unloaded = new ToOneRelationState($owner, 'profile', $this->postSchema());

		self::assertTrue($unloaded->isUnloaded());
		self::assertFalse($unloaded->isBaselineKnown());
		self::assertFalse($unloaded->hasChanges());

		$unloaded->clear();

		self::assertTrue($unloaded->hasChanges());
		self::assertNull($unloaded->getTarget());

		$unloaded->clearChanges();

		self::assertFalse($unloaded->hasChanges());
		self::assertTrue($unloaded->isBaselineKnown());
		self::assertFalse($unloaded->isUnloaded());
	}

	public function testKnownFactoryMarksEmptyExistingOwnerBaselineKnown(): void
	{
		$users = $this->users();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$reference = ToOneRelationState::known($owner, 'profile', $this->postSchema());

		self::assertFalse($reference->isUnloaded());
		self::assertTrue($reference->isBaselineKnown());
		self::assertNull($reference->getBaselineTarget());
		self::assertFalse($reference->hasChanges());
	}

	public function testMergeLoadedBaselineUpgradesUnknownAndPreservesPendingEdits(): void
	{
		$users = $this->users();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$loadedTarget = new stdClass();
		$pendingTarget = new stdClass();

		// Unloaded & unchanged: unknown merge is ignored; known merge populates baseline and current target.
		$unchanged = new ToOneRelationState($owner, 'profile', $this->postSchema());
		$unchanged->mergeLoadedBaseline(null, false);
		self::assertFalse($unchanged->isBaselineKnown());

		$unchanged->mergeLoadedBaseline($loadedTarget, true);
		self::assertTrue($unchanged->isBaselineKnown());
		self::assertSame($loadedTarget, $unchanged->getBaselineTarget());
		self::assertSame($loadedTarget, $unchanged->getTarget());
		self::assertFalse($unchanged->hasChanges());

		// Unloaded with pending edit: merge fills baselineTarget without overwriting pending target.
		$edited = new ToOneRelationState($owner, 'profile', $this->postSchema());
		$edited->set($pendingTarget);
		$edited->mergeLoadedBaseline($loadedTarget, true);
		self::assertTrue($edited->isBaselineKnown());
		self::assertSame($loadedTarget, $edited->getBaselineTarget());
		self::assertSame($pendingTarget, $edited->getTarget());
		self::assertTrue($edited->hasChanges());

		// Already-known baseline with pending edit: subsequent merge does not overwrite baselineTarget.
		$edited->mergeLoadedBaseline(new stdClass(), true);
		self::assertSame($loadedTarget, $edited->getBaselineTarget());
		self::assertSame($pendingTarget, $edited->getTarget());
	}

	private function reference(?object $target = null): ToOneRelationState
	{
		return new ToOneRelationState(RecordState::new($this->users()), 'author', $this->postSchema(), $target);
	}
}
