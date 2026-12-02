<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationDiff;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Session;
use ON\Data\Query\SelectQuery;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\CustomRelation;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class RelationEditorTest extends TestCase
{
	use OrmFixture;

	public function testFluentChainingAndDiffReflectBaselineAndPendingEdits(): void
	{
		[$users, $posts] = $this->usersWithNullablePosts();
		$session = new Session(new RecordingCommandExecutor());
		$ownerRecord = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$keptRecord = RecordState::clean($posts->getKey(10), ['id' => 10, 'title' => 'Kept', 'user_id' => 1]);
		$removedRecord = RecordState::clean($posts->getKey(11), ['id' => 11, 'title' => 'Removed', 'user_id' => 1]);
		$addedRecord = RecordState::clean($posts->getKey(12), ['id' => 12, 'title' => 'Added', 'user_id' => null]);

		$owner = $this->representation(['id' => 1, 'name' => 'Ada']);
		$kept = $this->representation(['id' => 10, 'title' => 'Kept', 'user_id' => 1]);
		$removed = $this->representation(['id' => 11, 'title' => 'Removed', 'user_id' => 1]);
		$added = $this->representation(['id' => 12, 'title' => 'Added', 'user_id' => null]);

		$this->adoptWithRecord($session, $owner, $this->userSchemaFor($ownerRecord), $ownerRecord);
		$this->adoptWithRecord($session, $kept, $this->postSchemaWithId(), $keptRecord);
		$this->adoptWithRecord($session, $removed, $this->postSchemaWithId(), $removedRecord);
		$this->adoptWithRecord($session, $added, $this->postSchemaWithId(), $addedRecord);

		$session->getRelations()->add(ToManyRelationState::full(
			$ownerRecord,
			'posts',
			$this->postSchemaWithId(),
			[$keptRecord, $removedRecord],
		));

		$editor = $session->relation($owner, 'posts');
		$diff = $editor
			->attach($added)
			->detach($removed)
			->diff();

		self::assertInstanceOf(RelationDiff::class, $diff);
		self::assertSame($ownerRecord, $diff->owner);
		self::assertSame('posts', $diff->relationName);
		self::assertSame([$addedRecord], $diff->added);
		self::assertSame([$removedRecord], $diff->removed);
		self::assertSame([$keptRecord, $addedRecord], $diff->current);
		self::assertSame([$keptRecord, $removedRecord], $diff->baseline);
		self::assertTrue($diff->hasChanges());
	}

	public function testDiffReportsHasChangesTrueWhenClearingUnloadedBelongsTo(): void
	{
		$registry = new Registry();
		$registry->collection('users')->primaryKey('id')->field('id', 'int')->end()->end();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_id', 'int')->end();
		$posts->belongsTo('author', 'users')->innerKey('author_id')->outerKey('id')->nullable(true);

		$session = new Session(new RecordingCommandExecutor());
		$post = $session->identify($posts, 5);
		$diff = $session->relation($post, 'author')->clear()->diff();

		self::assertTrue($diff->hasChanges());
		self::assertSame([], $diff->added);
		self::assertSame([], $diff->removed);
		self::assertSame([], $diff->current);
		self::assertSame([], $diff->baseline);
	}

	public function testAutoAdmitsStagedCreateAndUpdateOwnersAndTargets(): void
	{
		[$users, $posts] = $this->usersWithNullablePosts();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);

		$user = $this->representation(['id' => 1, 'name' => 'Ada']);
		$post = $this->representation(['id' => 2, 'title' => 'Draft', 'user_id' => null]);

		$uq = new SelectQuery($users);
		$userSchema = $uq->select($uq->id, $uq->name)->projection();
		$pq = new SelectQuery($posts);
		$postSchema = $pq->select($pq->id, $pq->title, $pq->user_id)->projection();

		$session->create($user, $userSchema);
		$session->create($post, $postSchema);

		$session->relation($user, 'posts')->attach($post);

		self::assertTrue($session->getRepresentations()->has($user));
		self::assertTrue($session->getRepresentations()->has($post));

		$userUpdate = $this->representation(['id' => 1, 'name' => 'Ada Edited']);
		$existingPost = $session->identify($posts, 99);
		$session->update($userUpdate, $userSchema);
		$session->relation($userUpdate, 'posts')->detach($existingPost);

		self::assertTrue($session->getRepresentations()->has($userUpdate));
		self::assertTrue($session->getRepresentations()->has($existingPost));
	}

	public function testAtomicRollbackWhenRelationLookupFailsLeavesStagedOwnerUnadmitted(): void
	{
		[$users] = $this->usersWithNullablePosts();
		$registry = $users->getRegistry();
		$tags = $registry->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$users->relation('custom_tags', CustomRelation::class)->collection('tags');
		unset($tags);

		$session = new Session(new RecordingCommandExecutor());
		$user = $this->representation(['id' => 1, 'name' => 'Ada']);
		$uq = new SelectQuery($users);
		$userSchema = $uq->select($uq->id, $uq->name)->projection();
		$session->create($user, $userSchema);

		try {
			$session->relation($user, 'nonexistent');
			self::fail('Expected unknown relation exception.');
		} catch (StateException) {
			self::assertFalse($session->getRepresentations()->has($user));
			self::assertTrue($session->getContext()->getIntents()->has($user));
			self::assertSame([], $session->getRecords()->getAll());
		}

		try {
			$session->relation($user, 'custom_tags');
			self::fail('Expected missing planner exception.');
		} catch (RelationPersistenceException) {
			self::assertFalse($session->getRepresentations()->has($user));
			self::assertTrue($session->getContext()->getIntents()->has($user));
			self::assertSame([], $session->getRecords()->getAll());
		}
	}

	public function testFailedEditorOperationRollsBackTargetAdmissionAndRelationState(): void
	{
		[$users, $posts] = $this->usersWithNullablePosts();
		$registry = $users->getRegistry();
		$tags = $registry->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$profiles = $registry->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);

		$session = new Session(new RecordingCommandExecutor());
		$user = $session->identify($users, 1);
		$wrongTarget = $this->representation(['id' => 77]);
		$tq = new SelectQuery($tags);
		$tagSchema = $tq->select($tq->id)->projection();
		$session->create($wrongTarget, $tagSchema);

		try {
			$session->relation($user, 'posts')->attach($wrongTarget);
			self::fail('Expected target collection mismatch.');
		} catch (StateException) {
			self::assertFalse($session->getRepresentations()->has($wrongTarget));
			self::assertTrue($session->getContext()->getIntents()->has($wrongTarget));
			self::assertNull($session->getRelations()->get($session->getRecords()->getByKey($users->getKey(1)), 'posts'));
		}

		$removedPost = $session->identify($posts, 5);
		$session->remove($removedPost);

		try {
			$session->relation($user, 'posts')->attach($removedPost);
			self::fail('Expected removed target error.');
		} catch (StateException) {
			self::assertNull($session->getRelations()->get($session->getRecords()->getByKey($users->getKey(1)), 'posts'));
		}

		// Cardinality errors
		$validPost = $session->identify($posts, 8);

		try {
			$session->relation($user, 'profile')->attach($validPost);
			self::fail('Expected cardinality mismatch on attach.');
		} catch (StateException) {
		}

		try {
			$session->relation($user, 'posts')->set($validPost);
			self::fail('Expected cardinality mismatch on set.');
		} catch (StateException) {
		}

		// Partial existing collection replace()/clear() rejection
		$ownerRecord = $session->getRecords()->getByKey($users->getKey(1));
		self::assertNotNull($ownerRecord);
		$postRecord = $session->getRecords()->getByKey($posts->getKey(8));
		self::assertNotNull($postRecord);
		$session->relation($user, 'posts')->attach($validPost);
		$existingMany = $session->getRelations()->get($ownerRecord, 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $existingMany);

		try {
			$session->relation($user, 'posts')->replace([$validPost]);
			self::fail('Expected non-full replace failure.');
		} catch (StateException) {
			self::assertSame([$postRecord], $existingMany->getItems());
		}

		try {
			$session->relation($user, 'posts')->clear();
			self::fail('Expected non-full clear failure.');
		} catch (StateException) {
			self::assertTrue($existingMany->hasChanges());
		}

		// Unknown-baseline HasOne rejection rolls back
		$profile = $session->identify($profiles, 9);

		try {
			$session->relation($user, 'profile')->set($profile);
			self::fail('Expected unknown-baseline HasOne failure.');
		} catch (StateException) {
			self::assertNull($session->getRelations()->get($ownerRecord, 'profile'));
		}

		// Replace on new owner succeeds
		$newUser = $this->representation(['name' => 'New']);
		$nuq = new SelectQuery($users);
		$session->create($newUser, $nuq->select($nuq->name)->projection());
		$session->relation($newUser, 'posts')->replace([$validPost]);
		$newUserRecord = $session->getRepresentations()->get($newUser)?->requireRootRecord();
		self::assertNotNull($newUserRecord);
		$newMany = $session->getRelations()->get($newUserRecord, 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $newMany);
		self::assertTrue($newMany->isFullyLoaded());
		self::assertSame([$postRecord], $newMany->getItems());
	}

	public function testRejectsRemovedOwnerAndUnmanagedRecordStatesAndAcceptsManagedRecordStateDirectly(): void
	{
		[$users, $posts] = $this->usersWithNullablePosts();
		$session = new Session(new RecordingCommandExecutor());
		$ownerRecord = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$childRecord = RecordState::clean($posts->getKey(2), ['id' => 2, 'title' => 'Post', 'user_id' => null]);
		$session->getRecords()->add($ownerRecord);
		$session->getRecords()->add($childRecord);

		$session->relation($ownerRecord, 'posts')->attach($childRecord);
		$state = $session->getRelations()->get($ownerRecord, 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $state);
		self::assertSame([$childRecord], $state->getAdded());

		$unmanaged = RecordState::new($posts, ['title' => 'Unmanaged']);

		try {
			$session->relation($ownerRecord, 'posts')->attach($unmanaged);
			self::fail('Expected unmanaged target RecordState rejection.');
		} catch (StateException) {
		}

		$unmanagedOwner = RecordState::new($users, ['name' => 'Unmanaged']);

		try {
			$session->relation($unmanagedOwner, 'posts');
			self::fail('Expected unmanaged owner RecordState rejection.');
		} catch (StateException) {
		}

		$session->removeRecord($ownerRecord);
		$this->expectException(StateException::class);
		$this->expectExceptionMessage('removed record');
		$session->relation($ownerRecord, 'posts')->attach($childRecord);
	}

	public function testFullLoadUnknownDetachAndForeignKeyConflictFailFast(): void
	{
		[$users, $posts] = $this->usersWithNullablePosts();
		$session = new Session(new RecordingCommandExecutor());
		$owner = $session->identify($users, 1);
		$ownerRecord = $session->getRecords()->getByKey($users->getKey(1));
		self::assertNotNull($ownerRecord);
		$knownChild = RecordState::clean($posts->getKey(10), ['id' => 10, 'title' => 'Known', 'user_id' => 1]);
		$session->getRecords()->add($knownChild);
		$session->getRelations()->add(ToManyRelationState::full($ownerRecord, 'posts', $this->postSchemaWithId(), [$knownChild]));

		$unknownPost = $session->identify($posts, 11);

		try {
			$session->relation($owner, 'posts')->detach($unknownPost);
			self::fail('Expected full-load unknown detach failure.');
		} catch (StateException) {
			self::assertSame([$knownChild], $session->getRelations()->get($ownerRecord, 'posts')?->getItems());
		}

		$conflictingChild = RecordState::clean($posts->getKey(12), ['id' => 12, 'title' => 'Other', 'user_id' => 99]);
		$session->getRecords()->add($conflictingChild);

		try {
			$session->relation($ownerRecord, 'posts')->detach($conflictingChild);
			self::fail('Expected in-memory FK conflict failure.');
		} catch (StateException) {
			self::assertSame([$knownChild], $session->getRelations()->get($ownerRecord, 'posts')?->getItems());
		}
	}

	public function testIdentifySupportsScalarPrimaryKeyShorthandAndRejectsScalarForCompositeKey(): void
	{
		$registry = new Registry();
		$users = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$accounts = $registry->collection('accounts')->primaryKey('code')->field('code', 'string')->end();
		$memberships = $registry->collection('memberships')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end();

		$session = new Session(new RecordingCommandExecutor());

		$user = $session->identify($users, 42);
		$userByArray = $session->identify($users, ['id' => 42]);
		self::assertSame(
			$session->getRepresentations()->get($user)?->requireRootRecord(),
			$session->getRepresentations()->get($userByArray)?->requireRootRecord(),
		);

		$account = $session->identify($accounts, 'acc-1');
		$accountRecord = $session->getRepresentations()->get($account)?->requireRootRecord();
		self::assertSame('acc-1', $accountRecord?->getValue('code'));

		$membership = $session->identify($memberships, ['tenant_id' => 7, 'user_id' => 9]);
		$membershipByKey = $session->identify($memberships, $memberships->getKey([7, 9]));
		self::assertSame(
			$session->getRepresentations()->get($membership)?->requireRootRecord(),
			$session->getRepresentations()->get($membershipByKey)?->requireRootRecord(),
		);

		$this->expectException(InvalidPrimaryKeyException::class);
		$session->identify($memberships, 7);
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function usersWithNullablePosts(): array
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);

		return [$users, $posts];
	}
}
