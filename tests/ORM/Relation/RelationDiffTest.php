<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Session;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class RelationDiffTest extends TestCase
{
	public function testHasManyDiffSeparatesCreatedUpdatedDeletedAndNoOpTargets(): void
	{
		[$users, $posts] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$alreadyLinked = RecordState::clean($posts->getKey(1), ['id' => 1, 'user_id' => 10]);
		$toDrop = RecordState::clean($posts->getKey(2), ['id' => 2, 'user_id' => 10]);
		$toAdopt = RecordState::clean($posts->getKey(3), ['id' => 3, 'user_id' => null]);
		$newChild = RecordState::new($posts, ['title' => 'New']);
		foreach ([$owner, $alreadyLinked, $toDrop, $toAdopt, $newChild] as $record) {
			$session->getRecords()->add($record);
		}

		$diff = $session->relation($owner, 'posts')
			->baseline([$toDrop])
			->replace([$alreadyLinked, $toAdopt, $newChild]);

		self::assertSame([$newChild], $diff->createdTargets);
		self::assertSame([$toAdopt], $diff->updatedTargets);
		self::assertSame([$toDrop], $diff->deletedTargets);
		self::assertSame(['user_id' => 10], $diff->plannedValuesFor($toAdopt));
		self::assertSame(['user_id' => 10], $diff->plannedValuesFor($newChild));
		self::assertSame(['user_id' => 10], $diff->plannedValuesFor($alreadyLinked));
		self::assertNull($diff->plannedValuesFor($owner));
	}

	public function testHasManyDiffExposesUnresolvedValueRefForNewOwnerWithAutoIncrementKey(): void
	{
		[$users, $posts] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$newOwner = RecordState::new($users, ['name' => 'New']);
		$child = RecordState::new($posts, ['title' => 'Draft']);
		$session->getRecords()->add($newOwner);
		$session->getRecords()->add($child);

		$diff = $session->relation($newOwner, 'posts')->attach($child);
		$values = $diff->plannedValuesFor($child);

		self::assertNotNull($values);
		self::assertInstanceOf(ValueRef::class, $values['user_id']);
		self::assertSame($newOwner, $values['user_id']->getRecord());
		self::assertSame('id', $values['user_id']->getField());
		self::assertSame([$child], $diff->createdTargets);
	}

	public function testHasOneAndBelongsToDiffReflectNullableUnlinkAndOwnerFkUpdates(): void
	{
		[$users, $posts, $profiles] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$user1 = RecordState::clean($users->getKey(1), ['id' => 1]);
		$user2 = RecordState::clean($users->getKey(2), ['id' => 2]);
		$oldProfile = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 1]);
		$newProfile = RecordState::clean($profiles->getKey(6), ['id' => 6, 'user_id' => null]);
		$post = RecordState::clean($posts->getKey(9), ['id' => 9, 'user_id' => 1]);
		foreach ([$user1, $user2, $oldProfile, $newProfile, $post] as $record) {
			$session->getRecords()->add($record);
		}

		$profileDiff = $session->relation($user1, 'profile')->baseline($oldProfile)->set($newProfile);
		self::assertSame([$oldProfile, $newProfile], $profileDiff->updatedTargets);
		self::assertSame(['user_id' => null], $profileDiff->plannedValuesFor($oldProfile));
		self::assertSame(['user_id' => 1], $profileDiff->plannedValuesFor($newProfile));

		$authorDiff = $session->relation($post, 'author')->set($user2);
		self::assertSame([$post], $authorDiff->updatedTargets);
		self::assertSame(['user_id' => 2], $authorDiff->plannedValuesFor($post));
	}

	public function testManyToManyDiffCapturesResolvedAndUnresolvedThroughCommands(): void
	{
		[$users, , , $tags] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(1), ['id' => 1]);
		$existingTag = RecordState::clean($tags->getKey(3), ['id' => 3]);
		$newTag = RecordState::new($tags, ['label' => 'Fresh']);
		foreach ([$owner, $existingTag, $newTag] as $record) {
			$session->getRecords()->add($record);
		}

		$diff = $session->relation($owner, 'tags')
			->baseline([$existingTag])
			->replace([$newTag]);

		self::assertCount(1, $diff->throughDeletes);
		self::assertSame(['user_id' => 1, 'tag_id' => 3], $diff->throughDeletes[0]);
		self::assertCount(1, $diff->throughInserts);
		self::assertSame(1, $diff->throughInserts[0]['user_id']);
		self::assertInstanceOf(ValueRef::class, $diff->throughInserts[0]['tag_id']);
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface, 2: CollectionInterface, 3: CollectionInterface}
	 */
	private function model(): array
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->end();
		$profiles = $registry->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();
		$tags = $registry->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end();
		$registry->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->exclusive(true);
		$posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->nullable(true);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);
		$m2m = $users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		self::assertInstanceOf(M2MRelation::class, $m2m);

		return [$users, $posts, $profiles, $tags];
	}
}
