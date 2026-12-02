<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Sync;

use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\Sync\RepresentationSyncer;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Support\RecordingCommandExecutor;
use Tests\ON\Data\Support\Relation\RecordingRelationPersistencePlanner;

final class RepresentationSyncerTest extends TestCase
{
	use OrmFixture;

	protected function setUp(): void
	{
		RecordingRelationPersistencePlanner::reset();
	}

	public function testSyncAllRepresentationStatesUpdatesScalarRecordStateValues(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1']);

		$result = $this->syncer()->sync(
			$this->context(
				$this->representations($this->tracked($this->representation(['name' => 'A2']), $this->userSchemaFor($record), [$record])),
				$this->records($record)
			)
		);

		self::assertSame('A2', $record->getValue('name'));
		self::assertTrue($result->hasChanges());
	}

	public function testSyncOneRepresentationStateUpdatesOnlyThatRepresentation(): void
	{
		$first = RecordState::new($this->users(), ['name' => 'A1']);
		$second = RecordState::new($this->users(), ['name' => 'B1']);
		$firstRepresentation = $this->representation(['name' => 'A2']);
		$secondRepresentation = $this->representation(['name' => 'B2']);

		$this->syncer()->sync(
			$this->context(
				$this->representations(
					$this->tracked($firstRepresentation, $this->userSchemaFor($first), [$first]),
					$this->tracked($secondRepresentation, $this->userSchemaFor($second), [$second])
				),
				$this->records($first, $second)
			),
			$firstRepresentation
		);

		self::assertSame('A2', $first->getValue('name'));
		self::assertSame('B1', $second->getValue('name'));
	}

	public function testSyncOneUnRepresentationStateThrowsSyncException(): void
	{
		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('untracked');

		$this->syncer()->sync(new SessionContext(), new stdClass());
	}

	public function testSyncDoesNotInferRelationMembershipFromExistingRepresentationProperties(): void
	{
		$owner = RecordState::clean($this->users()->getKey(1), ['id' => 1, 'name' => 'Owner']);
		$post = RecordState::clean($this->posts()->getKey(2), ['id' => 2, 'title' => 'Existing']);
		$postDto = $this->representation(['id' => 2, 'title' => 'Existing']);
		$profile = RecordState::clean($this->profiles()->getKey(3), ['id' => 3, 'label' => 'Bio']);
		$profileDto = $this->representation(['id' => 3, 'label' => 'Bio']);
		$relations = new RelationStateStore();

		$ownerDto = $this->representation([
			'name' => 'Owner',
			'posts' => [$postDto],
			'profile' => $profileDto,
		]);
		$schema = $this->ownerSchemaWithPostsAndProfile($owner);

		$result = $this->syncer()->sync(
			$this->context(
				$this->representations(
					$this->tracked($ownerDto, $schema, [$owner]),
					$this->tracked($postDto, $this->postSchemaFor($post), [$post]),
					$this->tracked($profileDto, $this->profileSchema(), [$profile]),
				),
				$this->records($owner, $post, $profile),
				$relations,
			),
		);

		self::assertNull($relations->get($owner, 'posts'));
		self::assertNull($relations->get($owner, 'profile'));
		self::assertSame([], $result->getRelationChanges());
		self::assertFalse($result->hasChanges());
	}

	public function testSyncReturnsScalarPlansAndScopedChangedRelationStates(): void
	{
		$firstOwner = RecordState::new($this->users(), ['name' => 'Owner 1']);
		$secondOwner = RecordState::new($this->users(), ['name' => 'Owner 2']);
		$post = RecordState::new($this->posts(), ['title' => 'New']);
		$profile = RecordState::new($this->profiles(), ['label' => 'New']);

		$firstRep = $this->representation(['name' => 'Changed 1']);
		$secondRep = $this->representation(['name' => 'Owner 2']);

		$collection = new ToManyRelationState($firstOwner, 'posts', $this->postSchema());
		$collection->add($post);
		$reference = new ToOneRelationState($secondOwner, 'profile', $this->profileSchema());
		$reference->set($profile);

		$relations = new RelationStateStore();
		$relations->add($collection);
		$relations->add($reference);

		$context = $this->context(
			$this->representations(
				$this->tracked($firstRep, $this->userSchemaFor($firstOwner), [$firstOwner]),
				$this->tracked($secondRep, $this->userSchemaFor($secondOwner), [$secondOwner]),
			),
			$this->records($firstOwner, $secondOwner, $post, $profile),
			$relations,
		);

		$scopedResult = $this->syncer()->sync($context, $firstRep);
		self::assertCount(1, $scopedResult->getSyncPlans());
		self::assertSame([$collection], $scopedResult->getRelationChanges());
		self::assertTrue($scopedResult->hasChanges());

		$allResult = $this->syncer()->sync($context);
		self::assertSame([$collection, $reference], $allResult->getRelationChanges());
	}

	public function testSyncDoesNotPlanRelationPersistenceFlushRecordsExecuteCommandsOrClearRelationChanges(): void
	{
		$owner = RecordState::new($this->users(), ['name' => 'Owner']);
		$post = RecordState::new($this->posts(), ['title' => 'Post']);
		$collection = new ToManyRelationState($owner, 'posts', $this->postSchema());
		$collection->add($post);
		$relations = new RelationStateStore();
		$relations->add($collection);
		$executor = new RecordingCommandExecutor();

		$this->syncer()->sync(
			$this->context(
				$this->representations($this->tracked($this->representation(['name' => 'Changed']), $this->userSchemaFor($owner), [$owner])),
				$this->records($owner, $post),
				$relations,
			),
		);

		self::assertSame(0, RecordingRelationPersistencePlanner::$calls);
		self::assertSame([], $executor->getCommands());
		self::assertSame('Changed', $owner->getValue('name'));
		self::assertTrue($collection->hasChanges());
	}

	public function testRepresentationSyncerDoesNotDependOnPersistenceClasses(): void
	{
		$source = file_get_contents(__DIR__ . '/../../../src/ORM/Representation/Sync/RepresentationSyncer.php');

		self::assertIsString($source);
		self::assertStringNotContainsString('ON\\Data\\ORM\\Persistence', $source);
		self::assertStringNotContainsString('RelationPersistencePlanner', $source);
		self::assertStringNotContainsString('FlushScheduler', $source);
		self::assertStringNotContainsString('CommandExecutor', $source);
		self::assertStringNotContainsString('CommandInterface', $source);
	}

	private function ownerSchemaWithPostsAndProfile(RecordState $record): RepresentationSchema
	{
		$schema = $this->userSchemaFor($record);
		$schema->addRelation(new RepresentationRelationSchema(
			'posts',
			$record->getCollection(),
			'posts',
			$this->postSchema(),
		));
		$schema->addRelation(new RepresentationRelationSchema(
			'profile',
			$record->getCollection(),
			'profile',
			$this->profileSchema(),
		));

		return $schema;
	}

	private function syncer(): RepresentationSyncer
	{
		return new RepresentationSyncer();
	}
}
