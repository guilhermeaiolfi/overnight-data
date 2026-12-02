<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\PlannedRecordWrite;
use ON\Data\ORM\Persistence\RelationEffects;
use ON\Data\ORM\Record\RecordState;
use PHPUnit\Framework\TestCase;

final class RelationEffectsTest extends TestCase
{
	public function testBuffersFieldWritesAndRemovalsUntilApply(): void
	{
		$registry = new Registry();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->field('role', 'string')->end();

		$alice = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Alice', 'role' => 'user']);
		$bob = RecordState::clean($users->getKey(2), ['id' => 2, 'name' => 'Bob', 'role' => 'guest']);
		$changes = new RelationEffects();

		$changes->write($alice, ['name' => 'Alice Updated']);
		$changes->write($alice, ['role' => 'admin']);
		$changes->write($alice, []);
		$changes->remove($bob);
		$changes->remove($bob);

		// Buffering does not mutate RecordState before apply().
		self::assertSame('Alice', $alice->getValue('name'));
		self::assertTrue($alice->isClean());
		self::assertFalse($bob->isRemoved());
		self::assertCount(2, $changes->getWrites());
		self::assertSame([$bob], $changes->getRemovals());

		$changes->applyRecordChanges();

		self::assertSame('Alice Updated', $alice->getValue('name'));
		self::assertSame('admin', $alice->getValue('role'));
		self::assertTrue($alice->isDirty());
		self::assertTrue($bob->isRemoved());
	}

	public function testPlannedRecordWriteChangesRecordDetectsRealAndValueRefChanges(): void
	{
		$registry = new Registry();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();

		$newUser = RecordState::new($users);
		$otherUser = RecordState::new($users);
		$resolvedUser = RecordState::new($users, ['id' => 10]);

		$post = RecordState::clean($posts->getKey(1), ['id' => 1, 'user_id' => 10]);
		self::assertFalse((new PlannedRecordWrite($post, ['user_id' => 10]))->changesRecord());
		self::assertFalse((new PlannedRecordWrite($post, ['user_id' => $resolvedUser->getValueRef('id')]))->changesRecord());
		self::assertTrue((new PlannedRecordWrite($post, ['user_id' => 11]))->changesRecord());
		self::assertTrue((new PlannedRecordWrite($post, ['user_id' => $newUser->getValueRef('id')]))->changesRecord());
		self::assertTrue((new PlannedRecordWrite($post, ['missing' => 1]))->changesRecord());

		$pendingPost = RecordState::new($posts, ['user_id' => $newUser->getValueRef('id')]);
		self::assertFalse((new PlannedRecordWrite($pendingPost, ['user_id' => $newUser->getValueRef('id')]))->changesRecord());
		self::assertTrue((new PlannedRecordWrite($pendingPost, ['user_id' => $otherUser->getValueRef('id')]))->changesRecord());

		$newUser->setValue('id', 10);
		self::assertFalse((new PlannedRecordWrite($pendingPost, ['user_id' => 10]))->changesRecord());
	}
}
