<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\CommandBuffer;
use ON\Data\ORM\Persistence\FieldMatchPrecondition;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Persistence\RelatedRowPrecondition;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\Persistence\HasManyPersistencePlanner;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class HasManyPersistencePlannerTest extends TestCase
{
	use OrmFixture;

	public function testAddedManagedChildCopiesOwnerKeyIntoChildOuterKey(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => null]);

		$this->planSingleAdd($relation, $owner, $child);

		self::assertSame(10, $child->getValue('user_id'));
	}

	public function testAddedManagedChildWithCustomKeyNamesWorks(): void
	{
		[$relation, $accounts, $posts] = $this->customKeyModel();
		$owner = RecordState::clean($accounts->getKey('account-1'), ['account_uuid' => 'account-1']);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'author_uuid' => null]);

		$this->planSingleAdd($relation, $owner, $child);

		self::assertSame('account-1', $child->getValue('author_uuid'));
	}

	public function testAddedManagedChildWithCompositeKeysWorks(): void
	{
		[$relation, $users, $posts] = $this->compositeKeyModel();
		$owner = RecordState::clean($users->getKey([7, 10]), ['tenant_id' => 7, 'user_id' => 10]);
		$child = RecordState::clean($posts->getKey([1, 2]), ['tenant_ref' => null, 'user_ref' => null]);

		$this->planSingleAdd($relation, $owner, $child);

		self::assertSame(['tenant_ref' => 7, 'user_ref' => 10], $child->getValues());
	}

	public function testAddedChildThatIsNewIsAllowedWhenOwnerKeysAreAvailable(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::new($users, ['id' => 10]);
		$child = RecordState::new($posts, ['title' => 'Draft']);

		$this->planSingleAdd($relation, $owner, $child);

		self::assertTrue($child->isNew());
		self::assertSame(['title' => 'Draft', 'user_id' => 10], $child->getValues());
	}

	public function testAddedCleanChildBecomesDirtyWhenForeignKeyChanges(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => 8]);

		$this->planSingleAdd($relation, $owner, $child);

		self::assertTrue($child->isDirty());
		self::assertSame(['user_id' => 10], $child->getDirtyValues());
	}

	public function testAddedChildWithSameForeignKeyDoesNotCreateDirtyValues(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => 10]);

		$this->planSingleAdd($relation, $owner, $child);

		self::assertTrue($child->isClean());
		self::assertSame([], $child->getDirtyValues());
	}

	public function testUnmanagedChildRecordThrows(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5]);
		$collection = new ToManyRelationState($owner, 'posts', $this->schemaFor($child));
		$collection->add($child);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'posts' child RecordState is not managed by the session.");

		$this->plan($relation, $collection, $this->records($owner));
	}

	public function testMissingOwnerKeyValueWritesValueRef(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::new($users, []);
		$child = RecordState::new($posts, ['title' => 'Draft']);

		$this->planSingleAdd($relation, $owner, $child);

		$value = $child->getValue('user_id');
		self::assertInstanceOf(ValueRef::class, $value);
		self::assertSame($owner, $value->getRecord());
		self::assertSame('id', $value->getField());
	}

	public function testNullOwnerKeyValueWritesValueRef(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::new($users, ['id' => null]);
		$child = RecordState::new($posts, ['title' => 'Draft']);

		$this->planSingleAdd($relation, $owner, $child);

		$value = $child->getValue('user_id');
		self::assertInstanceOf(ValueRef::class, $value);
		self::assertSame($owner, $value->getRecord());
		self::assertSame('id', $value->getField());
	}

	public function testRemovedChildOnNullableRelationSetsChildOuterKeyFieldsToNullAndAttachesPrecondition(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => 10]);

		$context = $this->planSingleRemove($relation, $owner, $child);

		self::assertNull($child->getValue('user_id'));
		self::assertSame(['user_id' => null], $child->getDirtyValues());
		$preconditions = $context->getRecordPreconditions()[$child->getStateHash()] ?? [];
		self::assertCount(1, $preconditions);
		self::assertInstanceOf(FieldMatchPrecondition::class, $preconditions[0]);
		self::assertSame(['user_id' => 10], $preconditions[0]->fields);
	}

	public function testRemovedChildOnNullableCompositeRelationSetsAllChildOuterKeysToNull(): void
	{
		[$relation, $users, $posts] = $this->compositeKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey([7, 10]), ['tenant_id' => 7, 'user_id' => 10]);
		$child = RecordState::clean($posts->getKey([7, 10]), ['tenant_ref' => 7, 'user_ref' => 10]);

		$this->planSingleRemove($relation, $owner, $child);

		self::assertSame(['tenant_ref' => null, 'user_ref' => null], $child->getValues());
		self::assertSame(['tenant_ref' => null, 'user_ref' => null], $child->getDirtyValues());
	}

	public function testRemovedChildOnNonPKJoinAttachesRelatedRowPrecondition(): void
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_code', 'string')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$relation = $users->hasMany('posts', 'posts')->innerKey('code')->outerKey('author_code')->nullable(true);

		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5]);
		$collection = new ToManyRelationState($owner, 'posts', $this->schemaFor($child));
		$collection->remove($child);

		$planner = new HasManyPersistencePlanner();
		$planner->validateState($relation, $collection);

		$context = new PersistenceContext($this->context(null, $this->records($owner, $child)), new CommandBuffer());
		$planner->plan($context, $relation, $collection);

		self::assertNull($child->getValue('author_code'));
		$preconditions = $context->getRecordPreconditions()[$child->getStateHash()] ?? [];
		self::assertCount(1, $preconditions);
		self::assertInstanceOf(RelatedRowPrecondition::class, $preconditions[0]);
		self::assertSame(['id' => 10], $preconditions[0]->identity);
		self::assertSame($relation->getKeyPairing(), $preconditions[0]->keys);
	}

	public function testRemovedChildOnNonNullableRelationThrows(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => 10]);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'posts'");
		$this->expectExceptionMessage("owner collection 'users'");
		$this->expectExceptionMessage('not nullable');

		$this->planSingleRemove($relation, $owner, $child);
	}

	public function testRemovedChildOnExclusiveRelationMarksChildRemovedWithPrecondition(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(exclusive: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => 10]);

		$context = $this->planSingleRemove($relation, $owner, $child);

		self::assertTrue($child->isRemoved());
		self::assertSame(10, $child->getValue('user_id'));
		$preconditions = $context->getRecordPreconditions()[$child->getStateHash()] ?? [];
		self::assertCount(1, $preconditions);
		self::assertInstanceOf(FieldMatchPrecondition::class, $preconditions[0]);
	}

	public function testRemovedChildThatIsNotManagedThrows(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => 10]);
		$collection = ToManyRelationState::full($owner, 'posts', $this->schemaFor($child), [$child]);
		$collection->remove($child);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'posts' child RecordState is not managed by the session.");

		$this->plan($relation, $collection, $this->records($owner));
	}

	public function testValidateTargetRejectsWrongCollection(): void
	{
		[$relation, $users] = $this->singleKeyModel(nullable: true);
		$wrong = RecordState::clean($users->getKey(2), ['id' => 2]);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("Relation 'posts' expects targets from collection 'posts', got 'users'.");

		(new HasManyPersistencePlanner())->validateTarget($relation, $wrong);
	}

	public function testValidateStateRejectsUnknownDetachFromFullyLoadedCollection(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$known = RecordState::clean($posts->getKey(1), ['id' => 1, 'user_id' => 10]);
		$unknown = RecordState::clean($posts->getKey(2), ['id' => 2, 'user_id' => 10]);
		$collection = ToManyRelationState::full($owner, 'posts', $this->schemaFor($known), [$known]);
		$collection->remove($unknown);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("Cannot detach unknown target from fully loaded relation 'posts' on collection 'users'.");

		(new HasManyPersistencePlanner())->validateState($relation, $collection);
	}

	public function testValidateStateRejectsDetachWhenChildForeignKeyConflictsWithOwner(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$otherChild = RecordState::clean($posts->getKey(2), ['id' => 2, 'user_id' => 99]);
		$collection = new ToManyRelationState($owner, 'posts', $this->schemaFor($otherChild));
		$collection->remove($otherChild);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("cannot remove child because it no longer belongs to this owner");

		(new HasManyPersistencePlanner())->validateState($relation, $collection);
	}

	public function testPassingNonHasManyRelationThrows(): void
	{
		$registry = new Registry();
		$registry->collection('users')->primaryKey('id')->field('id', 'int')->end()->end();
		$posts = $registry->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end();
		$relation = $posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id');
		self::assertInstanceOf(BelongsToRelation::class, $relation);
		$collection = new ToManyRelationState(RecordState::new($posts, ['user_id' => 10]), 'author', new RepresentationSchema($posts));

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('must be a has-many relation');

		(new HasManyPersistencePlanner())->plan(
			new PersistenceContext($this->context(), new CommandBuffer()),
			$relation,
			$collection,
		);
	}

	public function testPlannerDoesNotClearToManyRelationStateChanges(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5]);
		$collection = new ToManyRelationState($owner, 'posts', $this->schemaFor($child));
		$collection->add($child);

		$this->plan($relation, $collection, $this->records($owner, $child));

		self::assertTrue($collection->hasChanges());
	}

	public function testPlannerDoesNotAddCommandsToCommandBuffer(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5]);
		$commands = $this->planSingleAdd($relation, $owner, $child);

		self::assertSame([], $commands->getAll());
	}

	public function testPlannerDoesNotMutateOwnerRecordStateValues(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5]);
		$ownerValues = $owner->getValues();

		$this->planSingleAdd($relation, $owner, $child);

		self::assertSame($ownerValues, $owner->getValues());
		self::assertTrue($owner->isClean());
	}

	private function planSingleAdd(HasManyRelation $relation, RecordState $owner, RecordState $child): CommandBuffer
	{
		$collection = new ToManyRelationState($owner, $relation->getName(), $this->schemaFor($child));
		$collection->add($child);

		return $this->plan($relation, $collection, $this->records($owner, $child))->getCommands();
	}

	private function planSingleRemove(HasManyRelation $relation, RecordState $owner, RecordState $child): PersistenceContext
	{
		$collection = ToManyRelationState::full(
			$owner,
			$relation->getName(),
			$this->schemaFor($child),
			[$child],
		);
		$collection->remove($child);

		return $this->plan($relation, $collection, $this->records($owner, $child));
	}

	private function plan(
		HasManyRelation $relation,
		ToManyRelationState $collection,
		RecordStateStore $records,
	): PersistenceContext {
		$commands = new CommandBuffer();
		$context = new PersistenceContext($this->context(null, $records), $commands);
		(new HasManyPersistencePlanner())->plan($context, $relation, $collection);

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
	 * @return array{0: HasManyRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function singleKeyModel(bool $nullable = false, bool $exclusive = false): array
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
		$relation = $users->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('user_id')
			->nullable($nullable)
			->exclusive($exclusive);

		return [$relation, $users, $posts];
	}

	/**
	 * @return array{0: HasManyRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function customKeyModel(): array
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_uuid', 'string')->end();
		$accounts = $registry->collection('accounts')
			->primaryKey('account_uuid')
			->field('account_uuid', 'string')->end();
		$relation = $accounts->hasMany('posts', 'posts')->innerKey('account_uuid')->outerKey('author_uuid');

		return [$relation, $accounts, $posts];
	}

	/**
	 * @return array{0: HasManyRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function compositeKeyModel(bool $nullable = false): array
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('tenant_ref', 'user_ref')
			->field('tenant_ref', 'int')->end()
			->field('user_ref', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end();
		$relation = $users
			->hasMany('posts', 'posts')
			->innerKey(['tenant_id', 'user_id'])
			->outerKey(['tenant_ref', 'user_ref'])
			->nullable($nullable);

		return [$relation, $users, $posts];
	}
}
