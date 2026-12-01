<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Session;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class SessionRelationEffectsTest extends TestCase
{
	public function testReturnsEmptyEffectsWhenNoRelationsChanged(): void
	{
		[$users] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(1), ['id' => 1]);
		$session->getRecords()->add($owner);

		$effects = $session->relationEffects();

		self::assertTrue($effects->isEmpty());
		self::assertSame([], $effects->diffs);
		self::assertNull($effects->diffFor($owner, 'posts'));
		self::assertNull($effects->plannedValuesFor($owner));
	}

	public function testAggregatesMultipleOwnersAndRelationsWithoutMutatingRecordsBeforeFlush(): void
	{
		[$users, $posts, $tags] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$user1 = RecordState::clean($users->getKey(1), ['id' => 1]);
		$user2 = RecordState::clean($users->getKey(2), ['id' => 2]);
		$existingPost = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => null]);
		$newPost = RecordState::new($posts, ['title' => 'New']);
		$oldPost = RecordState::clean($posts->getKey(11), ['id' => 11, 'user_id' => 1]);
		$tag = RecordState::clean($tags->getKey(5), ['id' => 5]);
		foreach ([$user1, $user2, $existingPost, $newPost, $oldPost, $tag] as $record) {
			$session->getRecords()->add($record);
		}

		$session->relation($user1, 'posts')
			->baseline([$oldPost])
			->replace([$existingPost, $newPost]);
		$session->relation($user2, 'tags')->attach($tag);

		$effects = $session->relationEffects();

		self::assertFalse($effects->isEmpty());
		self::assertCount(2, $effects->diffs);
		self::assertSame([$newPost], $effects->createdRecords);
		self::assertSame([$existingPost], $effects->updatedRecords);
		self::assertSame([$oldPost], $effects->deletedRecords);
		self::assertSame([['user_id' => 2, 'tag_id' => 5]], $effects->throughInserts);
		self::assertSame(['user_id' => 1], $effects->plannedValuesFor($existingPost));
		self::assertSame(['user_id' => 1], $effects->plannedValuesFor($newPost));
		self::assertNotNull($effects->diffFor($user1, 'posts'));
		self::assertNotNull($effects->diffFor($user2, 'tags'));

		// Inspecting effects must remain non-mutating before flush().
		self::assertNull($existingPost->getValue('user_id'));
		self::assertFalse($newPost->hasValue('user_id'));
		self::assertFalse($oldPost->isRemoved());
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function model(): array
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->end();
		$tags = $registry->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end();
		$registry->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->exclusive(true);
		$m2m = $users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		self::assertInstanceOf(M2MRelation::class, $m2m);

		return [$users, $posts, $tags];
	}
}
