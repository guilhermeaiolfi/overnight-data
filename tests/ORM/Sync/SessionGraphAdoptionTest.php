<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Sync;

use ON\Data\ORM\CheckpointableInterface;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use ON\Data\ORM\Session;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class SessionGraphAdoptionTest extends TestCase
{
	use OrmFixture;

	#[DataProvider('childWritePolicies')]
	public function testChildIntentPreservesIndependentFlatSourcePolicy(bool $createChild, ?string $flatOperation): void
	{
		$users = $this->users();
		$users->hasMany('reports', 'users')->innerKey('id')->outerKey('manager_id');
		$users->belongsTo('manager', 'users')->innerKey('manager_id')->outerKey('id');
		$childSchema = new RepresentationSchema($users);
		$childSchema->addField(new RepresentationFieldSchema('id', $users, 'id'));
		$childSchema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$childSchema->addField(new RepresentationFieldSchema('managerId', $users, 'id', sourcePath: ['manager']));
		$childSchema->addField(new RepresentationFieldSchema('managerName', $users, 'name', sourcePath: ['manager']));
		$ownerSchema = new RepresentationSchema($users);
		$ownerSchema->addField(new RepresentationFieldSchema('id', $users, 'id'));
		$ownerSchema->addRelation(new RepresentationRelationSchema('reports', $users, 'reports', $childSchema));
		$child = (object) ['id' => 20, 'name' => 'Child', 'managerId' => 30, 'managerName' => 'Manager'];
		$owner = (object) ['id' => 10, 'reports' => [$child]];
		$session = new Session(new RecordingCommandExecutor());
		$intent = $createChild ? $session->create($child) : $session->update($child);
		if ($flatOperation === 'update') {
			$intent->update('manager');
		} elseif ($flatOperation === 'create') {
			$intent->create('manager');
		}

		$session->sync($owner, $ownerSchema);

		$state = $session->getRepresentations()->get($child);
		self::assertInstanceOf(RepresentationState::class, $state);
		$childRecord = $state->requireRootRecord();
		$managerRecord = $state->getRecordForField($state->getSchema()->getField('managerName'));
		self::assertSame($createChild, $childRecord->isNew());
		self::assertSame(! $createChild, $childRecord->isDirty());
		self::assertSame($flatOperation !== 'update', $managerRecord->isNew());
		self::assertSame($flatOperation === 'update', $managerRecord->isDirty());
		self::assertSame('Child', $childRecord->getValue('name'));
		self::assertSame('Manager', $managerRecord->getValue('name'));
		self::assertFalse($session->getContext()->getIntents()->has($child));
	}

	/** @return iterable<string, array{bool, ?string}> */
	public static function childWritePolicies(): iterable
	{
		yield 'update child, default flat create' => [false, null];
		yield 'update child, explicit flat update' => [false, 'update'];
		yield 'update child, explicit flat create' => [false, 'create'];
		yield 'create child, explicit flat update' => [true, 'update'];
	}

	public function testUpdatingARelationOnlySchemaWithAnExplicitOwnerIdentityDoesNotInsertTheOwner(): void
	{
		$users = $this->users();
		$users->hasMany('reports', 'users')->innerKey('id')->outerKey('manager_id');
		$schema = new RepresentationSchema($users);
		$schema->addRelation(new RepresentationRelationSchema('reports', $users, 'reports', $this->userSchemaWithId()));
		$owner = (object) ['reports' => []];
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$session->update($owner, $schema)->identity(['id' => 7]);

		$session->flush();

		$state = $session->getRepresentations()->get($owner);
		self::assertInstanceOf(RepresentationState::class, $state);
		$record = $state->requireRootRecord();
		self::assertSame($record, $session->getRecords()->getByKey($users->getKey(7)));
		self::assertTrue($record->isClean());
		self::assertSame([], $executor->getCommands());
	}

	public function testFailedChildCanBeCorrectedAndRetriedWithoutCreatingTheOwnerTwice(): void
	{
		$users = $this->users();
		$users->hasMany('reports', 'users')->innerKey('id')->outerKey('manager_id');
		$schema = $this->userSchemaWithId();
		$schema->addRelation(new RepresentationRelationSchema('reports', $users, 'reports', $this->userSchemaWithId()));
		$child = (object) ['name' => 'Child'];
		$owner = (object) ['name' => 'Owner', 'reports' => [$child]];
		$session = new Session(new RecordingCommandExecutor());
		$session->create($owner, $schema);
		$session->update($child);

		try {
			$session->sync();
			self::fail('An update requires the child identity.');
		} catch (StateException $exception) {
			self::assertStringContainsString('primary key', $exception->getMessage());
			self::assertTrue($session->getContext()->getIntents()->has($owner));
			self::assertTrue($session->getContext()->getIntents()->has($child));
		}

		$child->id = 2;
		$session->sync();
		self::assertCount(2, $session->getRecords()->getAll());
		self::assertFalse($session->getContext()->getIntents()->has($owner));
		self::assertFalse($session->getContext()->getIntents()->has($child));
	}

	#[DataProvider('pendingAdmissionOperations')]
	public function testPendingAdmissionRollsBackEarlierPatchWhenLaterUpdateLacksIdentity(string $operation): void
	{
		$schema = $this->userSchemaWithId();
		$users = $schema->getCollection();
		$loaded = $this->representation(['id' => 1, 'name' => 'old']);
		$patch = $this->representation(['id' => 1, 'name' => 'patch']);
		$invalid = $this->representation(['name' => 'second']);
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$session->identify($users, 1, $loaded, $schema);
		$loadedState = $session->getRepresentations()->get($loaded);
		self::assertNotNull($loadedState);
		$record = $loadedState->requireRootRecord();
		$session->update($patch, $schema);
		$retry = $session->update($invalid, $schema);
		$intents = $session->getContext()->getIntents();

		try {
			$session->{$operation}();
			self::fail('Expected admission to reject an update without identity.');
		} catch (StateException $exception) {
			self::assertStringContainsString('primary key', $exception->getMessage());
		}

		self::assertTrue($intents->has($patch));
		self::assertTrue($intents->has($invalid));
		self::assertFalse($session->getRepresentations()->has($patch));
		self::assertFalse($session->getRepresentations()->has($invalid));
		self::assertSame([$record], $session->getRecords()->getAll());
		self::assertTrue($record->isClean());
		self::assertSame(['id' => 1, 'name' => 'old'], $record->getValues());
		self::assertSame($record->getValues(), $record->getOriginalValues());
		self::assertSame('old', $loadedState->getBaseline('name'));
		self::assertSame([], $executor->getCommands());

		$retry->identity(['id' => 2]);
		$session->{$operation}();

		self::assertFalse($intents->has($patch));
		self::assertFalse($intents->has($invalid));
		self::assertSame($record, $session->getRepresentations()->get($patch)?->requireRootRecord());
		self::assertSame('patch', $record->getValue('name'));
		self::assertSame('second', $session->getRecords()->getByKey($users->getKey(2))?->getValue('name'));
	}

	#[DataProvider('pendingAdmissionOperations')]
	public function testPendingAdmissionRollsBackEarlierCreateWhenAnIntentHasNoSchema(string $operation): void
	{
		$schema = $this->userSchemaWithId();
		$draft = $this->representation(['id' => 1, 'name' => 'first']);
		$unresolved = $this->representation(['id' => 2, 'name' => 'second']);
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$session->create($draft, $schema);
		$session->update($unresolved);
		$intents = $session->getContext()->getIntents();

		try {
			$session->{$operation}();
			self::fail('Expected admission to reject an unresolved schema-less intent.');
		} catch (SyncException $exception) {
			self::assertSame(
				'Cannot apply pending write intents without a root RepresentationSchema. Supply a schema on update/create or stage an owning graph.',
				$exception->getMessage(),
			);
		}

		self::assertTrue($intents->has($draft));
		self::assertTrue($intents->has($unresolved));
		self::assertCount(0, $session->getRepresentations()->getAll());
		self::assertSame([], $session->getRecords()->getAll());
		self::assertSame([], $executor->getCommands());

		$session->update($unresolved, $schema);
		$session->{$operation}();

		self::assertFalse($intents->has($draft));
		self::assertFalse($intents->has($unresolved));
		self::assertCount(2, $session->getRecords()->getAll());
		self::assertSame('first', $session->getRepresentations()->get($draft)?->requireRootRecord()->getValue('name'));
		self::assertSame('second', $session->getRepresentations()->get($unresolved)?->requireRootRecord()->getValue('name'));
	}

	/** @return iterable<string, array{'sync'|'flush'}> */
	public static function pendingAdmissionOperations(): iterable
	{
		yield 'sync' => ['sync'];
		yield 'flush' => ['flush'];
	}

	public function testPendingAdmissionCapturesOneCheckpointForMultipleRootsAndNoneForAnEmptyBatch(): void
	{
		$schema = $this->userSchemaWithId();
		$owner = RecordState::new($schema->getCollection(), []);
		$session = new Session(new RecordingCommandExecutor());
		$session->getRecords()->add($owner);
		$relation = $this->createMockForIntersectionOfInterfaces([RelationStateInterface::class, CheckpointableInterface::class]);
		$relation->method('getOwner')->willReturn($owner);
		$relation->method('getRelationName')->willReturn('custom');
		$relation->expects(self::once())->method('checkpoint')->willReturn(static function (): void {
		});
		$session->getRelations()->add($relation);

		$session->sync();

		$first = $this->representation(['name' => 'first']);
		$second = $this->representation(['name' => 'second']);
		$session->create($first, $schema);
		$session->create($second, $schema);
		$session->sync();

		self::assertCount(3, $session->getRecords()->getAll());
	}

	public function testStagedCyclicGraphBindsEachObjectOnlyOnceWithExplicitSchemas(): void
	{
		$users = $this->users();
		$users->belongsTo('manager', 'users')->innerKey('manager_id')->outerKey('id')->nullable(true);
		$query = new SelectQuery($users);
		$query->select($query->name);
		$query->manager->select('name');
		$schema = $query->projection();
		$first = (object) ['name' => 'First'];
		$second = (object) ['name' => 'Second'];
		$first->manager = $second;
		$second->manager = $first;
		$session = new Session(new RecordingCommandExecutor());
		$session->create($first, $schema);
		$session->create($second, $schema);

		$session->sync();

		self::assertCount(2, $session->getRecords()->getAll());
		self::assertCount(2, $session->getRepresentations()->getAll());
		self::assertSame('First', $session->getRepresentations()->get($first)->requireRootRecord()->getValue('name'));
		self::assertSame('Second', $session->getRepresentations()->get($second)->requireRootRecord()->getValue('name'));
	}

	public function testAdoptRootWithNoRelationSchemasReturnsEmptyResult(): void
	{
		$root = $this->representation(['name' => 'Root']);
		$representations = $this->representations($this->tracked($root, new RepresentationSchema($this->users())));

		$this->session($representations)->sync($root);

		self::assertCount(1, $representations->getAll());
	}

	public function testUntrackedRootWithSchemaIsAdopted(): void
	{
		$root = $this->representation(['name' => 'Root']);
		$records = new RecordStateStore();
		$representations = new RepresentationStateStore();
		$session = $this->session($representations, $records);

		$session->sync($root, $this->userSchema());

		$tracked = $representations->get($root);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		self::assertSame('Root', $tracked->getSingleRecord()?->getValue('name'));
		self::assertTrue($tracked->getSingleRecord()?->isNew());
	}

	public function testUntrackedRootWithCompleteKeyIsAdoptedAsNewWithoutExistingIntent(): void
	{
		$root = $this->representation(['id' => 10, 'name' => 'Root']);
		$records = new RecordStateStore();
		$reps = new RepresentationStateStore();

		$this->session($reps, $records)->sync($root, $this->userSchemaWithId());

		$tracked = $reps->get($root);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		$record = $tracked->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isNew());
		self::assertFalse($record->hasKey());
		self::assertSame(10, $record->getValue('id'));
		self::assertSame('Root', $record->getValue('name'));
	}

	public function testUntrackedRootWithCompleteKeyIsPatchedWhenMarkedExisting(): void
	{
		$root = $this->representation(['id' => 10, 'name' => 'Root']);
		$records = new RecordStateStore();
		$reps = new RepresentationStateStore();
		$session = $this->session($reps, $records);
		$session->update($root);

		$session->sync($root, $this->userSchemaWithId());

		$tracked = $reps->get($root);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		$record = $tracked->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isDirty());
		self::assertSame(10, $record->getKey()?->getFieldValue('id'));
		self::assertSame('Root', $record->getValue('name'));
		self::assertSame(['name'], $record->getDirtyFields());
	}

	public function testUntrackedRootWithoutCompleteKeyIsAdoptedAsNew(): void
	{
		$root = $this->representation(['id' => null, 'name' => 'Root']);
		$records = new RecordStateStore();
		$representations = new RepresentationStateStore();

		$this->session($representations, $records)->sync($root, $this->userSchemaWithId());

		$tracked = $representations->get($root);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		$record = $tracked->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isNew());
	}

	public function testUntrackedRootCreateKeepsNonKeyNullAndOmitsNullPrimaryKey(): void
	{
		$root = $this->representation(['id' => null, 'name' => null]);
		$records = new RecordStateStore();
		$reps = new RepresentationStateStore();

		$this->session($reps, $records)->sync($root, $this->userSchemaWithId());

		$record = $reps->get($root)?->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isNew());
		self::assertFalse(array_key_exists('id', $record->getValues()));
		self::assertArrayHasKey('name', $record->getValues());
		self::assertNull($record->getValue('name'));
	}

	public function testUntrackedRootPatchKeepsNonKeyNull(): void
	{
		$root = $this->representation(['id' => 10, 'name' => null]);
		$records = new RecordStateStore();
		$reps = new RepresentationStateStore();
		$session = $this->session($reps, $records);
		$session->update($root);

		$session->sync($root, $this->userSchemaWithId());

		$record = $reps->get($root)?->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isDirty());
		self::assertNull($record->getValue('name'));
		self::assertSame(['name'], $record->getDirtyFields());
	}

	public function testTwoPlaceAliasesOfTheSameFieldAdoptWhenTheyAgree(): void
	{
		$root = $this->representation(['id' => 10, 'name' => 'Ada', 'displayName' => 'Ada']);
		$records = new RecordStateStore();
		$reps = new RepresentationStateStore();

		$this->session($reps, $records)->sync($root, $this->userSchemaWithNameAlias());

		$record = $reps->get($root)?->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isNew());
		self::assertSame('Ada', $record->getValue('name'));
	}

	public function testTwoWritablePlaceAliasesOfTheSameFieldThrowWhenTheyDisagree(): void
	{
		$root = $this->representation(['id' => 10, 'name' => 'Ada', 'displayName' => 'Other']);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("disagree on field 'name'");

		$this->session(new RepresentationStateStore(), new RecordStateStore())
			->sync($root, $this->userSchemaWithNameAlias());
	}

	public function testReadOnlyPlaceAliasDoesNotOverrideOrConflictWithWritableField(): void
	{
		$root = $this->representation(['id' => 10, 'name' => 'Ada', 'upperName' => 'ADA']);
		$records = new RecordStateStore();
		$reps = new RepresentationStateStore();

		$this->session($reps, $records)->sync($root, $this->userSchemaWithReadOnlyNameAlias());

		$record = $reps->get($root)?->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertSame('Ada', $record->getValue('name'));
	}

	public function testReadOnlyPlaceAliasFillsFieldWhenNoWritablePlaceIsPresent(): void
	{
		$root = $this->representation(['id' => 10, 'upperName' => 'ADA']);
		$records = new RecordStateStore();
		$reps = new RepresentationStateStore();

		$this->session($reps, $records)->sync($root, $this->userSchemaWithReadOnlyNameAlias());

		$record = $reps->get($root)?->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertSame('ADA', $record->getValue('name'));
	}

	public function testMissingBindingPlaceStillAdoptsAPresentAliasOfTheSameField(): void
	{
		$root = new stdClass();
		$root->id = 10;
		$root->displayName = 'Ada';
		$records = new RecordStateStore();
		$reps = new RepresentationStateStore();

		$this->session($reps, $records)->sync($root, $this->userSchemaWithNameAlias());

		$record = $reps->get($root)?->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertSame('Ada', $record->getValue('name'));
	}

	public function testUntrackedRootWithoutSchemaThrows(): void
	{
		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('without a root RepresentationSchema');

		$this->session(new RepresentationStateStore())->sync(new stdClass());
	}

	public function testManyRelationWithNullValueAdoptsNothing(): void
	{
		$root = $this->representation(['posts' => null]);
		$representations = new RepresentationStateStore();

		$this->session($representations)->sync($root, $this->rootSchemaWithPosts());

		self::assertCount(1, $representations->getAll());
	}

	public function testManyRelationWithIterableObjectsAdoptsUntrackedItems(): void
	{
		$item = $this->representation(['title' => 'A']);
		$root = $this->representation(['posts' => [$item]]);
		$records = new RecordStateStore();
		$representations = new RepresentationStateStore();

		$this->session($representations, $records)->sync($root, $this->rootSchemaWithPosts());

		$adopted = $representations->get($item);
		self::assertInstanceOf(RepresentationState::class, $adopted);
		self::assertTrue($adopted->getSingleRecord()?->isNew());
	}

	public function testManyRelationWithCompleteKeyAdoptsUntrackedItemAsNew(): void
	{
		$item = $this->representation(['id' => 5, 'title' => 'A']);
		$root = $this->representation(['posts' => [$item]]);
		$records = new RecordStateStore();
		$representations = new RepresentationStateStore();

		$this->session($representations, $records)->sync($root, $this->rootSchemaWithPostsAndPostIds());

		$adopted = $representations->get($item);
		self::assertInstanceOf(RepresentationState::class, $adopted);
		$record = $adopted->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isNew());
		self::assertSame(5, $record->getValue('id'));
	}

	public function testManyRelationWithoutCompleteKeyAdoptsUntrackedItemAsNew(): void
	{
		$item = $this->representation(['title' => 'A']);
		$root = $this->representation(['posts' => [$item]]);
		$records = new RecordStateStore();
		$representations = new RepresentationStateStore();

		$this->session($representations, $records)->sync($root, $this->rootSchemaWithPostsAndPostIds());

		$adopted = $representations->get($item);
		self::assertInstanceOf(RepresentationState::class, $adopted);
		$record = $adopted->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isNew());
	}

	public function testManyRelationWithNonIterableNonNullValueThrows(): void
	{
		$root = $this->representation(['posts' => 'bad']);
		$representations = new RepresentationStateStore();

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('posts');
		$this->expectExceptionMessage('iterable');

		$this->session($representations)->sync($root, $this->rootSchemaWithPosts());
	}

	public function testManyRelationWithNonObjectItemThrows(): void
	{
		$root = $this->representation(['posts' => ['bad']]);
		$representations = new RepresentationStateStore();

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('posts');
		$this->expectExceptionMessage('only contain objects');

		$this->session($representations)->sync($root, $this->rootSchemaWithPosts());
	}

	public function testOneRelationWithNullValueAdoptsNothing(): void
	{
		$root = $this->representation(['profile' => null]);
		$representations = new RepresentationStateStore();

		$this->session($representations)->sync($root, $this->rootSchemaWithProfile());

		self::assertCount(1, $representations->getAll());
	}

	public function testOneRelationWithObjectValueAdoptsUntrackedTarget(): void
	{
		$target = $this->representation(['label' => 'Profile']);
		$root = $this->representation(['profile' => $target]);
		$representations = new RepresentationStateStore();

		$this->session($representations)->sync($root, $this->rootSchemaWithProfile());

		self::assertInstanceOf(RepresentationState::class, $representations->get($target));
	}

	public function testOneRelationWithNonObjectNonNullValueThrows(): void
	{
		$root = $this->representation(['profile' => 123]);
		$representations = new RepresentationStateStore();

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('profile');
		$this->expectExceptionMessage('object value or null');

		$this->session($representations)->sync($root, $this->rootSchemaWithProfile());
	}

	public function testAlreadyTrackedRelatedObjectIsNotDuplicated(): void
	{
		$item = $this->representation(['title' => 'A']);
		$root = $this->representation(['posts' => [$item]]);
		$postSchema = $this->postSchema();
		$representations = $this->representations(
			$this->tracked($item, $postSchema, [RecordState::new($postSchema->getCollection())])
		);

		$this->session($representations)->sync($root, $this->rootSchemaWithPosts());

		self::assertCount(2, $representations->getAll());
	}

	public function testSyncAlreadyTrackedRootDoesNotWalkRelationsOrAdoptChildren(): void
	{
		$item = $this->representation(['title' => 'A']);
		$root = $this->representation(['name' => 'Owner', 'posts' => [$item]]);
		$representations = $this->representations($this->trackedRootWithPosts($root));
		$session = $this->session($representations);

		$session->sync($root);

		self::assertNull($representations->get($item));
		self::assertCount(1, $representations->getAll());
		self::assertSame([], $session->getRelations()->getAll());
	}

	public function testUpdateRootAdoptsNestedChildrenAndLinksOnlyNewChildren(): void
	{
		$newChild = $this->representation(['title' => 'New']);
		$updatedChild = $this->representation(['id' => 5, 'title' => 'Updated']);
		$root = $this->representation(['id' => 10, 'name' => 'Owner', 'posts' => [$newChild, $updatedChild]]);
		$schema = $this->rootSchemaWithPostsAndPostIds($this->userSchemaWithId());
		$records = new RecordStateStore();
		$representations = new RepresentationStateStore();
		$session = $this->session($representations, $records);
		$session->update($updatedChild);
		$session->update($root, $schema);

		$session->sync();

		$newState = $representations->get($newChild);
		$updatedState = $representations->get($updatedChild);
		$ownerState = $representations->get($root);
		self::assertInstanceOf(RepresentationState::class, $newState);
		self::assertInstanceOf(RepresentationState::class, $updatedState);
		self::assertInstanceOf(RepresentationState::class, $ownerState);
		self::assertTrue($newState->requireRootRecord()->isNew());
		self::assertFalse($updatedState->requireRootRecord()->isNew());
		self::assertTrue($updatedState->requireRootRecord()->isDirty());
		$relationState = $session->getRelations()->get($ownerState->requireRootRecord(), 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $relationState);
		self::assertSame([$newState->requireRootRecord()], $relationState->getAdded());
		self::assertSame([], $relationState->getRemoved());
	}

	public function testCreateRootAdoptsAndLinksBothNewAndUpdatedChildren(): void
	{
		$newChild = $this->representation(['title' => 'New']);
		$updatedChild = $this->representation(['id' => 5, 'title' => 'Updated']);
		$root = $this->representation(['name' => 'Owner', 'posts' => [$newChild, $updatedChild]]);
		$schema = $this->rootSchemaWithPostsAndPostIds($this->userSchemaWithId());
		$records = new RecordStateStore();
		$representations = new RepresentationStateStore();
		$session = $this->session($representations, $records);
		$session->update($updatedChild);
		$session->create($root, $schema);

		$session->sync();

		$newState = $representations->get($newChild);
		$updatedState = $representations->get($updatedChild);
		$ownerState = $representations->get($root);
		self::assertInstanceOf(RepresentationState::class, $newState);
		self::assertInstanceOf(RepresentationState::class, $updatedState);
		self::assertInstanceOf(RepresentationState::class, $ownerState);
		$relationState = $session->getRelations()->get($ownerState->requireRootRecord(), 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $relationState);
		self::assertSame(
			[$newState->requireRootRecord(), $updatedState->requireRootRecord()],
			$relationState->getAdded(),
		);
	}

	public function testRecursiveManyRelationAdoptionWorks(): void
	{
		$comment = $this->representation(['body' => 'Nested']);
		$post = $this->representation(['title' => 'A', 'comments' => [$comment]]);
		$root = $this->representation(['posts' => [$post]]);
		$rootSchema = $this->userSchema();
		$postSchema = $this->postSchema();
		$postSchema->addRelation(new RepresentationRelationSchema(
			'comments',
			$this->posts(),
			'comments',
			$this->commentSchema()
		));
		$rootSchema->addRelation(new RepresentationRelationSchema(
			'posts',
			$this->users(),
			'posts',
			$postSchema
		));
		$representations = new RepresentationStateStore();

		$this->session($representations)->sync($root, $rootSchema);

		self::assertInstanceOf(RepresentationState::class, $representations->get($post));
		self::assertInstanceOf(RepresentationState::class, $representations->get($comment));
	}

	public function testRecursiveOneRelationAdoptionWorks(): void
	{
		$profile = $this->representation(['label' => 'Profile', 'user' => $user = $this->representation(['name' => 'Nested'])]);
		$root = $this->representation(['profile' => $profile]);
		$profileSchema = $this->profileSchema();
		$profileSchema->addRelation(new RepresentationRelationSchema(
			'user',
			$this->profiles(),
			'user',
			$this->userSchema()
		));
		$rootSchema = $this->userSchema();
		$rootSchema->addRelation(new RepresentationRelationSchema(
			'profile',
			$this->users(),
			'profile',
			$profileSchema
		));
		$representations = new RepresentationStateStore();

		$this->session($representations)->sync($root, $rootSchema);

		self::assertInstanceOf(RepresentationState::class, $representations->get($profile));
		self::assertInstanceOf(RepresentationState::class, $representations->get($user));
	}

	public function testCyclicGraphDoesNotInfiniteLoop(): void
	{
		$root = $this->representation([]);
		$item = $this->representation(['title' => 'A']);
		$root->posts = [$item];
		$item->author = $root;
		$postSchema = $this->postSchema();
		$postSchema->addRelation(new RepresentationRelationSchema(
			'author',
			$this->posts(),
			'author',
			$this->userSchema()
		));
		$rootSchema = $this->userSchema();
		$rootSchema->addRelation(new RepresentationRelationSchema(
			'posts',
			$this->users(),
			'posts',
			$postSchema
		));
		$representations = new RepresentationStateStore();

		$this->session($representations)->sync($root, $rootSchema);

		self::assertInstanceOf(RepresentationState::class, $representations->get($root));
		self::assertInstanceOf(RepresentationState::class, $representations->get($item));
	}

	public function testRelatedObjectsAreAdoptedUsingGetRelatedSchema(): void
	{
		$item = $this->representation(['title' => 'A']);
		$root = $this->representation(['posts' => [$item]]);
		$representations = new RepresentationStateStore();

		$this->session($representations)->sync($root, $this->rootSchemaWithPosts());

		$adopted = $representations->get($item);
		self::assertInstanceOf(RepresentationState::class, $adopted);
		self::assertSame('posts', $adopted->getSchema()->getField('title')->getCollectionName());
	}

	public function testGraphAdoptionDoesNotPlanFlushExecuteOrClearRelationChanges(): void
	{
		$engine = file_get_contents(__DIR__ . '/../../../src/ORM/Representation/Sync/RepresentationAdoptionEngine.php');
		self::assertIsString($engine);
		self::assertStringNotContainsString('RelationPersistencePlanner', $engine);
		self::assertStringNotContainsString('FlushExecutor', $engine);
		self::assertStringNotContainsString('FlushScheduler', $engine);
		self::assertStringNotContainsString('CommandExecutor', $engine);
		self::assertStringNotContainsString('clearChanges', $engine);
	}

	private function session(RepresentationStateStore $representations, ?RecordStateStore $records = null): Session
	{
		return new Session(
			new RecordingCommandExecutor(),
			context: $this->context($representations, $records ?? new RecordStateStore()),
		);
	}

	private function userSchemaWithNameAlias(): RepresentationSchema
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('id', $users, 'id'));
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$schema->addField(new RepresentationFieldSchema('displayName', $users, 'name'));

		return $schema;
	}

	private function userSchemaWithReadOnlyNameAlias(): RepresentationSchema
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('id', $users, 'id'));
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$schema->addField(new RepresentationFieldSchema('upperName', $users, 'name', writable: false));

		return $schema;
	}

	private function rootSchemaWithPosts(): RepresentationSchema
	{
		$schema = $this->userSchema();
		$schema->addRelation(new RepresentationRelationSchema(
			'posts',
			$this->users(),
			'posts',
			$this->postSchema()
		));

		return $schema;
	}

	private function rootSchemaWithPostsAndPostIds(?RepresentationSchema $schema = null): RepresentationSchema
	{
		$schema ??= $this->userSchema();
		$schema->addRelation(new RepresentationRelationSchema(
			'posts',
			$this->users(),
			'posts',
			$this->postSchemaWithId()
		));

		return $schema;
	}

	private function rootSchemaWithProfile(): RepresentationSchema
	{
		$schema = $this->userSchema();
		$schema->addRelation(new RepresentationRelationSchema(
			'profile',
			$this->users(),
			'profile',
			$this->profileSchema()
		));

		return $schema;
	}

	private function trackedRootWithPosts(object $root): RepresentationState
	{
		$schema = $this->rootSchemaWithPosts();

		return $this->tracked($root, $schema, [RecordState::new($schema->getCollection())]);
	}
}
