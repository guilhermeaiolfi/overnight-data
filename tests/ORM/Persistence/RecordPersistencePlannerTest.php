<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\ORM\Persistence\RecordPersistencePlanner;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class RecordPersistencePlannerTest extends TestCase
{
	use OrmFixture;

	public function testPlansInsertForNewRecord(): void
	{
		$snapshot = RecordSnapshot::new($this->users(), ['name' => 'Ada', 'email' => 'ada@example.test']);

		$effects = iterator_to_array((new RecordPersistencePlanner())->plan($snapshot), false);

		self::assertCount(1, $effects);
		self::assertInstanceOf(RowEffect::class, $effects[0]);
		self::assertSame(RowEffectOperation::Insert, $effects[0]->getOperation());
		self::assertSame($snapshot, $effects[0]->getTarget()->getRecord());
		self::assertSame(['name' => 'Ada', 'email' => 'ada@example.test'], $effects[0]->getValues());
	}

	public function testYieldsNothingForCleanRecord(): void
	{
		$users = $this->users();
		$snapshot = RecordSnapshot::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);

		$effects = iterator_to_array((new RecordPersistencePlanner())->plan($snapshot), false);

		self::assertSame([], $effects);
	}

	public function testPlansUpdateWithDirtyFieldsOnly(): void
	{
		$users = $this->users();
		$state = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Before', 'email' => 'ada@example.test']);
		$state->setValue('name', 'After');

		$effects = iterator_to_array((new RecordPersistencePlanner())->plan(RecordSnapshot::fromState($state)), false);

		self::assertCount(1, $effects);
		self::assertSame(RowEffectOperation::Update, $effects[0]->getOperation());
		self::assertSame(['name' => 'After'], $effects[0]->getValues());
	}

	public function testYieldsNothingForDirtyRecordWithEmptyDirtyValues(): void
	{
		$users = $this->users();
		$state = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$state->setValue('name', 'Ada');

		$effects = iterator_to_array((new RecordPersistencePlanner())->plan(RecordSnapshot::fromState($state)), false);

		self::assertSame([], $effects);
	}

	public function testPlansDeleteForRemovedRecordWithKeyAndSkipsKeylessRemoval(): void
	{
		$users = $this->users();
		$removedKeyed = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$removedKeyed->markRemoved();

		$removedNew = RecordState::new($users, ['name' => 'Ephemeral']);
		$removedNew->markRemoved();

		$planner = new RecordPersistencePlanner();

		$keyedEffects = iterator_to_array($planner->plan(RecordSnapshot::fromState($removedKeyed)), false);
		self::assertCount(1, $keyedEffects);
		self::assertSame(RowEffectOperation::Delete, $keyedEffects[0]->getOperation());
		self::assertSame([], $keyedEffects[0]->getValues());

		$keylessEffects = iterator_to_array($planner->plan(RecordSnapshot::fromState($removedNew)), false);
		self::assertSame([], $keylessEffects);
	}
}
