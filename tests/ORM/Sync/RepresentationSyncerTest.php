<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Sync;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\Attribute\Hidden;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\Sync\RepresentationSyncer;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\ORM\Support\RepresentationStateObjectRegistry;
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

	public function testSyncDoesNotMutateToManyRelationStateFromDtoProperties(): void
	{
		$owner = RecordState::new($this->users(), ['name' => 'Owner']);
		$item = new stdClass();
		$relations = new RelationStateStore();

		$this->syncer()->sync(
			$this->context(
				$this->representations(
					$this->tracked($this->representation(['name' => 'Owner', 'posts' => [$item]]), $this->ownerSchemaWithPosts($owner), [$owner]),
					$this->tracked($item, new RepresentationSchema($this->posts()))
				),
				$this->records($owner),
				$relations
			),
		);

		self::assertNull($relations->get($owner, 'posts'));
	}

	public function testSyncDoesNotMutateToOneRelationStateFromDtoProperties(): void
	{
		$owner = RecordState::new($this->users(), ['name' => 'Owner']);
		$target = new stdClass();
		$relations = new RelationStateStore();

		$this->syncer()->sync(
			$this->context(
				$this->representations(
					$this->tracked($this->representation(['name' => 'Owner', 'profile' => $target]), $this->ownerSchemaWithProfile($owner), [$owner]),
					$this->tracked($target, new RepresentationSchema($this->profiles()))
				),
				$this->records($owner),
				oneStates: $relations
			),
		);

		self::assertNull($relations->get($owner, 'profile'));
	}

	public function testSyncReturnsSyncResultWithScalarPlansAndExistingRelationChanges(): void
	{
		$owner = RecordState::new($this->users(), ['name' => 'Owner']);
		$other = RecordState::new($this->users(), ['name' => 'Other']);
		$ownerRep = $this->representation(['name' => 'Changed']);
		$relations = new RelationStateStore();
		$ownerChange = $relations->getOrCreateMany($owner, 'posts');
		$ownerChange->add(RecordState::new($this->posts()));
		$otherChange = $relations->getOrCreateMany($other, 'posts');
		$otherChange->add(RecordState::new($this->posts()));

		$context = $this->context(
			$this->representations(
				$this->tracked($ownerRep, $this->ownerSchemaWithPosts($owner), [$owner]),
				$this->tracked($this->representation(['name' => 'Other']), $this->ownerSchemaWithPosts($other), [$other]),
			),
			$this->records($owner, $other),
			$relations,
		);

		$singleResult = $this->syncer()->sync($context, $ownerRep);
		self::assertCount(1, $singleResult->getSyncPlans());
		self::assertSame([$ownerChange], $singleResult->getRelationChanges());
		self::assertTrue($singleResult->hasChanges());

		$allResult = $this->syncer()->sync($context);
		self::assertCount(2, $allResult->getSyncPlans());
		self::assertSame([$ownerChange, $otherChange], $allResult->getRelationChanges());
	}

	public function testSyncDoesNotPlanRelationPersistenceFlushRecordsExecuteCommandsOrClearRelationChanges(): void
	{
		$owner = RecordState::clean($this->usersWithPosts()->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$item = RecordState::new($this->posts());
		$relations = new RelationStateStore();
		$collection = $relations->getOrCreateMany($owner, 'posts');
		$collection->add($item);
		$executor = new RecordingCommandExecutor();

		$this->syncer()->sync(
			$this->context(
				$this->representations(
					$this->tracked($this->representation(['name' => 'Changed']), $this->ownerSchemaWithPosts($owner), [$owner]),
				),
				$this->records($owner, $item),
				$relations
			),
		);

		self::assertSame(0, RecordingRelationPersistencePlanner::$calls);
		self::assertSame([], $executor->getCommands());
		self::assertTrue($owner->isDirty());
		self::assertTrue($collection->hasChanges());
	}

	public function testSyncReturnsEmptyListWhenThereAreNoRepresentationStates(): void
	{
		self::assertSame([], $this->syncer()->sync(new SessionContext())->getSyncPlans());
	}

	public function testUnchangedRepresentationStateProducesEmptyPlanAndDoesNotMutateRecordState(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$state = $this->tracked($this->representation(['name' => 'A1']), $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
		), [$record]);

		$plans = $this->syncer()->sync($this->context($this->representations($state), $this->records($record)))->getSyncPlans();

		self::assertCount(1, $plans);
		self::assertTrue($plans[0]->isEmpty());
		self::assertSame(['name' => 'A1'], $record->getValues());
	}

	public function testHiddenWritablePropertyIsTreatedAsOmitted(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Stored']);
		$object = new class () {
			#[Hidden]
			public ?string $name = null;
		};
		$state = $this->tracked($object, $this->fieldSchema($this->field('name', $users, 'name')), [$record]);

		$plans = $this->syncer()->sync($this->context($this->representations($state), $this->records($record)))->getSyncPlans();

		self::assertTrue($plans[0]->isEmpty());
		self::assertSame('Stored', $record->getValue('name'));
	}

	public function testChangedRepresentationFieldMakesCleanRecordStateDirty(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'A1']);
		$state = $this->tracked($this->representation(['name' => 'A2']), $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
		), [$record]);

		$this->syncer()->sync($this->context($this->representations($state), $this->records($record)));

		self::assertTrue($record->isDirty());
		self::assertSame(['name' => 'A2'], $record->getDirtyValues());
	}

	public function testConflictingUpdatesAcrossRepresentationsAreRejectedBeforeAnyWrites(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'Original']);
		$schema = $this->fieldSchema($this->field('name', $record->getCollection(), 'name'));
		$first = $this->tracked($this->representation(['name' => 'Alice']), $schema, [$record]);
		$second = $this->tracked($this->representation(['name' => 'Bob']), $schema, [$record]);

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('multiple values');

		try {
			$this->syncer()->sync($this->context($this->representations($first, $second), $this->records($record)));
		} finally {
			self::assertSame('Original', $record->getValue('name'));
			self::assertSame('Original', $first->getBaseline('name'));
			self::assertSame('Original', $second->getBaseline('name'));
		}
	}

	public function testMatchingUpdatesAcrossRepresentationsRemainIdempotent(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'Original']);
		$schema = $this->fieldSchema($this->field('name', $record->getCollection(), 'name'));
		$first = $this->tracked($this->representation(['name' => 'Alice']), $schema, [$record]);
		$second = $this->tracked($this->representation(['name' => 'Alice']), $schema, [$record]);
		$context = $this->context($this->representations($first, $second), $this->records($record));

		$this->syncer()->sync($context);
		$plans = $this->syncer()->sync($context)->getSyncPlans();

		self::assertSame('Alice', $record->getValue('name'));
		self::assertSame('Alice', $first->getBaseline('name'));
		self::assertSame('Alice', $second->getBaseline('name'));
		self::assertTrue($plans[0]->isEmpty());
		self::assertTrue($plans[1]->isEmpty());
	}

	public function testDisjointEditsOnOneRecordRemainStableAcrossRepeatedSyncs(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'Original', 'email' => 'old@example.test']);
		$schema = $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
			$this->field('email', $record->getCollection(), 'email'),
		);
		$first = $this->tracked($this->representation(['name' => 'Alice', 'email' => 'old@example.test']), $schema, [$record]);
		$second = $this->tracked($this->representation(['name' => 'Original', 'email' => 'new@example.test']), $schema, [$record]);
		$context = $this->context($this->representations($first, $second), $this->records($record));

		$this->syncer()->sync($context);
		$this->syncer()->sync($context);

		self::assertSame(['name' => 'Alice', 'email' => 'new@example.test'], $record->getValues());
	}

	public function testReadOnlySchemasAreNotAppliedAsUpdates(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$state = $this->tracked($this->representation(['name' => 'A2']), $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name', false),
		), [$record]);

		$plans = $this->syncer()->sync($this->context($this->representations($state), $this->records($record)))->getSyncPlans();

		self::assertTrue($plans[0]->isEmpty());
		self::assertSame('A1', $record->getValue('name'));
	}

	public function testSyncIgnoresRelationSchemasWhileSyncingScalarFields(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$nameField = $this->field('name', $record->getCollection(), 'name');
		$schema = $this->fieldSchema($nameField);
		$schema->addRelation(new RepresentationRelationSchema(
			'posts',
			$record->getCollection(),
			'posts',
			$this->postSchema(),
			true
		));
		$state = RepresentationStateObjectRegistry::remember(
			$this->representation(['name' => 'A2']),
			RepresentationState::fromRecords($schema, ['' => $record])
		);

		$plans = $this->syncer()->sync($this->context($this->representations($state), $this->records($record)))->getSyncPlans();

		self::assertCount(1, $plans[0]->getUpdates());
		self::assertSame('A2', $record->getValue('name'));
	}

	public function testDuplicateWritablePathsTargetingSameFieldWithSameValueApplyOnlyOnce(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$state = $this->tracked($this->representation(['name' => 'A2', 'displayName' => 'A2']), $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
			$this->field('displayName', $record->getCollection(), 'name'),
		), [$record]);

		$plans = $this->syncer()->sync($this->context($this->representations($state), $this->records($record)))->getSyncPlans();

		self::assertCount(1, $plans[0]->getUpdates());
		self::assertSame('A2', $record->getValue('name'));
	}

	public function testDuplicateWritablePathsTargetingSameFieldWithDifferentValuesThrowSyncException(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$state = $this->tracked($this->representation(['name' => 'A2', 'displayName' => 'A3']), $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
			$this->field('displayName', $record->getCollection(), 'name'),
		), [$record]);

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('multiple values');

		try {
			$this->syncer()->sync($this->context($this->representations($state), $this->records($record)));
		} finally {
			self::assertSame('A1', $record->getValue('name'));
		}
	}

	public function testConflictsThrowSyncExceptionBeforeApplyingUpdates(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$state = $this->tracked($this->representation(['name' => 'A3']), $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
		), [$record]);
		$record->setValue('name', 'A2');

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('1 conflict');
		$this->expectExceptionMessage('name');

		try {
			$this->syncer()->sync($this->context($this->representations($state), $this->records($record)));
		} finally {
			self::assertSame('A2', $record->getValue('name'));
			self::assertSame('A1', $state->getBaseline('name'));
		}
	}

	public function testConflictInOneRepresentationPreventsAllRepresentationUpdates(): void
	{
		$first = RecordState::new($this->users(), ['name' => 'A1']);
		$second = RecordState::new($this->users(), ['name' => 'B1']);
		$firstTracked = $this->tracked($this->representation(['name' => 'A2']), $this->fieldSchema(
			$this->field('name', $first->getCollection(), 'name'),
		), [$first]);
		$secondTracked = $this->tracked($this->representation(['name' => 'B3']), $this->fieldSchema(
			$this->field('name', $second->getCollection(), 'name'),
		), [$second]);
		$second->setValue('name', 'B2');

		$this->expectException(SyncException::class);

		try {
			$this->syncer()->sync($this->context($this->representations($firstTracked, $secondTracked), $this->records($first, $second)));
		} finally {
			self::assertSame('A1', $first->getValue('name'));
			self::assertSame('B2', $second->getValue('name'));
		}
	}

	public function testSuccessfulSyncRefreshesSyncedBaselineValues(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1', 'email' => 'a@example.test']);
		$state = $this->tracked($this->representation(['name' => 'A2', 'email' => 'b@example.test']), $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
			$this->field('email', $record->getCollection(), 'email'),
		), [$record]);

		$this->syncer()->sync($this->context($this->representations($state), $this->records($record)));

		self::assertSame('A2', $state->getBaseline('name'));
		self::assertSame('b@example.test', $state->getBaseline('email'));
	}

	public function testUntouchedBaselineValuesArePreserved(): void
	{
		$first = RecordState::new($this->users(), ['name' => 'A1', 'email' => 'old@example.test']);
		$second = RecordState::new($this->profiles(), ['nickname' => 'N1']);
		$schema = $this->fieldSchema(
			$this->field('name', $first->getCollection(), 'name'),
			$this->field('email', $first->getCollection(), 'email'),
			new RepresentationFieldSchema('nickname', $second->getCollection(), 'nickname', sourcePath: ['profile']),
		);
		$state = $this->tracked($this->representation(['name' => 'A2', 'email' => 'old@example.test', 'nickname' => 'N1']), $schema, [$first, $second]);
		$first->setValue('email', 'new@example.test');
		$second->setValue('nickname', 'N2');

		$this->syncer()->sync($this->context($this->representations($state), $this->records($first, $second)));

		self::assertSame('A2', $state->getBaseline('name'));
		self::assertSame('old@example.test', $state->getBaseline('email'));
		self::assertSame('N1', $state->getBaseline('nickname'));
	}

	public function testSyncDoesNotMarkRecordsClean(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'A1']);
		$state = $this->tracked($this->representation(['name' => 'A2']), $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
		), [$record]);

		$this->syncer()->sync($this->context($this->representations($state), $this->records($record)));

		self::assertFalse($record->isClean());
		self::assertTrue($record->isDirty());
	}

	public function testMissingCurrentPathIsOmittedFromThePlan(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1', 'email' => 'old@example.test']);
		$state = $this->tracked($this->representation(['email' => 'new@example.test']), $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
			$this->field('email', $record->getCollection(), 'email'),
		), [$record]);

		$plans = $this->syncer()->sync($this->context($this->representations($state), $this->records($record)))->getSyncPlans();

		self::assertCount(1, $plans[0]->getUpdates());
		self::assertSame('A1', $record->getValue('name'));
		self::assertSame('new@example.test', $record->getValue('email'));
	}

	public function testInvalidCurrentPathStopsSynchronizationBeforeUpdatesAreApplied(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1', 'email' => 'old@example.test']);
		$state = $this->tracked($this->representation(['author' => 'Ada', 'email' => 'new@example.test']), $this->fieldSchema(
			$this->field('author.name', $record->getCollection(), 'name'),
			$this->field('email', $record->getCollection(), 'email'),
		), [$record]);

		try {
			$this->syncer()->sync($this->context($this->representations($state), $this->records($record)));
			self::fail('Expected invalid path traversal to fail synchronization.');
		} catch (SyncException $exception) {
			self::assertStringContainsString('author.name', $exception->getMessage());
		}

		self::assertSame('A1', $record->getValue('name'));
		self::assertSame('old@example.test', $record->getValue('email'));
	}

	public function testNullValueIsHandledAsNormalValue(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$state = $this->tracked($this->representation(['name' => null]), $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
		), [$record]);

		$plans = $this->syncer()->sync($this->context($this->representations($state), $this->records($record)))->getSyncPlans();

		self::assertCount(1, $plans[0]->getUpdates());
		self::assertNull($plans[0]->getUpdates()[0]->getValue());
		self::assertNull($record->getValue('name'));
	}

	public function testCurrentValueEqualToBaselineDoesNotProduceUpdateWhenAnotherRecordFieldChanged(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1', 'email' => 'a@example.test']);
		$state = $this->tracked($this->representation(['name' => 'A1']), $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
		), [$record]);
		$record->setValue('email', 'b@example.test');

		$plans = $this->syncer()->sync($this->context($this->representations($state), $this->records($record)))->getSyncPlans();

		self::assertTrue($plans[0]->isEmpty());
	}

	public function testConflictedPathStillBlocksAllOtherUpdatesAcrossSameRepresentation(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1', 'email' => 'a@example.test']);
		$schema = $this->fieldSchema(
			$this->field('name', $record->getCollection(), 'name'),
			$this->field('email', $record->getCollection(), 'email'),
		);
		$state = $this->tracked($this->representation(['name' => 'A3', 'email' => 'b@example.test']), $schema, [$record]);
		$record->setValue('name', 'A2');

		$this->expectException(SyncException::class);

		try {
			$this->syncer()->sync($this->context($this->representations($state), $this->records($record)));
		} finally {
			self::assertSame('a@example.test', $record->getValue('email'));
		}
	}

	public function testConflictDetectionCasesForCleanAndNewRecords(): void
	{
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1', 'email' => 'a@example.test']);
		$schema = $this->fieldSchema($this->field('name', $record->getCollection(), 'name'));
		$rep1 = $this->tracked($this->representation(['name' => 'A3']), $schema, [$record]);
		$rep2Object = $this->representation(['name' => 'A2']);
		$rep2 = $this->tracked($rep2Object, $schema, [$record]);

		// rep2 updates record cleanly first
		$this->syncer()->sync($this->context($this->representations($rep1, $rep2), $this->records($record)), $rep2Object);
		self::assertSame('A2', $record->getValue('name'));

		// rep1 still has baseline 'A1' while record is 'A2' and rep1 holds 'A3' => conflict
		try {
			$this->syncer()->sync($this->context($this->representations($rep1), $this->records($record)));
			self::fail('Expected A1/A2/A3 conflict on clean record.');
		} catch (SyncException $exception) {
			self::assertStringContainsString('1 conflict', $exception->getMessage());
			self::assertStringContainsString('name', $exception->getMessage());
		}

		// NEW record A1/A2/A3 conflict case
		$newRecord = RecordState::new($this->users(), ['name' => 'A1']);
		$newRep1 = $this->tracked($this->representation(['name' => 'A3']), $schema, [$newRecord]);
		$newRep2Object = $this->representation(['name' => 'A2']);
		$newRep2 = $this->tracked($newRep2Object, $schema, [$newRecord]);
		$this->syncer()->sync($this->context($this->representations($newRep1, $newRep2), $this->records($newRecord)), $newRep2Object);

		try {
			$this->syncer()->sync($this->context($this->representations($newRep1), $this->records($newRecord)));
			self::fail('Expected A1/A2/A3 conflict on new record.');
		} catch (SyncException $exception) {
			self::assertStringContainsString('1 conflict', $exception->getMessage());
			self::assertStringContainsString('name', $exception->getMessage());
		}

		// No conflict when rep1 matches record ('A2')
		$repSameAsRecord = $this->tracked($this->representation(['name' => 'A2']), $schema, [$record]);
		$plans = $this->syncer()->sync($this->context($this->representations($repSameAsRecord), $this->records($record)))->getSyncPlans();
		self::assertTrue($plans[0]->isEmpty());

		// Missing baseline + later record value has no conflict
		$emptyRecord = RecordState::clean($this->users()->getKey(11), ['id' => 11]);
		$missingBaselineState = $this->tracked($this->representation(['name' => 'A3']), $this->fieldSchema($this->field('name', $emptyRecord->getCollection(), 'name')), [$emptyRecord]);
		$emptyRecord->setValue('name', 'A2');
		self::assertFalse($missingBaselineState->hasBaseline('name'));
		$this->syncer()->sync($this->context($this->representations($missingBaselineState), $this->records($emptyRecord)));
		self::assertSame('A3', $emptyRecord->getValue('name'));

		// Null baseline + later record value still detects conflict
		$nullRecord = RecordState::clean($this->users()->getKey(12), ['id' => 12, 'name' => null]);
		$nullBaselineState = $this->tracked($this->representation(['name' => 'A3']), $this->fieldSchema($this->field('name', $nullRecord->getCollection(), 'name')), [$nullRecord]);
		$nullRecord->setValue('name', 'A2');
		self::assertTrue($nullBaselineState->hasBaseline('name'));
		$this->expectException(SyncException::class);
		$this->syncer()->sync($this->context($this->representations($nullBaselineState), $this->records($nullRecord)));
	}

	private function field(
		string $path,
		CollectionInterface $collection,
		string $fieldName,
		bool $writable = true,
	): RepresentationFieldSchema {
		return new RepresentationFieldSchema($path, $collection, $fieldName, $writable);
	}

	private function fieldSchema(RepresentationFieldSchema ...$fields): RepresentationSchema
	{
		$schema = new RepresentationSchema($fields[0]->getCollection());
		foreach ($fields as $field) {
			$schema->addField($field);
		}

		return $schema;
	}

	private function profiles(): CollectionInterface
	{
		return (new Definitions())
			->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('nickname', 'string')->end()
			->end()->build()->getCollection('profiles');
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

	private function ownerSchemaWithPosts(RecordState $record): RepresentationSchema
	{
		$schema = $this->userSchemaFor($record);
		$schema->addRelation(new RepresentationRelationSchema(
			'posts',
			$record->getCollection(),
			'posts',
			$this->postSchema()
		));

		return $schema;
	}

	private function ownerSchemaWithProfile(RecordState $record): RepresentationSchema
	{
		$schema = $this->userSchemaFor($record);
		$schema->addRelation(new RepresentationRelationSchema(
			'profile',
			$record->getCollection(),
			'profile',
			$this->profileSchema()
		));

		return $schema;
	}

	private function syncer(): RepresentationSyncer
	{
		return new RepresentationSyncer();
	}

	private function usersWithPosts(): CollectionInterface
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('title', 'string')->end()->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('id')
			->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		return $users;
	}
}
