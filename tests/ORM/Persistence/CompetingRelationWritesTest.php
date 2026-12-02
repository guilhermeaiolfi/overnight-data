<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Session;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\ON\Data\Support\RecordingCommandExecutor;
use Tests\ON\Data\Support\Relation\RecordingRelationPersistencePlanner;

final class CompetingRelationWritesTest extends TestCase
{
	public function testCompetingAttachConflictsEvenWhenTheFirstWriteIsANoOp(): void
	{
		[$users, $posts] = $this->userPostsModel();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$user1 = RecordState::clean($users->getKey(1), ['id' => 1]);
		$user2 = RecordState::clean($users->getKey(2), ['id' => 2]);
		$post = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		foreach ([$user1, $user2, $post] as $record) {
			$session->getRecords()->add($record);
		}

		$session->relation($user1, 'posts')->attach($post);

		$session->relation($user2, 'posts')->attach($post);

		try {
			$session->flush();
			self::fail('Expected flush() to reject cross-owner HasMany attach conflict.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}

		self::assertSame([], $executor->getCommands());
		self::assertSame(1, $post->getValue('user_id'));
		self::assertTrue($post->isClean());
	}

	public function testCrossOwnerDetachAndAttachConflictIsOrderIndependent(): void
	{
		[$users, $posts] = $this->userPostsModel();

		// Order A: user1 detaches first, then user2 attaches.
		$sessionA = new Session(new RecordingCommandExecutor());
		$u1A = RecordState::clean($users->getKey(1), ['id' => 1]);
		$u2A = RecordState::clean($users->getKey(2), ['id' => 2]);
		$pA = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		foreach ([$u1A, $u2A, $pA] as $record) {
			$sessionA->getRecords()->add($record);
		}
		$sessionA->getRelations()->add(ToManyRelationState::full($u1A, 'posts', new RepresentationSchema($posts), [$pA]));
		$sessionA->relation($u1A, 'posts')->detach($pA);

		$sessionA->relation($u2A, 'posts')->attach($pA);

		try {
			$sessionA->flush();
			self::fail('Expected detach + attach conflict to throw when attach runs second.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}
		self::assertSame(1, $pA->getValue('user_id'));

		// Order B: user2 attaches first, then user1 detaches.
		$sessionB = new Session(new RecordingCommandExecutor());
		$u1B = RecordState::clean($users->getKey(1), ['id' => 1]);
		$u2B = RecordState::clean($users->getKey(2), ['id' => 2]);
		$pB = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		foreach ([$u1B, $u2B, $pB] as $record) {
			$sessionB->getRecords()->add($record);
		}
		$sessionB->getRelations()->add(ToManyRelationState::full($u1B, 'posts', new RepresentationSchema($posts), [$pB]));
		$sessionB->relation($u2B, 'posts')->attach($pB);

		$sessionB->relation($u1B, 'posts')->detach($pB);

		try {
			$sessionB->flush();
			self::fail('Expected attach + detach conflict to throw when detach runs second.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}
		self::assertSame(1, $pB->getValue('user_id'));
	}

	public function testCrossRelationHasManyAndBelongsToRejectConflict(): void
	{
		[$users, $posts] = $this->userPostsModel(withBelongsTo: true);

		// Conflict: user1 attaches post, post sets author = user2.
		$conflictSession = new Session(new RecordingCommandExecutor());
		$user1 = RecordState::clean($users->getKey(1), ['id' => 1]);
		$user2 = RecordState::clean($users->getKey(2), ['id' => 2]);
		$post = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => null]);
		foreach ([$user1, $user2, $post] as $record) {
			$conflictSession->getRecords()->add($record);
		}

		$conflictSession->relation($user1, 'posts')->attach($post);

		$conflictSession->relation($post, 'author')->set($user2);

		try {
			$conflictSession->flush();
			self::fail('Expected flush() to reject conflicting HasMany + BelongsTo writes.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}

	}

	public function testCrossOwnerHasOneMutualSwapIsRejectedAndRolledBack(): void
	{
		$registry = new Registry();
		$profiles = $registry->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);

		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$userA = RecordState::clean($users->getKey(1), ['id' => 1]);
		$userB = RecordState::clean($users->getKey(2), ['id' => 2]);
		$profile1 = RecordState::clean($profiles->getKey(10), ['id' => 10, 'user_id' => 1]);
		$profile2 = RecordState::clean($profiles->getKey(20), ['id' => 20, 'user_id' => 2]);
		foreach ([$userA, $userB, $profile1, $profile2] as $record) {
			$session->getRecords()->add($record);
		}
		$session->getRelations()->add(ToOneRelationState::known($userA, 'profile', new RepresentationSchema($profiles), $profile1));
		$session->getRelations()->add(ToOneRelationState::known($userB, 'profile', new RepresentationSchema($profiles), $profile2));

		$session->relation($userA, 'profile')->set($profile2);

		$session->relation($userB, 'profile')->set($profile1);

		try {
			$session->flush();
			self::fail('Expected flush() to reject mutual HasOne swap.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'profiles.user_id' on record", $exception->getMessage());
		}
		self::assertSame([], $executor->getCommands());
		self::assertSame(1, $profile1->getValue('user_id'));
		self::assertSame(2, $profile2->getValue('user_id'));
	}

	public function testOnePlannerCanReviseItsAssignmentAndRollBackAnAttempt(): void
	{
		[$users, $posts] = $this->userPostsModel(withBelongsTo: true);
		$users->getRelations()->get('posts')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$user = RecordState::clean($users->getKey(2), ['id' => 2]);
		$post = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => null]);
		$session->getRecords()->add($user);
		$session->getRecords()->add($post);

		$post->setValue('user_id', 4);
		$post->setValue('user_id', 5);
		RecordingRelationPersistencePlanner::reset();
		RecordingRelationPersistencePlanner::$onPlanCallback = static function (
			PersistenceContext $context,
			RelationInterface $relation,
			RelationStateInterface $change,
		) use ($post): void {
			$post->setValue('user_id', 1);
			$post->setValues(['user_id' => 2]);

			try {
				$context->getSession()->atomic(static function () use ($post): void {
					$post->setValue('user_id', 3);

					throw new RuntimeException('Rollback this assignment.');
				});
			} catch (RuntimeException) {
				// Continue with the assignment that survived the savepoint.
			}
		};

		try {
			$session->relation($user, 'posts')->attach($post);
			$session->relation($post, 'author')->set($user);
			$session->flush();

			self::assertSame(2, $post->getValue('user_id'));
			self::assertCount(1, $executor->getCommands());
		} finally {
			RecordingRelationPersistencePlanner::reset();
		}
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function userPostsModel(bool $exclusive = false, bool $withBelongsTo = false): array
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$relation = $users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		if ($exclusive) {
			$relation->exclusive(true);
		} else {
			$relation->nullable(true);
		}
		if ($withBelongsTo) {
			$posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->nullable(true);
		}

		return [$users, $posts];
	}
}
