<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Persistence\ChangeSet;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RelationLoadKnowledge;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class ChangeSetTest extends TestCase
{
	use OrmFixture;

	public function testCaptureIncludesChangedRecordsCleanRecordsAndRelationChangesWithLoadKnowledge(): void
	{
		$users = $this->users();
		$posts = $this->posts();
		$profiles = $this->profiles();

		$cleanUser = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Clean']);
		$dirtyUser = RecordState::clean($users->getKey(2), ['id' => 2, 'name' => 'Before']);
		$dirtyUser->setValue('name', 'After');
		$newPost = RecordState::new($posts, ['title' => 'Draft']);
		$removedPost = RecordState::clean($posts->getKey(9), ['id' => 9, 'user_id' => 1]);
		$removedPost->markRemoved();
		$cleanProfile = RecordState::clean($profiles->getKey(5), ['id' => 5, 'label' => 'Bio']);

		$records = new RecordStateStore();
		foreach ([$cleanUser, $dirtyUser, $newPost, $removedPost, $cleanProfile] as $state) {
			$records->add($state);
		}

		$fullMany = ToManyRelationState::full($cleanUser, 'posts', $this->postSchema(), []);
		$fullMany->add($newPost);

		$partialMany = ToManyRelationState::partial($dirtyUser, 'posts', $this->postSchema(), [$removedPost]);
		$partialMany->remove($removedPost);

		$unknownOne = new ToOneRelationState($cleanUser, 'profile', $this->postSchema());
		$unknownOne->set($cleanProfile);

		$knownOne = ToOneRelationState::known($dirtyUser, 'profile', $this->postSchema(), $cleanProfile);
		$knownOne->clear();

		$relations = new RelationStateStore();
		$relations->add($fullMany);
		$relations->add($partialMany);
		$relations->add($unknownOne);
		$relations->add($knownOne);

		$changeSet = ChangeSet::capture(new SessionContext($records, relations: $relations));

		self::assertFalse($changeSet->isEmpty());
		self::assertCount(3, $changeSet->getRecords());
		self::assertCount(5, $changeSet->getAllRecords());
		self::assertInstanceOf(RecordSnapshot::class, $changeSet->getRecord($cleanUser->getStateHash()));
		self::assertTrue($changeSet->getRecord($cleanUser->getStateHash())?->isClean());
		self::assertNull($changeSet->getRecord('nonexistent'));

		$changes = $changeSet->getRelationChanges();
		self::assertCount(4, $changes);

		self::assertInstanceOf(ToManyRelationChange::class, $changes[0]);
		self::assertSame(RelationLoadKnowledge::Full, $changes[0]->getLoadKnowledge());
		self::assertTrue($changes[0]->isFullyLoaded());
		self::assertCount(1, $changes[0]->getAdded());

		self::assertInstanceOf(ToManyRelationChange::class, $changes[1]);
		self::assertSame(RelationLoadKnowledge::Partial, $changes[1]->getLoadKnowledge());
		self::assertTrue($changes[1]->isPartiallyLoaded());
		self::assertCount(1, $changes[1]->getBaselineItems());
		self::assertCount(1, $changes[1]->getRemoved());

		self::assertInstanceOf(ToOneRelationChange::class, $changes[2]);
		self::assertSame(RelationLoadKnowledge::Unknown, $changes[2]->getLoadKnowledge());
		self::assertTrue($changes[2]->isUnloaded());
		self::assertSame($cleanProfile->getStateHash(), $changes[2]->getTarget()?->getStateHash());

		self::assertInstanceOf(ToOneRelationChange::class, $changes[3]);
		self::assertSame(RelationLoadKnowledge::Full, $changes[3]->getLoadKnowledge());
		self::assertTrue($changes[3]->isBaselineKnown());
		self::assertNull($changes[3]->getTarget());
		self::assertSame($cleanProfile->getStateHash(), $changes[3]->getBaselineTarget()?->getStateHash());
	}

	public function testCaptureReturnsEmptyChangeSetWhenOnlyCleanStateExists(): void
	{
		$users = $this->users();
		$clean = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$records = new RecordStateStore();
		$records->add($clean);

		$changeSet = ChangeSet::capture(new SessionContext($records));

		self::assertTrue($changeSet->isEmpty());
		self::assertSame([], $changeSet->getRecords());
		self::assertSame([], $changeSet->getRelationChanges());
		self::assertCount(1, $changeSet->getAllRecords());
	}

	public function testCaptureRejectsUnmanagedOwner(): void
	{
		$owner = RecordState::new($this->users(), ['name' => 'Unmanaged']);
		$target = RecordState::new($this->posts(), ['title' => 'Post']);
		$records = new RecordStateStore();
		$records->add($target);
		$relation = new ToManyRelationState($owner, 'posts', $this->postSchema());
		$relation->add($target);
		$relations = new RelationStateStore();
		$relations->add($relation);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'posts' owner RecordState is not managed by the session.");

		ChangeSet::capture(new SessionContext($records, relations: $relations));
	}

	public function testCaptureRejectsUnmanagedTarget(): void
	{
		$owner = RecordState::new($this->users(), ['name' => 'Managed']);
		$target = RecordState::new($this->posts(), ['title' => 'Unmanaged']);
		$records = new RecordStateStore();
		$records->add($owner);
		$relation = new ToManyRelationState($owner, 'posts', $this->postSchema());
		$relation->add($target);
		$relations = new RelationStateStore();
		$relations->add($relation);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'posts' target RecordState is not managed by the session.");

		ChangeSet::capture(new SessionContext($records, relations: $relations));
	}

	public function testCaptureRejectsUnsupportedRelationStateImplementation(): void
	{
		$owner = RecordState::new($this->users(), ['name' => 'Managed']);
		$records = new RecordStateStore();
		$records->add($owner);
		$unsupported = new class ($owner) implements RelationStateInterface {
			public function __construct(
				private readonly RecordState $owner,
			) {
			}

			public function getOwner(): RecordState
			{
				return $this->owner;
			}

			public function getRelationName(): string
			{
				return 'posts';
			}

			public function hasChanges(): bool
			{
				return true;
			}

			public function clearChanges(): void
			{
			}
		};
		$relations = new RelationStateStore();
		$relations->add($unsupported);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Unsupported relation state");

		ChangeSet::capture(new SessionContext($records, relations: $relations));
	}

	public function testDirectConstructorIndexesRelationEndpointsWhenAllRecordsOmitted(): void
	{
		$users = $this->users();
		$posts = $this->posts();
		$owner = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$post = RecordSnapshot::clean($posts->getKey(2), ['id' => 2]);

		$changeSet = new ChangeSet(
			relationChanges: [
				new ToManyRelationChange($owner, 'posts', [], [$post], [], RelationLoadKnowledge::Unknown),
			],
		);

		self::assertSame($owner, $changeSet->getRecord($owner->getStateHash()));
		self::assertSame($post, $changeSet->getRecord($post->getStateHash()));
		self::assertCount(2, $changeSet->getAllRecords());
	}
}
