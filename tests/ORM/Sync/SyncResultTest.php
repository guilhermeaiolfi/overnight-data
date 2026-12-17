<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Sync;

use ON\Data\Definition\Definitions;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\Sync\SyncFieldUpdate;
use ON\Data\ORM\Representation\Sync\SyncPlan;
use ON\Data\ORM\Representation\Sync\SyncResult;
use ON\Data\Schema\RepresentationFieldSchema;
use PHPUnit\Framework\TestCase;

final class SyncResultTest extends TestCase
{
	public function testHasChangesIsFalseWhenPlansAndRelationChangesAreUnchanged(): void
	{
		self::assertFalse((new SyncResult([new SyncPlan()], []))->hasChanges());
	}

	public function testHasChangesIsTrueWhenScalarPlanHasUpdates(): void
	{
		$record = RecordState::new(
			(new Definitions())->collection('users')->field('name', 'string')->end()->end()->build()->getCollection('users'),
		);
		$schema = new RepresentationFieldSchema('name', $record->getCollection(), 'name');

		self::assertTrue((new SyncResult([new SyncPlan([new SyncFieldUpdate($record, 'name', 'Ada', $schema)])], []))->hasChanges());
	}

	public function testHasChangesIsTrueWhenRelationChangeHasChanges(): void
	{
		$collection = (new Definitions())->collection('users')->field('id', 'int')->end()
			->end()->build()->getCollection('users');
		$record = RecordState::new($collection);
		$reference = new ToOneRelationState($record, 'profile');
		$reference->set(RecordState::new($collection));

		self::assertTrue((new SyncResult([], [$reference]))->hasChanges());
	}
}
