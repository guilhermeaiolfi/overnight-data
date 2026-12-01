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
		$target = RecordState::new($this->posts());

		$reference = new ToOneRelationState($owner, 'author', $schema, $target);

		self::assertSame($owner, $reference->getOwner());
		self::assertSame('author', $reference->getRelationName());
		self::assertSame($schema, $reference->getRelatedSchema());
		self::assertSame($target, $reference->getBaselineTarget());
		self::assertSame($target, $reference->getTarget());
		self::assertTrue($reference->isBaselineKnown());
	}

	public function testConstructorDistinguishesUnloadedFromKnownEmpty(): void
	{
		$owner = RecordState::clean($this->users()->getKey(10), ['id' => 10]);
		$unloaded = new ToOneRelationState($owner, 'profile', $this->profileSchema());
		$knownEmpty = ToOneRelationState::known($owner, 'profile', $this->profileSchema(), null);

		self::assertTrue($unloaded->isUnloaded());
		self::assertFalse($unloaded->isBaselineKnown());
		self::assertFalse($unloaded->hasChanges());

		self::assertFalse($knownEmpty->isUnloaded());
		self::assertTrue($knownEmpty->isBaselineKnown());
		self::assertFalse($knownEmpty->hasChanges());
	}

	public function testClearOnUnloadedExistingOwnerMarksChangedAndClearChangesPromotesBaseline(): void
	{
		$owner = RecordState::clean($this->users()->getKey(10), ['id' => 10]);
		$reference = new ToOneRelationState($owner, 'profile', $this->profileSchema());

		$reference->clear();
		self::assertTrue($reference->hasChanges());

		$reference->clearChanges();
		self::assertTrue($reference->isBaselineKnown());
		self::assertFalse($reference->isUnloaded());
		self::assertFalse($reference->hasChanges());
	}

	public function testRejectsEmptyRelationName(): void
	{
		$this->expectException(StateException::class);

		new ToOneRelationState(RecordState::new($this->users()), '', $this->postSchema());
	}

	public function testSetChangesCurrentTarget(): void
	{
		$target = RecordState::new($this->posts());
		$reference = $this->reference();

		$reference->set($target);

		self::assertSame($target, $reference->getTarget());
	}

	public function testClearSetsCurrentTargetToNull(): void
	{
		$reference = $this->reference(RecordState::new($this->posts()));

		$reference->clear();

		self::assertNull($reference->getTarget());
	}

	public function testHasTargetReflectsCurrentTarget(): void
	{
		$reference = $this->reference();

		self::assertFalse($reference->hasTarget());

		$reference->set(RecordState::new($this->posts()));

		self::assertTrue($reference->hasTarget());
	}

	public function testHasChangesIsFalseForNullToNull(): void
	{
		self::assertFalse($this->reference()->hasChanges());
	}

	public function testHasChangesIsFalseForSameRecord(): void
	{
		$target = RecordState::new($this->posts());

		self::assertFalse($this->reference($target)->hasChanges());
	}

	public function testHasChangesIsTrueForNullToRecord(): void
	{
		$reference = $this->reference();

		$reference->set(RecordState::new($this->posts()));

		self::assertTrue($reference->hasChanges());
	}

	public function testHasChangesIsTrueForRecordToNull(): void
	{
		$reference = $this->reference(RecordState::new($this->posts()));

		$reference->clear();

		self::assertTrue($reference->hasChanges());
	}

	public function testHasChangesIsTrueForRecordToDifferentRecord(): void
	{
		$reference = $this->reference(RecordState::new($this->posts()));

		$reference->set(RecordState::new($this->posts()));

		self::assertTrue($reference->hasChanges());
	}

	public function testClearChangesRefreshesBaselineToCurrent(): void
	{
		$target = RecordState::new($this->posts());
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

	private function reference(?RecordState $target = null): ToOneRelationState
	{
		return new ToOneRelationState(RecordState::new($this->users()), 'author', $this->postSchema(), $target);
	}
}
