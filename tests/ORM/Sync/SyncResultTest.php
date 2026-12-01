<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Sync;

use ON\Data\Definition\Registry;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\Sync\SyncFieldUpdate;
use ON\Data\ORM\Representation\Sync\SyncPlan;
use ON\Data\ORM\Representation\Sync\SyncResult;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;

final class SyncResultTest extends TestCase
{
	public function testHasChangesIsFalseWhenPlansAndRelationChangesAreUnchanged(): void
	{
		self::assertFalse((new SyncResult([new SyncPlan([], [])], []))->hasChanges());
	}

	public function testHasChangesIsTrueWhenScalarPlanHasUpdates(): void
	{
		$record = RecordState::new((new Registry())->collection('users')->field('name', 'string')->end());
		$schema = new RepresentationFieldSchema('name', $record->getCollection(), 'name');

		self::assertTrue((new SyncResult([new SyncPlan([new SyncFieldUpdate($record, 'name', 'Ada', $schema)], [])], []))->hasChanges());
	}

	public function testHasChangesIsTrueWhenRelationChangeHasChanges(): void
	{
		$record = RecordState::new((new Registry())->collection('users')->field('id', 'int')->end());
		$target = RecordState::new($record->getCollection());
		$reference = new ToOneRelationState($record, 'profile', new RepresentationSchema($record->getCollection()));
		$reference->set($target);

		self::assertTrue((new SyncResult([], [$reference]))->hasChanges());
	}
}
