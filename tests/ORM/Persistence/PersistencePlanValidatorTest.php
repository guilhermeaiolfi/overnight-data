<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\CommandBuffer;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Persistence\PersistencePlanValidator;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Session;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class PersistencePlanValidatorTest extends TestCase
{
	public function testCrossOwnerHasManyAttachConflictThrowsAndRollsBackAndBlocksFlush(): void
	{
		[$users, $posts] = $this->userPostsModel();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$user1 = RecordState::clean($users->getKey(1), ['id' => 1]);
		$user2 = RecordState::clean($users->getKey(2), ['id' => 2]);
		$post = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => null]);
		foreach ([$user1, $user2, $post] as $record) {
			$session->getRecords()->add($record);
		}

		$session->relation($user1, 'posts')->attach($post);

		try {
			$session->relation($user2, 'posts')->attach($post);
			self::fail('Expected cross-owner HasMany attach conflict to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}

		self::assertFalse($session->getRelations()->has($user2, 'posts'));
		self::assertNull($post->getValue('user_id'));

		// Bypassing RelationEditor via raw ToManyRelationState is still caught at flush().
		$rawState = new ToManyRelationState($user2, 'posts', new RepresentationSchema($posts));
		$rawState->add($post);
		$session->getRelations()->add($rawState);

		try {
			$session->flush();
			self::fail('Expected flush() to reject cross-owner HasMany attach conflict.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}

		self::assertSame([], $executor->getCommands());
		self::assertNull($post->getValue('user_id'));
		self::assertTrue($post->isClean());
	}

	public function testCrossOwnerDetachAndAttachConflictIsOrderIndependent(): void
	{
		[$users, $posts] = $this->userPostsModel();

		// Order A: user1 detaches first, then user2 attaches -> rejected and rolled back.
		$sessionA = new Session(new RecordingCommandExecutor());
		$u1A = RecordState::clean($users->getKey(1), ['id' => 1]);
		$u2A = RecordState::clean($users->getKey(2), ['id' => 2]);
		$pA = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		foreach ([$u1A, $u2A, $pA] as $record) {
			$sessionA->getRecords()->add($record);
		}
		$sessionA->getRelations()->add(ToManyRelationState::full($u1A, 'posts', new RepresentationSchema($posts), [$pA]));
		$sessionA->relation($u1A, 'posts')->detach($pA);

		try {
			$sessionA->relation($u2A, 'posts')->attach($pA);
			self::fail('Expected detach + attach conflict to throw when attach runs second.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}
		self::assertFalse($sessionA->getRelations()->has($u2A, 'posts'));

		// Order B: user2 attaches first, then user1 detaches -> rejected and rolled back.
		$sessionB = new Session(new RecordingCommandExecutor());
		$u1B = RecordState::clean($users->getKey(1), ['id' => 1]);
		$u2B = RecordState::clean($users->getKey(2), ['id' => 2]);
		$pB = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		foreach ([$u1B, $u2B, $pB] as $record) {
			$sessionB->getRecords()->add($record);
		}
		$sessionB->getRelations()->add(ToManyRelationState::full($u1B, 'posts', new RepresentationSchema($posts), [$pB]));
		$sessionB->relation($u2B, 'posts')->attach($pB);

		try {
			$sessionB->relation($u1B, 'posts')->detach($pB);
			self::fail('Expected attach + detach conflict to throw when detach runs second.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}
		self::assertSame([$pB], $sessionB->getRelations()->get($u1B, 'posts')?->getItems());
		self::assertFalse($sessionB->getRelations()->get($u1B, 'posts')?->hasChanges() ?? true);

		// Raw states bypassing RelationEditor are also rejected at flush() regardless of store order.
		$rawFlushExecutor = new RecordingCommandExecutor();
		$rawSession = new Session($rawFlushExecutor);
		$rawU1 = RecordState::clean($users->getKey(1), ['id' => 1]);
		$rawU2 = RecordState::clean($users->getKey(2), ['id' => 2]);
		$rawPost = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		foreach ([$rawU1, $rawU2, $rawPost] as $record) {
			$rawSession->getRecords()->add($record);
		}
		$rawDetach = ToManyRelationState::full($rawU1, 'posts', new RepresentationSchema($posts), [$rawPost]);
		$rawDetach->remove($rawPost);
		$rawAttach = new ToManyRelationState($rawU2, 'posts', new RepresentationSchema($posts));
		$rawAttach->add($rawPost);
		$rawSession->getRelations()->add($rawDetach);
		$rawSession->getRelations()->add($rawAttach);

		try {
			$rawSession->flush();
			self::fail('Expected flush() to reject conflicting detach + attach.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}
		self::assertSame([], $rawFlushExecutor->getCommands());
		self::assertSame(1, $rawPost->getValue('user_id'));
	}

	public function testCrossRelationHasManyAndBelongsToRejectsConflictAndAllowsCompatibleOwner(): void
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

		try {
			$conflictSession->relation($post, 'author')->set($user2);
			self::fail('Expected conflicting HasMany + BelongsTo writes to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}
		self::assertFalse($conflictSession->getRelations()->has($post, 'author'));

		// Raw bypass caught on flush() too.
		$rawAuthor = new ToOneRelationState($post, 'author', new RepresentationSchema($users));
		$rawAuthor->set($user2);
		$conflictSession->getRelations()->add($rawAuthor);

		try {
			$conflictSession->flush();
			self::fail('Expected flush() to reject conflicting HasMany + BelongsTo writes.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}

		// Compatible same existing owner succeeds cleanly.
		$okSession = new Session(new RecordingCommandExecutor());
		$okUser = RecordState::clean($users->getKey(1), ['id' => 1]);
		$okPost = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => null]);
		$okSession->getRecords()->add($okUser);
		$okSession->getRecords()->add($okPost);
		$okSession->relation($okUser, 'posts')->attach($okPost);
		$okSession->relation($okPost, 'author')->set($okUser);
		$okSession->flush();
		self::assertSame(1, $okPost->getValue('user_id'));

		// Compatible same new owner (equal unresolved ValueRefs) also succeeds cleanly.
		$newOwnerSession = new Session(new RecordingCommandExecutor());
		$newUser = RecordState::new($users);
		$newPost = RecordState::clean($posts->getKey(11), ['id' => 11, 'user_id' => null]);
		$newOwnerSession->getRecords()->add($newUser);
		$newOwnerSession->getRecords()->add($newPost);
		$newOwnerSession->relation($newUser, 'posts')->attach($newPost);
		$newOwnerSession->relation($newPost, 'author')->set($newUser);
		self::assertCount(1, $newOwnerSession->relation($newPost, 'author')->diff()->getAdded());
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

		try {
			$session->relation($userB, 'profile')->set($profile1);
			self::fail('Expected mutual HasOne swap to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'profiles.user_id' on record", $exception->getMessage());
		}
		self::assertSame($profile2, $session->getRelations()->get($userB, 'profile')?->getTarget());
		self::assertFalse($session->getRelations()->get($userB, 'profile')?->hasChanges() ?? true);

		// Bypassing RelationEditor caught on flush() too.
		$userBProfile = $session->getRelations()->get($userB, 'profile');
		self::assertInstanceOf(ToOneRelationState::class, $userBProfile);
		$userBProfile->set($profile1);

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

	public function testExclusiveHasManyDetachConflictsWithOtherOwnerAttach(): void
	{
		[$users, $posts] = $this->userPostsModel(exclusive: true);
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$user1 = RecordState::clean($users->getKey(1), ['id' => 1]);
		$user2 = RecordState::clean($users->getKey(2), ['id' => 2]);
		$post = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		foreach ([$user1, $user2, $post] as $record) {
			$session->getRecords()->add($record);
		}
		$session->getRelations()->add(ToManyRelationState::full($user1, 'posts', new RepresentationSchema($posts), [$post]));
		$session->relation($user1, 'posts')->detach($post);

		try {
			$session->relation($user2, 'posts')->attach($post);
			self::fail('Expected write against relation-deleted record to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for deletion while another relation writes to it', $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($user2, 'posts'));

		$rawAttach = new ToManyRelationState($user2, 'posts', new RepresentationSchema($posts));
		$rawAttach->add($post);
		$session->getRelations()->add($rawAttach);

		try {
			$session->flush();
			self::fail('Expected flush() to reject exclusive delete vs attach conflict.');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for deletion while another relation writes to it', $exception->getMessage());
		}
		self::assertSame([], $executor->getCommands());
		self::assertFalse($post->isRemoved());
	}

	public function testExplicitRemoveAllowsNoOpAttachAndNullableDetachWhileRejectingMutatingWrite(): void
	{
		[$users, $posts] = $this->userPostsModel();

		// 1. No-op retain (matching FK) + remove() succeeds with DeleteCommand.
		$retainExecutor = new RecordingCommandExecutor();
		$retainSession = new Session($retainExecutor);
		$owner1 = RecordState::clean($users->getKey(1), ['id' => 1]);
		$retainedPost = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		$retainSession->getRecords()->add($owner1);
		$retainSession->getRecords()->add($retainedPost);
		$retainSession->relation($owner1, 'posts')->attach($retainedPost);
		$retainSession->remove($retainedPost);
		$retainSession->flush();

		self::assertCount(1, $retainExecutor->getCommands());
		self::assertInstanceOf(DeleteCommand::class, $retainExecutor->getCommands()[0]);

		// 2. Mutating FK attach (user2 != 1) + remove() throws at flush().
		$conflictExecutor = new RecordingCommandExecutor();
		$conflictSession = new Session($conflictExecutor);
		$owner2 = RecordState::clean($users->getKey(2), ['id' => 2]);
		$movedPost = RecordState::clean($posts->getKey(11), ['id' => 11, 'user_id' => 1]);
		$conflictSession->getRecords()->add($owner2);
		$conflictSession->getRecords()->add($movedPost);
		$conflictSession->relation($owner2, 'posts')->attach($movedPost);
		$conflictSession->remove($movedPost);

		try {
			$conflictSession->flush();
			self::fail('Expected mutating FK write on removed record to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for deletion while another relation writes to it', $exception->getMessage());
		}
		self::assertSame([], $conflictExecutor->getCommands());
		self::assertSame(1, $movedPost->getValue('user_id'));

		// 3. remove() + nullable detach() succeeds with guarded DeleteCommand.
		$detachExecutor = new RecordingCommandExecutor();
		$detachSession = new Session($detachExecutor);
		$owner3 = RecordState::clean($users->getKey(1), ['id' => 1]);
		$droppedPost = RecordState::clean($posts->getKey(12), ['id' => 12, 'user_id' => 1]);
		$detachSession->getRecords()->add($owner3);
		$detachSession->getRecords()->add($droppedPost);
		$detachSession->relation($owner3, 'posts')->detach($droppedPost);
		$detachSession->remove($droppedPost);
		$detachSession->flush();

		self::assertCount(1, $detachExecutor->getCommands());
		$delete = $detachExecutor->getCommands()[0];
		self::assertInstanceOf(DeleteCommand::class, $delete);
		self::assertCount(1, $delete->getConditions());
	}

	public function testManyToManyAttachToRemovedTargetThrowsWhileDetachSucceeds(): void
	{
		$registry = new Registry();
		$tags = $registry->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$users = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$registry->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();

		// Raw M2M attach after remove() throws at flush().
		$attachExecutor = new RecordingCommandExecutor();
		$attachSession = new Session($attachExecutor);
		$owner = RecordState::clean($users->getKey(1), ['id' => 1]);
		$removedTag = RecordState::clean($tags->getKey(5), ['id' => 5]);
		$attachSession->getRecords()->add($owner);
		$attachSession->getRecords()->add($removedTag);
		$rawAttach = new ToManyRelationState($owner, 'tags', new RepresentationSchema($tags));
		$rawAttach->add($removedTag);
		$attachSession->getRelations()->add($rawAttach);
		$attachSession->remove($removedTag);

		try {
			$attachSession->flush();
			self::fail('Expected M2M attach to removed target to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for deletion while another relation writes to it', $exception->getMessage());
		}
		self::assertSame([], $attachExecutor->getCommands());

		// M2M detach of a removed tag succeeds (deletes pivot + deletes tag).
		$detachExecutor = new RecordingCommandExecutor();
		$detachSession = new Session($detachExecutor);
		$detachOwner = RecordState::clean($users->getKey(1), ['id' => 1]);
		$detachTag = RecordState::clean($tags->getKey(5), ['id' => 5]);
		$detachSession->getRecords()->add($detachOwner);
		$detachSession->getRecords()->add($detachTag);
		$detachSession->remove($detachTag);
		$detachSession->relation($detachOwner, 'tags')->detach($detachTag);
		$detachSession->flush();

		self::assertCount(2, $detachExecutor->getCommands());
		self::assertInstanceOf(DeleteCommand::class, $detachExecutor->getCommands()[0]);
		self::assertInstanceOf(DeleteCommand::class, $detachExecutor->getCommands()[1]);
	}

	public function testExistingRecordPkMutationRejectedWhileMatchingPkNoOpAndNewRecordSucceed(): void
	{
		$registry = new Registry();
		$profiles = $registry->collection('profiles')->primaryKey('id')->field('id', 'int')->end();
		$users = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('id');

		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$user = RecordState::clean($users->getKey(1), ['id' => 1]);
		$otherProfile = RecordState::clean($profiles->getKey(2), ['id' => 2]);
		$sameProfile = RecordState::clean($profiles->getKey(1), ['id' => 1]);
		foreach ([$user, $otherProfile, $sameProfile] as $record) {
			$session->getRecords()->add($record);
		}
		$session->getRelations()->add(ToOneRelationState::known($user, 'profile', new RepresentationSchema($profiles)));

		try {
			$session->relation($user, 'profile')->set($otherProfile);
			self::fail('Expected existing-record PK mutation via HasOne to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Cannot edit primary key field 'profiles.id' on existing record", $exception->getMessage());
		}
		self::assertTrue($session->relation($user, 'profile')->diff()->isEmpty());

		// Also rejects unresolved ValueRef pointing to a new owner onto an existing profile.
		$newUser = RecordState::new($users);
		$session->getRecords()->add($newUser);

		try {
			$session->relation($newUser, 'profile')->set($sameProfile);
			self::fail('Expected unresolved PK overwrite on existing profile to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Cannot edit primary key field 'profiles.id' on existing record", $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($newUser, 'profile'));

		// Raw state bypass rejected at flush() too.
		$rawRef = ToOneRelationState::known($user, 'profile', new RepresentationSchema($profiles));
		$rawRef->set($otherProfile);
		$session->getRelations()->remove($user, 'profile');
		$session->getRelations()->add($rawRef);

		try {
			$session->flush();
			self::fail('Expected flush() to reject existing-record PK mutation.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Cannot edit primary key field 'profiles.id' on existing record", $exception->getMessage());
		}
		self::assertSame(['id' => 2], $otherProfile->getValues());

		// Matching no-op PK write on existing record succeeds.
		$noopSession = new Session($executor);
		$noopOwner = RecordState::clean($users->getKey(1), ['id' => 1]);
		$noopTarget = RecordState::clean($profiles->getKey(1), ['id' => 1]);
		$noopSession->getRecords()->add($noopOwner);
		$noopSession->getRecords()->add($noopTarget);
		$noopSession->getRelations()->add(ToOneRelationState::known($noopOwner, 'profile', new RepresentationSchema($profiles)));
		$noopSession->relation($noopOwner, 'profile')->set($noopTarget);
		$noopSession->flush();
		self::assertSame([], $executor->getCommands());

		// Brand-new target receives ValueRef on its PK cleanly.
		$newTarget = RecordState::new($profiles);
		$noopSession->getRecords()->add($newTarget);
		$noopSession->getRelations()->add(ToOneRelationState::known($newUser, 'profile', new RepresentationSchema($profiles)));
		$noopSession->getRecords()->add($newUser);
		$noopSession->relation($newUser, 'profile')->set($newTarget);
		self::assertSame([$newTarget], $noopSession->relation($newUser, 'profile')->diff()->getAdded());
	}

	public function testMissingNonPkJoinFieldOnExistingRecordThrowsForFkAndM2m(): void
	{
		// 1. FK write (HasMany)
		$registry = new Registry();
		$employees = $registry->collection('employees')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('department_code', 'string')->end();
		$departments = $registry->collection('departments')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$departments->hasMany('employees', 'employees')->innerKey('code')->outerKey('department_code')->nullable(true);

		$fkSession = new Session(new RecordingCommandExecutor());
		$department = RecordState::clean($departments->getKey(1), ['id' => 1]);
		$employee = RecordState::clean($employees->getKey(10), ['id' => 10, 'department_code' => null]);
		$fkSession->getRecords()->add($department);
		$fkSession->getRecords()->add($employee);

		try {
			$fkSession->relation($department, 'employees')->attach($employee);
			self::fail('Expected missing non-PK join field on existing owner to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("is missing required key field 'code'", $exception->getMessage());
		}
		self::assertFalse($fkSession->getRelations()->has($department, 'employees'));

		// 2. M2M through command
		$m2mRegistry = new Registry();
		$tags = $m2mRegistry->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$users = $m2mRegistry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$m2mRegistry->collection('user_tag')
			->field('user_code', 'string')->end()
			->field('tag_id', 'int')->end();
		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('code')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_code')
				->outerKey('tag_id')
				->end();

		$m2mExecutor = new RecordingCommandExecutor();
		$m2mSession = new Session($m2mExecutor);
		$user = RecordState::clean($users->getKey(1), ['id' => 1]);
		$tag = RecordState::clean($tags->getKey(5), ['id' => 5]);
		$m2mSession->getRecords()->add($user);
		$m2mSession->getRecords()->add($tag);

		try {
			$m2mSession->relation($user, 'tags')->attach($tag);
			self::fail('Expected missing non-PK join field in M2M through command to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("is missing required key field 'code'", $exception->getMessage());
		}
		self::assertFalse($m2mSession->getRelations()->has($user, 'tags'));

		// Bypassing via raw state is blocked at flush().
		$rawM2m = new ToManyRelationState($user, 'tags', new RepresentationSchema($tags));
		$rawM2m->add($tag);
		$m2mSession->getRelations()->add($rawM2m);

		try {
			$m2mSession->flush();
			self::fail('Expected flush() to reject missing non-PK join field in M2M through command.');
		} catch (StateException $exception) {
			self::assertStringContainsString("is missing required key field 'code'", $exception->getMessage());
		}
		self::assertSame([], $m2mExecutor->getCommands());
	}

	public function testUnresolvedGeneratedKeyCyclesThrowWhileConcreteKeysAndOrderedRecordsRespectRules(): void
	{
		$registry = new Registry();
		$nodes = $registry->collection('nodes')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('parent_id', 'int')->end();
		$nodes->belongsTo('parent', 'nodes')->innerKey('parent_id')->outerKey('id')->nullable(true);

		$session = new Session(new RecordingCommandExecutor());
		$selfNode = RecordState::new($nodes);
		$nodeA = RecordState::new($nodes);
		$nodeB = RecordState::new($nodes);
		$nodeC = RecordState::new($nodes);
		$prelinkedA = RecordState::new($nodes);
		$prelinkedB = RecordState::new($nodes, ['parent_id' => ValueRef::field($prelinkedA, 'id')]);
		foreach ([$selfNode, $nodeA, $nodeB, $nodeC, $prelinkedA, $prelinkedB] as $record) {
			$session->getRecords()->add($record);
		}

		// 1. Self-cycle
		try {
			$session->relation($selfNode, 'parent')->set($selfNode);
			self::fail('Expected self-cycle to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Circular unresolved key dependency on 'nodes' record", $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($selfNode, 'parent'));

		// 2. 2-node cycle
		$session->relation($nodeA, 'parent')->set($nodeB);

		try {
			$session->relation($nodeB, 'parent')->set($nodeA);
			self::fail('Expected 2-node cycle to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Circular unresolved generated-key dependency detected across relation edits.', $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($nodeB, 'parent'));

		// 3. 3-node cycle
		$session->relation($nodeB, 'parent')->set($nodeC);

		try {
			$session->relation($nodeC, 'parent')->set($nodeA);
			self::fail('Expected 3-node cycle to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Circular unresolved generated-key dependency detected across relation edits.', $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($nodeC, 'parent'));

		// 4. Mixed pre-existing RecordState ValueRef + relation edit cycle
		try {
			$session->relation($prelinkedA, 'parent')->set($prelinkedB);
			self::fail('Expected mixed RecordState ValueRef + relation cycle to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Circular unresolved generated-key dependency detected across relation edits.', $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($prelinkedA, 'parent'));

		// 5. Explicit requireRecordOrder cycle on active records via PersistencePlanValidator
		$first = RecordState::new($nodes);
		$second = RecordState::new($nodes);
		$orderContext = new PersistenceContext(new SessionContext(), new CommandBuffer());
		$orderContext->getRecords()->add($first);
		$orderContext->getRecords()->add($second);
		$orderContext->requireRecordOrder($first, $second);
		$orderContext->requireRecordOrder($second, $first);

		try {
			(new PersistencePlanValidator())->validate($orderContext);
			self::fail('Expected cyclic record ordering dependency to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Circular unresolved generated-key dependency detected across relation edits.', $exception->getMessage());
		}

		// 6. Concrete application-assigned keys (no unresolved ValueRefs) flush cleanly even in a mutual cycle.
		$concreteExecutor = new RecordingCommandExecutor();
		$concreteSession = new Session($concreteExecutor);
		$cA = RecordState::new($nodes, ['id' => 1]);
		$cB = RecordState::new($nodes, ['id' => 2]);
		$concreteSession->getRecords()->add($cA);
		$concreteSession->getRecords()->add($cB);
		$concreteSession->relation($cA, 'parent')->set($cB);
		$concreteSession->relation($cB, 'parent')->set($cA);
		$concreteSession->flush();

		self::assertCount(2, $concreteExecutor->getCommands());
		self::assertSame(2, $cA->getValue('parent_id'));
		self::assertSame(1, $cB->getValue('parent_id'));
	}

	public function testRelationEditorFailsFastAndRollsBackOnNonNullableNonExclusiveUnlinks(): void
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();
		$profiles = $registry->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(false)->exclusive(false);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(false)->exclusive(false);
		$posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->nullable(false);

		$session = new Session(new RecordingCommandExecutor());
		$user = RecordState::clean($users->getKey(1), ['id' => 1]);
		$post = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		$profile = RecordState::clean($profiles->getKey(20), ['id' => 20, 'user_id' => 1]);
		foreach ([$user, $post, $profile] as $record) {
			$session->getRecords()->add($record);
		}

		$postsState = ToManyRelationState::full($user, 'posts', new RepresentationSchema($posts), [$post]);
		$session->getRelations()->add($postsState);

		$profileState = ToOneRelationState::known($user, 'profile', new RepresentationSchema($profiles), $profile);
		$session->getRelations()->add($profileState);

		try {
			$session->relation($user, 'posts')->detach($post);
			self::fail('Expected non-nullable/non-exclusive HasMany::detach() to fail fast.');
		} catch (RelationPersistenceException $exception) {
			self::assertStringContainsString('not nullable', $exception->getMessage());
		}
		self::assertSame([], $postsState->getRemoved());
		self::assertFalse($postsState->hasChanges());

		try {
			$session->relation($user, 'profile')->clear();
			self::fail('Expected non-nullable/non-exclusive HasOne::clear() to fail fast.');
		} catch (RelationPersistenceException $exception) {
			self::assertStringContainsString('not nullable', $exception->getMessage());
		}
		self::assertSame($profile, $profileState->getTarget());
		self::assertFalse($profileState->hasChanges());

		try {
			$session->relation($post, 'author')->clear();
			self::fail('Expected non-nullable BelongsTo::clear() to fail fast.');
		} catch (RelationPersistenceException $exception) {
			self::assertStringContainsString('not nullable', $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($post, 'author'));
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
