<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\State;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordLifecycle;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class RecordSnapshotTest extends TestCase
{
	use OrmFixture;

	public function testClassIsFinalReadonly(): void
	{
		$reflection = new ReflectionClass(RecordSnapshot::class);

		self::assertTrue($reflection->isFinal());
		self::assertTrue($reflection->isReadOnly());
	}

	public function testFromStateCapturesValuesAndStaysImmutableWhenSourceMutates(): void
	{
		$users = $this->users();
		$state = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada', 'email' => 'ada@example.test']);
		$state->setValue('name', 'Ada Lovelace');

		$snapshot = RecordSnapshot::fromState($state);

		// Mutate the live RecordState afterward; the snapshot must remain untouched.
		$state->setValue('name', 'Changed Later');
		$state->setValue('email', 'later@example.test');
		$state->markRemoved();

		self::assertSame($users, $snapshot->getCollection());
		self::assertTrue($snapshot->hasKey());
		self::assertSame(10, $snapshot->getKey()?->getFieldValue('id'));
		self::assertSame($state->getStateHash(), $snapshot->getStateHash());
		self::assertSame(RecordLifecycle::DIRTY, $snapshot->getLifecycle());
		self::assertTrue($snapshot->isDirty());
		self::assertFalse($snapshot->isNew());
		self::assertFalse($snapshot->isClean());
		self::assertFalse($snapshot->isRemoved());
		self::assertSame(['id' => 10, 'name' => 'Ada', 'email' => 'ada@example.test'], $snapshot->getOriginalValues());
		self::assertSame('Ada', $snapshot->getOriginalValue('name'));
		self::assertTrue($snapshot->hasOriginalValue('email'));
		self::assertFalse($snapshot->hasOriginalValue('missing'));
		self::assertSame(['id' => 10, 'name' => 'Ada Lovelace', 'email' => 'ada@example.test'], $snapshot->getValues());
		self::assertTrue($snapshot->hasValue('name'));
		self::assertSame('Ada Lovelace', $snapshot->getValue('name'));
		self::assertSame(['name'], $snapshot->getDirtyFields());
		self::assertSame(['name' => 'Ada Lovelace'], $snapshot->getDirtyValues());
	}

	public function testNewAndCleanFactories(): void
	{
		$users = $this->users();

		$new = RecordSnapshot::new($users, ['name' => 'Draft'], 'custom-hash');
		self::assertTrue($new->isNew());
		self::assertFalse($new->hasKey());
		self::assertSame('custom-hash', $new->getStateHash());
		self::assertSame(['name'], $new->getDirtyFields());
		self::assertSame(['name' => 'Draft'], $new->getDirtyValues());

		$autoHash = RecordSnapshot::new($users);
		self::assertStringStartsWith('users#s', $autoHash->getStateHash());

		$key = $users->getKey(42);
		$clean = RecordSnapshot::clean($key, ['id' => 42, 'name' => 'Clean']);
		self::assertTrue($clean->isClean());
		self::assertSame($key, $clean->getKey());
		self::assertSame($key->getHash(), $clean->getStateHash());
		self::assertSame([], $clean->getDirtyFields());
		self::assertSame([], $clean->getDirtyValues());
	}

	public function testRemovedStateAndMissingFieldsBehavior(): void
	{
		$users = $this->users();
		$state = RecordState::clean($users->getKey(7), ['id' => 7, 'name' => 'Grace']);
		$state->markRemoved();

		$snapshot = RecordSnapshot::fromState($state);
		self::assertTrue($snapshot->isRemoved());
		self::assertFalse($snapshot->hasValue('missing'));

		$ref = $snapshot->getValueRef('id');
		self::assertInstanceOf(ValueRef::class, $ref);
		self::assertSame($snapshot, $ref->getRecord());
		self::assertSame('id', $ref->getField());
		self::assertSame(7, $ref->resolve());
	}

	public function testGetOriginalValueThrowsForMissingField(): void
	{
		$snapshot = RecordSnapshot::new($this->users(), ['name' => 'Ada']);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("does not contain original field 'missing'");
		$this->expectExceptionMessage('Load the full record instead of referencing it only by identity.');

		$snapshot->getOriginalValue('missing');
	}

	public function testGetValueThrowsForMissingField(): void
	{
		$snapshot = RecordSnapshot::new($this->users(), ['name' => 'Ada']);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("does not contain field 'missing'");

		$snapshot->getValue('missing');
	}
}
