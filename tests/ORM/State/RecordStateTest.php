<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\State;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordLifecycle;
use ON\Data\ORM\Record\RecordState;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class RecordStateTest extends TestCase
{
	use OrmFixture;

	public function testNewCreatesNewStateWithRevisionOne(): void
	{
		$state = RecordState::new($this->users(), ['name' => 'A1']);

		self::assertTrue($state->isNew());
		self::assertSame(RecordLifecycle::NEW, $state->getLifecycle());
		self::assertFalse($state->hasKey());
	}

	public function testNewRecordsInitialValuesInHistory(): void
	{
		$state = RecordState::new($this->users(), ['name' => 'A1']);

		self::assertSame(['name' => 'A1'], $state->getOriginalValues());
	}

	public function testNewRecordHasNonEmptyStableStateHash(): void
	{
		$state = RecordState::new($this->users(), ['name' => 'A1']);
		$hash = $state->getStateHash();

		self::assertNotSame('', $hash);
		self::assertSame($hash, $state->getStateHash());
	}

	public function testTwoNewRecordsFromSameCollectionHaveDifferentStateHashes(): void
	{
		$users = $this->users();
		$first = RecordState::new($users, ['name' => 'A1']);
		$second = RecordState::new($users, ['name' => 'A2']);

		self::assertNotSame($first->getStateHash(), $second->getStateHash());
	}

	public function testCleanCreatesCleanStateWithExistingKey(): void
	{
		$key = $this->users()->getKey(10);
		$state = RecordState::clean($key, ['id' => 10, 'name' => 'A1']);

		self::assertTrue($state->isClean());
		self::assertSame($key, $state->getKey());
		self::assertSame('users', $state->getCollection()->getName());
	}

	public function testCleanRecordsInitialValuesInHistoryRevisionOne(): void
	{
		$state = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);

		self::assertSame(['id' => 10, 'name' => 'A1'], $state->getOriginalValues());
	}

	public function testCleanRecordHasNonEmptyStateHash(): void
	{
		$key = $this->users()->getKey(10);
		$state = RecordState::clean($key, ['id' => 10, 'name' => 'A1']);

		self::assertSame($key->getHash(), $state->getStateHash());
		self::assertNotSame('', $state->getStateHash());
	}

	public function testSettingSameValueDoesNotBumpRevision(): void
	{
		$state = RecordState::clean($this->users()->getKey(10), ['name' => 'A1']);

		$state->setValue('name', 'A1');

		self::assertTrue($state->isClean());
	}

	public function testChangingOneValueBumpsRevisionOnce(): void
	{
		$state = RecordState::clean($this->users()->getKey(10), ['name' => 'A1']);

		$state->setValue('name', 'A2');

		self::assertTrue($state->isDirty());
		self::assertSame('A2', $state->getValue('name'));
	}

	public function testSetValuesChangesMultipleFields(): void
	{
		$state = RecordState::clean($this->users()->getKey(10), ['name' => 'A1', 'email' => 'a@example.test']);

		$state->setValues(['name' => 'A2', 'email' => 'b@example.test']);

		self::assertSame(['name' => 'A2', 'email' => 'b@example.test'], $state->getValues());
	}

	public function testDirtyFieldsCompareCurrentValuesAgainstOriginalValues(): void
	{
		$state = RecordState::clean($this->users()->getKey(10), ['name' => 'A1', 'email' => 'a@example.test']);

		$state->setValue('name', 'A2');

		self::assertSame(['name'], $state->getDirtyFields());
		self::assertSame(['name' => 'A2'], $state->getDirtyValues());
	}

	public function testNewRecordKnownValuesAreDirty(): void
	{
		$state = RecordState::new($this->users(), ['name' => 'A1']);

		self::assertSame(['name'], $state->getDirtyFields());
		self::assertSame(['name' => 'A1'], $state->getDirtyValues());
	}

	public function testMissingFieldIsNotTreatedAsNull(): void
	{
		$state = RecordState::clean($this->users()->getKey(10), ['name' => null]);

		self::assertTrue($state->hasValue('name'));
		self::assertFalse($state->hasValue('email'));

		$this->expectException(StateException::class);
		$state->getValue('email');
	}

	public function testMarkCleanUpdatesOriginalValuesAndClearsDirtyFields(): void
	{
		$state = RecordState::clean($this->users()->getKey(10), ['name' => 'A1']);
		$state->setValue('name', 'A2');

		$state->markClean();

		self::assertTrue($state->isClean());
		self::assertSame(['name' => 'A2'], $state->getOriginalValues());
		self::assertSame([], $state->getDirtyFields());
	}

	public function testMarkCleanAssignsKey(): void
	{
		$users = $this->users();
		$state = RecordState::new($users, ['id' => 10, 'name' => 'A1']);

		$state->markClean($users->getKey(10));

		self::assertTrue($state->hasKey());
		self::assertSame(['id' => 10], $state->getKey()?->getValues());
	}

	public function testMarkCleanAssigningKeyDoesNotChangeExistingStateHash(): void
	{
		$users = $this->users();
		$state = RecordState::new($users, ['id' => 10, 'name' => 'A1']);
		$hash = $state->getStateHash();

		$state->markClean($users->getKey(10));

		self::assertSame($hash, $state->getStateHash());
	}

	public function testMarkRemovedMarksRemoved(): void
	{
		$state = RecordState::clean($this->users()->getKey(10), ['name' => 'A1']);

		$state->markRemoved();

		self::assertTrue($state->isRemoved());
	}

	public function testMergeCleanValuesBackfillsMissingFieldsWithoutOverwritingExistingOrLifecycle(): void
	{
		$clean = RecordState::clean($this->users()->getKey(1), ['id' => 1, 'name' => null]);
		$clean->mergeCleanValues([
			'id' => 99,
			'name' => 'Ignored',
			'email' => 'ada@example.com',
		]);

		self::assertTrue($clean->isClean());
		self::assertSame(1, $clean->getValue('id'));
		self::assertNull($clean->getValue('name'));
		self::assertSame('ada@example.com', $clean->getValue('email'));
		self::assertSame('ada@example.com', $clean->getOriginalValues()['email']);
		self::assertSame([], $clean->getDirtyFields());

		$clean->setValue('name', 'Ada');
		$clean->setValue('extra', 'dirty');
		$clean->mergeCleanValues([
			'name' => 'Overwritten',
			'extra' => 'ignored',
			'role' => 'admin',
		]);

		self::assertTrue($clean->isDirty());
		self::assertSame('Ada', $clean->getValue('name'));
		self::assertSame('dirty', $clean->getValue('extra'));
		self::assertSame('admin', $clean->getValue('role'));
		self::assertSame('admin', $clean->getOriginalValues()['role']);
		self::assertSame(['name', 'extra'], $clean->getDirtyFields());

		$new = RecordState::new($this->users(), ['name' => 'Draft']);
		$new->mergeCleanValues(['email' => 'new@example.com']);
		self::assertFalse($new->hasValue('email'));

		$removed = RecordState::clean($this->users()->getKey(2), ['id' => 2]);
		$removed->markRemoved();
		$removed->mergeCleanValues(['email' => 'removed@example.com']);
		self::assertFalse($removed->hasValue('email'));
	}
}
