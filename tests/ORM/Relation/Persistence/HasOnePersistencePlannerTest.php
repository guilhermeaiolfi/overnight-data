<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\CommandBuffer;
use ON\Data\ORM\Persistence\FieldMatchPrecondition;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\Persistence\HasOnePersistencePlanner;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class HasOnePersistencePlannerTest extends TestCase
{
	use OrmFixture;

	public function testSetManagedTargetCopiesOwnerKeyIntoTargetOuterKey(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => null]);

		$this->planSet($relation, $owner, $target);

		self::assertSame(10, $target->getValue('user_id'));
	}

	public function testSetManagedTargetWithCustomKeyNamesWorks(): void
	{
		[$relation, $accounts, $profiles] = $this->customKeyModel();
		$owner = RecordState::clean($accounts->getKey('account-1'), ['account_uuid' => 'account-1']);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'owner_uuid' => null]);

		$this->planSet($relation, $owner, $target);

		self::assertSame('account-1', $target->getValue('owner_uuid'));
	}

	public function testSetManagedTargetWithCompositeKeysWorks(): void
	{
		[$relation, $users, $profiles] = $this->compositeKeyModel();
		$owner = RecordState::clean($users->getKey([7, 10]), ['tenant_id' => 7, 'user_id' => 10]);
		$target = RecordState::clean($profiles->getKey([1, 2]), ['tenant_ref' => null, 'user_ref' => null]);

		$this->planSet($relation, $owner, $target);

		self::assertSame(['tenant_ref' => 7, 'user_ref' => 10], $target->getValues());
	}

	public function testSetTargetThatIsNewIsAllowedWhenOwnerKeyValuesAreAvailable(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::new($users, ['id' => 10]);
		$target = RecordState::new($profiles, ['id' => 5, 'label' => 'Draft']);

		$this->planSet($relation, $owner, $target);

		self::assertTrue($target->isNew());
		self::assertSame(['id' => 5, 'label' => 'Draft', 'user_id' => 10], $target->getValues());
	}

	public function testSetTargetMakesCleanTargetDirtyWhenForeignKeyChanges(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 8]);

		$this->planSet($relation, $owner, $target);

		self::assertTrue($target->isDirty());
		self::assertSame(['user_id' => 10], $target->getDirtyValues());
	}

	public function testMissingOwnerKeyValueWritesValueRef(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::new($users, []);
		$target = RecordState::new($profiles, ['id' => 5]);

		$this->planSet($relation, $owner, $target);

		$value = $target->getValue('user_id');
		self::assertInstanceOf(ValueRef::class, $value);
		self::assertSame($owner, $value->getRecord());
		self::assertSame('id', $value->getField());
	}

	public function testNullOwnerKeyValueWritesValueRef(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::new($users, ['id' => null]);
		$target = RecordState::new($profiles, ['id' => 5]);

		$this->planSet($relation, $owner, $target);

		$value = $target->getValue('user_id');
		self::assertInstanceOf(ValueRef::class, $value);
		self::assertSame($owner, $value->getRecord());
		self::assertSame('id', $value->getField());
	}

	public function testUnmanagedCurrentTargetThrows(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5]);
		$reference = ToOneRelationState::known($owner, 'profile', $this->schemaFor($target));
		$reference->set($target);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'profile' target RecordState is not managed by the session.");

		$this->plan($relation, $reference, $this->records($owner));
	}

	public function testValidateTargetRejectsWrongCollection(): void
	{
		[$relation, $users] = $this->singleKeyModel();
		$wrong = RecordState::clean($users->getKey(2), ['id' => 2]);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("Relation 'profile' expects targets from collection 'profiles', got 'users'.");

		(new HasOnePersistencePlanner())->validateTarget($relation, $wrong);
	}

	public function testValidateStateRejectsChangingUnloadedExistingOwner(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5]);
		$reference = new ToOneRelationState($owner, 'profile', $this->schemaFor($target));
		$reference->set($target);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("Relation 'profile' on collection 'users' requires a known baseline before changing an existing owner.");

		(new HasOnePersistencePlanner())->validateState($relation, $reference);
	}

	public function testPlanRejectsChangingUnloadedExistingOwner(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5]);
		$reference = new ToOneRelationState($owner, 'profile', $this->schemaFor($target));
		$reference->set($target);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'profile' on owner collection 'users' requires a known baseline before changing an existing owner.");

		$this->plan($relation, $reference, $this->records($owner, $target));
	}

	public function testValidateStateRejectsUnlinkWhenBaselineForeignKeyConflictsWithOwner(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$baseline = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 99]);
		$reference = ToOneRelationState::known($owner, 'profile', $this->schemaFor($baseline), $baseline);
		$reference->clear();

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('cannot unlink target because it no longer belongs to this owner');

		(new HasOnePersistencePlanner())->validateState($relation, $reference);
	}

	public function testClearNullableHasOneNullsBaselineTargetOuterKeyFields(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$baseline = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);

		$context = $this->planClear($relation, $owner, $baseline);

		self::assertNull($baseline->getValue('user_id'));
		self::assertSame(['user_id' => null], $baseline->getDirtyValues());
		$preconditions = $context->getRecordPreconditions()[$baseline->getStateHash()] ?? [];
		self::assertCount(1, $preconditions);
		self::assertInstanceOf(FieldMatchPrecondition::class, $preconditions[0]);
		self::assertSame(['user_id' => 10], $preconditions[0]->fields);
	}

	public function testClearNonNullableHasOneThrows(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$baseline = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'profile'");
		$this->expectExceptionMessage("owner collection 'users'");
		$this->expectExceptionMessage('not nullable');

		$this->planClear($relation, $owner, $baseline);
	}

	public function testClearExclusiveHasOneMarksBaselineRemoved(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(exclusive: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$baseline = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);

		$this->planClear($relation, $owner, $baseline);

		self::assertTrue($baseline->isRemoved());
		self::assertSame(10, $baseline->getValue('user_id'));
	}

	public function testReplacementNullableNullsOldTargetSetsNewTargetAndAddsOrderDependency(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$oldTarget = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);
		$newTarget = RecordState::clean($profiles->getKey(6), ['id' => 6, 'user_id' => null]);

		$context = $this->planReplacement($relation, $owner, $oldTarget, $newTarget);

		self::assertNull($oldTarget->getValue('user_id'));
		self::assertSame(10, $newTarget->getValue('user_id'));
		self::assertSame(
			[$newTarget->getStateHash() => [$oldTarget->getStateHash() => true]],
			$context->getRecordDependencies(),
		);
	}

	public function testReplacementNonNullableThrowsBeforePartialMutation(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$oldTarget = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);
		$newTarget = RecordState::clean($profiles->getKey(6), ['id' => 6, 'user_id' => null]);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('not nullable');

		try {
			$this->planReplacement($relation, $owner, $oldTarget, $newTarget);
		} finally {
			self::assertSame(10, $oldTarget->getValue('user_id'));
			self::assertNull($newTarget->getValue('user_id'));
			self::assertTrue($oldTarget->isClean());
			self::assertTrue($newTarget->isClean());
		}
	}

	public function testReplacementExclusiveMarksOldTargetRemovedAndOrdersBeforeNewTarget(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(exclusive: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$oldTarget = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);
		$newTarget = RecordState::clean($profiles->getKey(6), ['id' => 6, 'user_id' => null]);

		$context = $this->planReplacement($relation, $owner, $oldTarget, $newTarget);

		self::assertTrue($oldTarget->isRemoved());
		self::assertSame(10, $oldTarget->getValue('user_id'));
		self::assertSame(10, $newTarget->getValue('user_id'));
		self::assertSame(
			[$newTarget->getStateHash() => [$oldTarget->getStateHash() => true]],
			$context->getRecordDependencies(),
		);
	}

	public function testPassingBelongsToRelationThrows(): void
	{
		$registry = new Registry();
		$registry->collection('users')->primaryKey('id')->field('id', 'int')->end()->end();
		$posts = $registry->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end();
		$relation = $posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id');
		self::assertInstanceOf(BelongsToRelation::class, $relation);
		$reference = new ToOneRelationState(RecordState::new($posts, ['user_id' => null]), 'author', new RepresentationSchema($posts));
		$reference->set(RecordState::new($usersRecord = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end()));
		unset($usersRecord);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('must be a has-one relation');

		(new HasOnePersistencePlanner())->plan(
			new PersistenceContext($this->context(), new CommandBuffer()),
			$relation,
			$reference,
		);
	}

	public function testPassingToManyRelationStateChangeThrows(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$collection = new ToManyRelationState(RecordState::new($users, ['id' => 10]), 'profile', new RepresentationSchema($users));
		$collection->add(RecordState::new($profiles));

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('must be a related reference');

		(new HasOnePersistencePlanner())->plan(
			new PersistenceContext($this->context(), new CommandBuffer()),
			$relation,
			$collection,
		);
	}

	public function testPlannerDoesNotClearToOneRelationStateChanges(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => null]);
		$reference = $this->changedReference($relation, $owner, $target);

		$this->plan($relation, $reference, $this->records($owner, $target));

		self::assertTrue($reference->hasChanges());
	}

	public function testPlannerDoesNotAddCommandsToCommandBuffer(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => null]);

		$commands = $this->planSet($relation, $owner, $target)->getCommands();

		self::assertSame([], $commands->getAll());
	}

	public function testPlannerDoesNotMutateOwnerRecordStateValues(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => null]);
		$ownerValues = $owner->getValues();

		$this->planSet($relation, $owner, $target);

		self::assertSame($ownerValues, $owner->getValues());
		self::assertTrue($owner->isClean());
	}

	private function planSet(HasOneRelation $relation, RecordState $owner, RecordState $target): PersistenceContext
	{
		$reference = $this->changedReference($relation, $owner, $target);

		return $this->plan($relation, $reference, $this->records($owner, $target));
	}

	private function planClear(HasOneRelation $relation, RecordState $owner, RecordState $baseline): PersistenceContext
	{
		$reference = ToOneRelationState::known($owner, $relation->getName(), $this->schemaFor($baseline), $baseline);
		$reference->clear();

		return $this->plan($relation, $reference, $this->records($owner, $baseline));
	}

	private function planReplacement(
		HasOneRelation $relation,
		RecordState $owner,
		RecordState $oldTarget,
		RecordState $newTarget,
	): PersistenceContext {
		$reference = ToOneRelationState::known($owner, $relation->getName(), $this->schemaFor($newTarget), $oldTarget);
		$reference->set($newTarget);

		return $this->plan($relation, $reference, $this->records($owner, $oldTarget, $newTarget));
	}

	private function changedReference(HasOneRelation $relation, RecordState $owner, RecordState $target): ToOneRelationState
	{
		$reference = ToOneRelationState::known($owner, $relation->getName(), $this->schemaFor($target));
		$reference->set($target);

		return $reference;
	}

	private function plan(
		HasOneRelation $relation,
		ToOneRelationState $reference,
		RecordStateStore $records,
	): PersistenceContext {
		$commands = new CommandBuffer();
		$context = new PersistenceContext($this->context(null, $records), $commands);
		(new HasOnePersistencePlanner())->plan($context, $relation, $reference);

		return $context;
	}

	private function schemaFor(RecordState $record): RepresentationSchema
	{
		$schema = new RepresentationSchema($record->getCollection());
		foreach (array_keys($record->getValues()) as $field) {
			$field = (string) $field;
			$schema->addField(new RepresentationFieldSchema($field, $record->getCollection(), $field));
		}

		return $schema;
	}

	/**
	 * @return array{0: HasOneRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function singleKeyModel(bool $nullable = false, bool $exclusive = false): array
	{
		$registry = new Registry();
		$profiles = $registry->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$relation = $users->hasOne('profile', 'profiles')
			->innerKey('id')
			->outerKey('user_id')
			->nullable($nullable)
			->exclusive($exclusive);

		return [$relation, $users, $profiles];
	}

	/**
	 * @return array{0: HasOneRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function customKeyModel(): array
	{
		$registry = new Registry();
		$profiles = $registry->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('owner_uuid', 'string')->end();
		$accounts = $registry->collection('accounts')
			->primaryKey('account_uuid')
			->field('account_uuid', 'string')->end();
		$relation = $accounts->hasOne('profile', 'profiles')->innerKey('account_uuid')->outerKey('owner_uuid');

		return [$relation, $accounts, $profiles];
	}

	/**
	 * @return array{0: HasOneRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function compositeKeyModel(): array
	{
		$registry = new Registry();
		$profiles = $registry->collection('profiles')
			->primaryKey('tenant_ref', 'user_ref')
			->field('tenant_ref', 'int')->end()
			->field('user_ref', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end();
		$relation = $users
			->hasOne('profile', 'profiles')
			->innerKey(['tenant_id', 'user_id'])
			->outerKey(['tenant_ref', 'user_ref']);

		return [$relation, $users, $profiles];
	}
}
