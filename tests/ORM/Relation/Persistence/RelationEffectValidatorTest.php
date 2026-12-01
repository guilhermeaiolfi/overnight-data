<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Session;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class RelationEffectValidatorTest extends TestCase
{
	public function testCrossOwnerConflictingFkWritesThrowsAndRollsBackEditorAndBlocksFlush(): void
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
			self::fail('Expected cross-owner conflicting FK write to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}

		self::assertFalse($session->getRelations()->has($user2, 'posts'));
		self::assertNull($post->getValue('user_id'));

		$rawState = new ToManyRelationState($user2, 'posts', new RepresentationSchema($posts));
		$rawState->add($post);
		$session->getRelations()->add($rawState);

		try {
			$session->flush();
			self::fail('Expected flush() to reject cross-owner conflicting FK writes.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting relation writes to 'posts.user_id' on record", $exception->getMessage());
		}

		self::assertSame([], $executor->getCommands());
		self::assertNull($post->getValue('user_id'));
	}

	public function testCrossOwnerDeleteVsWriteConflictsWhileExplicitRemoveAllowsNoOpRetainOnFlush(): void
	{
		[$users, $posts] = $this->userPostsModel(exclusivePosts: true);
		$session = new Session(new RecordingCommandExecutor());
		$user1 = RecordState::clean($users->getKey(1), ['id' => 1]);
		$user2 = RecordState::clean($users->getKey(2), ['id' => 2]);
		$post = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		foreach ([$user1, $user2, $post] as $record) {
			$session->getRecords()->add($record);
		}

		$session->relation($user1, 'posts')->baseline([$post])->detach($post);

		try {
			$session->relation($user2, 'posts')->attach($post);
			self::fail('Expected write against relation-deleted record to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for deletion while another relation writes to it', $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($user2, 'posts'));

		$executor = new RecordingCommandExecutor();
		$removeSession = new Session($executor);
		$owner = RecordState::clean($users->getKey(1), ['id' => 1]);
		$retainedPost = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		$removeSession->getRecords()->add($owner);
		$removeSession->getRecords()->add($retainedPost);
		$removeSession->relation($owner, 'posts')->attach($retainedPost);
		$removeSession->remove($retainedPost);

		$removeSession->flush();

		$commands = $executor->getCommands();
		self::assertCount(1, $commands);
		self::assertInstanceOf(DeleteCommand::class, $commands[0]);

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
			self::fail('Expected mutating FK write on removed record to throw at flush().');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for deletion while another relation writes to it', $exception->getMessage());
		}

		self::assertSame([], $conflictExecutor->getCommands());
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

		$profileEditor = $session->relation($user, 'profile')->baseline(null);

		try {
			$profileEditor->set($otherProfile);
			self::fail('Expected existing-record PK mutation via HasOne to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Cannot edit primary key field 'profiles.id' on existing record", $exception->getMessage());
		}
		self::assertFalse($profileEditor->diff()->hasChanges());
		self::assertSame([], $profileEditor->diff()->current);

		$profileEditor->set($sameProfile);
		$session->flush();
		self::assertSame([], $executor->getCommands());

		$newUser = RecordState::new($users);
		$newProfile = RecordState::new($profiles);
		$session->getRecords()->add($newUser);
		$session->getRecords()->add($newProfile);
		$session->relation($newUser, 'profile')->set($newProfile);

		$plannedValues = $session->relationEffects()->plannedValuesFor($newProfile);
		self::assertIsArray($plannedValues);
		self::assertInstanceOf(ValueRef::class, $plannedValues['id'] ?? null);
	}

	public function testMissingNonPkJoinFieldOnExistingOwnerThrows(): void
	{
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

		$session = new Session(new RecordingCommandExecutor());
		$department = RecordState::clean($departments->getKey(1), ['id' => 1]);
		$employee = RecordState::clean($employees->getKey(10), ['id' => 10, 'department_code' => null]);
		$session->getRecords()->add($department);
		$session->getRecords()->add($employee);

		try {
			$session->relation($department, 'employees')->attach($employee);
			self::fail('Expected missing non-PK join field on existing owner to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("is missing required key field 'code'", $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($department, 'employees'));
	}

	public function testSelfAndMultiNodeUnresolvedGeneratedKeyCyclesThrowAndRollBack(): void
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
		foreach ([$selfNode, $nodeA, $nodeB] as $record) {
			$session->getRecords()->add($record);
		}

		try {
			$session->relation($selfNode, 'parent')->set($selfNode);
			self::fail('Expected self-relation unresolved generated-key cycle to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Circular unresolved key dependency on 'nodes' record", $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($selfNode, 'parent'));

		$session->relation($nodeA, 'parent')->set($nodeB);

		try {
			$session->relation($nodeB, 'parent')->set($nodeA);
			self::fail('Expected 2-node unresolved generated-key cycle to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Circular unresolved generated-key dependency detected across relation edits.', $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($nodeB, 'parent'));
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function userPostsModel(bool $exclusivePosts = false): array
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
		if ($exclusivePosts) {
			$relation->exclusive(true);
		} else {
			$relation->nullable(true);
		}

		return [$users, $posts];
	}
}
