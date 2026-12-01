<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Session;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class RelationEditorTest extends TestCase
{
	public function testCardinalityGuardsRejectMismatchedOperations(): void
	{
		[$users] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$owner = $session->identify($users, ['id' => 1]);

		$profileEditor = $session->relation($owner, 'profile');
		foreach ([
			static fn () => $profileEditor->attach($owner),
			static fn () => $profileEditor->detach($owner),
			static fn () => $profileEditor->replace([]),
		] as $call) {
			try {
				$call();
				self::fail('Expected StateException for to-many call on to-one relation.');
			} catch (StateException $exception) {
				self::assertStringContainsString("to-one relation 'profile'", $exception->getMessage());
			}
		}

		$postsEditor = $session->relation($owner, 'posts');
		foreach ([
			static fn () => $postsEditor->set(null),
			static fn () => $postsEditor->clear(),
			static fn () => $postsEditor->baseline($owner),
		] as $call) {
			try {
				$call();
				self::fail('Expected StateException for to-one call on to-many relation.');
			} catch (StateException $exception) {
				self::assertStringContainsString("to-many relation 'posts'", $exception->getMessage());
			}
		}
	}

	public function testRejectsUntrackedUnmanagedWrongCollectionAndRemovedTargets(): void
	{
		[$users, $posts, $profiles] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$session->getRecords()->add($owner);
		$unmanaged = RecordState::clean($posts->getKey(9), ['id' => 9]);
		$wrongCollection = RecordState::clean($profiles->getKey(5), ['id' => 5]);
		$session->getRecords()->add($wrongCollection);
		$removed = RecordState::clean($posts->getKey(8), ['id' => 8]);
		$session->getRecords()->add($removed);
		$removed->markRemoved();

		$editor = $session->relation($owner, 'posts');

		try {
			$editor->attach(new stdClass());
			self::fail('Expected SyncException for untracked DTO.');
		} catch (SyncException) {
		}

		foreach ([$unmanaged, $wrongCollection, $removed] as $invalid) {
			try {
				$editor->attach($invalid);
				self::fail('Expected StateException for invalid target.');
			} catch (StateException) {
			}
		}

		self::assertFalse($session->getRelations()->has($owner, 'posts'));
	}

	public function testDeduplicatesDistinctDtosPointingToSameRecordIdentity(): void
	{
		[$users, $posts] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$owner = $session->identify($users, ['id' => 1]);
		$dtoA = $session->identify($posts, ['id' => 5]);
		$dtoB = (object) ['id' => 5];
		$session->identify($posts, ['id' => 5], $dtoB);
		$record = $session->getRepresentations()->get($dtoA)?->requireRootRecord();
		self::assertInstanceOf(RecordState::class, $record);

		$diff = $session->relation($owner, 'posts')->attach($dtoA, $dtoB);

		self::assertSame([$record], $diff->added);
		self::assertSame([$record], $diff->current);
		self::assertTrue($diff->hasChanges());
	}

	public function testBaselineSeedsToManyAndToOneIncludingNullAndRejectsDirtyReseed(): void
	{
		[$users, $posts] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$session->getRecords()->add($owner);
		$post10 = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		$post11 = RecordState::clean($posts->getKey(11), ['id' => 11, 'user_id' => null]);
		$session->getRecords()->add($post10);
		$session->getRecords()->add($post11);

		$postsEditor = $session->relation($owner, 'posts')->baseline([$post10]);
		self::assertFalse($postsEditor->diff()->hasChanges());
		self::assertSame([$post10], $postsEditor->diff()->baseline);

		$profileEditor = $session->relation($owner, 'profile')->baseline(null);
		self::assertFalse($profileEditor->diff()->hasChanges());
		$profileState = $session->getRelations()->get($owner, 'profile');
		self::assertInstanceOf(ToOneRelationState::class, $profileState);
		self::assertTrue($profileState->isBaselineKnown());

		$postsEditor->attach($post11);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('after edits have already been recorded');

		$postsEditor->baseline([$post10]);
	}

	public function testReplaceRequiresFullBaselineOnExistingOwnerButAllowsNewOwner(): void
	{
		[$users, $posts] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$existingOwner = RecordState::clean($users->getKey(1), ['id' => 1]);
		$newOwner = RecordState::new($users, ['name' => 'New']);
		$p1 = RecordState::clean($posts->getKey(1), ['id' => 1, 'user_id' => 1]);
		$p2 = RecordState::clean($posts->getKey(2), ['id' => 2, 'user_id' => 1]);
		$p3 = RecordState::clean($posts->getKey(3), ['id' => 3, 'user_id' => null]);
		$p4 = RecordState::clean($posts->getKey(4), ['id' => 4, 'user_id' => null]);
		foreach ([$existingOwner, $newOwner, $p1, $p2, $p3, $p4] as $record) {
			$session->getRecords()->add($record);
		}

		try {
			$session->relation($existingOwner, 'posts')->replace([$p2, $p3]);
			self::fail('Expected replace without full baseline on existing owner to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('without a full baseline', $exception->getMessage());
		}

		$diff = $session->relation($existingOwner, 'posts')
			->baseline([$p1, $p2])
			->replace([$p2, $p3]);

		self::assertSame([$p3], $diff->added);
		self::assertSame([$p1], $diff->removed);
		self::assertSame([$p2, $p3], $diff->current);
		self::assertSame([$p1, $p2], $diff->baseline);

		$newDiff = $session->relation($newOwner, 'posts')->replace([$p4]);
		self::assertSame([$p4], $newDiff->added);
	}

	public function testSetAndClearRequireBaselineOnExistingHasOneAndRollBackAtomicallyOnFailure(): void
	{
		[$users, $posts, $profiles] = $this->model();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(1), ['id' => 1]);
		$known = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1]);
		$unknown = RecordState::clean($posts->getKey(99), ['id' => 99, 'user_id' => 2]);
		$oldProfile = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 1]);
		foreach ([$owner, $known, $unknown, $oldProfile] as $record) {
			$session->getRecords()->add($record);
		}

		try {
			$session->relation($owner, 'profile')->clear();
			self::fail('Expected clear on unloaded existing HasOne to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('without a known baseline', $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($owner, 'profile'));

		$profileDiff = $session->relation($owner, 'profile')->baseline($oldProfile)->clear();
		self::assertSame([$oldProfile], $profileDiff->removed);
		self::assertSame([], $profileDiff->current);

		$postsEditor = $session->relation($owner, 'posts')->baseline([$known]);

		try {
			$postsEditor->detach($known, $unknown);
			self::fail('Expected unknown HasMany detach to throw and roll back known removal.');
		} catch (StateException) {
		}

		self::assertSame([$known], $postsEditor->diff()->current);
		self::assertFalse($postsEditor->diff()->hasChanges());
	}

	public function testExplicitEditorDetachTakesPrecedenceOverStaleLoadedDtoOnFlush(): void
	{
		[$users, $posts] = $this->model();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$ownerRecord = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$keepRecord = RecordState::clean($posts->getKey(10), ['id' => 10, 'user_id' => 1, 'title' => 'Keep']);
		$dropRecord = RecordState::clean($posts->getKey(11), ['id' => 11, 'user_id' => 1, 'title' => 'Drop']);
		foreach ([$ownerRecord, $keepRecord, $dropRecord] as $record) {
			$session->getRecords()->add($record);
		}

		$postSchema = new RepresentationSchema($posts);
		$postSchema->addField(new RepresentationFieldSchema('id', $posts, 'id'));
		$postSchema->addField(new RepresentationFieldSchema('title', $posts, 'title'));
		$ownerSchema = new RepresentationSchema($users);
		$ownerSchema->addField(new RepresentationFieldSchema('id', $users, 'id'));
		$ownerSchema->addRelation(new RepresentationRelationSchema('posts', $users, 'posts', $postSchema, loadKnowledge: RelationLoadKnowledge::Full));

		$keepDto = (object) ['id' => 10, 'title' => 'Keep'];
		$dropDto = (object) ['id' => 11, 'title' => 'Drop'];
		$ownerDto = (object) ['id' => 1, 'posts' => [$keepDto, $dropDto]];
		$session->identify($users, ['id' => 1], $ownerDto, $ownerSchema);

		$postsState = ToManyRelationState::full($ownerRecord, 'posts', $postSchema, [$keepRecord, $dropRecord]);
		$session->getRelations()->add($postsState);

		$session->relation($ownerDto, 'posts')->detach($dropDto);
		$session->sync();
		$session->flush();

		self::assertNull($dropRecord->getValue('user_id'));
		self::assertSame([$keepRecord], $postsState->getItems());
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
		$profiles = $registry->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('label', 'string')->end();
		$registry->collection('tags')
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
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->exclusive(true);
		$m2m = $users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		self::assertInstanceOf(M2MRelation::class, $m2m);

		return [$users, $posts, $profiles];
	}
}
