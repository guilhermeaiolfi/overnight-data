<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\Persistence\ManyToManyPersistencePlanner;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\Schema\RelationLoadKnowledge;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class ManyToManyPersistencePlannerTest extends TestCase
{
	use OrmFixture;

	public function testAddedTrackedTargetProducesUniqueInsertEffectForThroughCollection(): void
	{
		[$relation, $users, $tags, $through] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$target = RecordSnapshot::clean($tags->getKey(3), ['id' => 3]);

		$effects = $this->planAdd($relation, $owner, $target);

		self::assertCount(1, $effects);
		$effect = $effects[0];
		self::assertSame(RowEffectOperation::Insert, $effect->getOperation());
		self::assertSame($through, $effect->getCollection());
		self::assertTrue($effect->getTarget()->isUnique());
		$this->assertValueRefFor($effect->getValues()['user_id'], $owner, 'id');
		$this->assertValueRefFor($effect->getValues()['tag_id'], $target, 'id');
		self::assertSame(10, $effect->getValues()['user_id']->resolve());
		self::assertSame(3, $effect->getValues()['tag_id']->resolve());
	}

	public function testRemovedTrackedTargetProducesUniqueDeleteEffectWithZeroOrOneExpectation(): void
	{
		[$relation, $users, $tags, $through] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$target = RecordSnapshot::clean($tags->getKey(3), ['id' => 3]);

		$effects = $this->planRemove($relation, $owner, $target);

		self::assertCount(1, $effects);
		$effect = $effects[0];
		self::assertSame(RowEffectOperation::Delete, $effect->getOperation());
		self::assertSame($through, $effect->getCollection());
		self::assertSame(['user_id' => 10, 'tag_id' => 3], $effect->getTarget()->getFields());
		self::assertSame(ExpectedAffectedRows::zeroOrOne()->describe(), $effect->getExpectedAffectedRows()->describe());
		self::assertSame([$owner, $target], array_map(static fn ($t) => $t->getRecord(), $effect->getBefore()));
		self::assertSame([], $effect->getAfter());
	}

	public function testDetachRejectsExistingEndpointMissingOriginalJoinField(): void
	{
		[$relation, $users, $roles] = $this->compositeKeyModel();
		$owner = RecordSnapshot::clean($users->getKey([5, 10]), ['tenant_id' => 5, 'user_id' => 10]);
		$targetState = RecordState::clean($roles->getKey([3, 1]), ['role_id' => 3, 'shard_id' => 1]);
		$targetState->setValue('tenant_id', 6);
		$missingFieldTarget = RecordSnapshot::fromState($targetState);

		try {
			$this->planRemove($relation, $owner, $missingFieldTarget);
			self::fail('Expected missing original non-PK join field to fail.');
		} catch (StateException $exception) {
			self::assertStringContainsString("collection 'roles'", $exception->getMessage());
			self::assertStringContainsString("does not contain original field 'tenant_id'", $exception->getMessage());
			self::assertStringContainsString('Load the full record instead of referencing it only by identity.', $exception->getMessage());
		}

		$nullFieldTarget = RecordSnapshot::clean($roles->getKey([3, 1]), ['tenant_id' => null, 'role_id' => 3, 'shard_id' => 1]);

		$this->expectException(InvalidCommandException::class);
		$this->expectExceptionMessage("Unique row target field 'role_tenant_ref' for collection 'user_role' cannot be null.");

		$this->planRemove($relation, $owner, $nullFieldTarget);
	}

	public function testDetachSkipsNewEndpoints(): void
	{
		[$relation, $users, $tags] = $this->singleKeyModel();
		$newOwner = RecordSnapshot::new($users, ['name' => 'Owner']);
		$cleanTarget = RecordSnapshot::clean($tags->getKey(3), ['id' => 3]);
		$cleanOwner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$newTarget = RecordSnapshot::new($tags, ['name' => 'Tag']);

		self::assertSame([], $this->planRemove($relation, $newOwner, $cleanTarget));
		self::assertSame([], $this->planRemove($relation, $cleanOwner, $newTarget));
	}

	public function testDetachWithSharedThroughColumnRecordsOriginalValueAgreement(): void
	{
		[$relation, $users, $tags] = $this->sharedThroughColumnModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['tenant_id' => 7, 'id' => 10]);
		$target = RecordSnapshot::clean($tags->getKey([3, 1]), ['tenant_id' => 7, 'id' => 3, 'shard_id' => 1]);

		$effect = $this->planRemove($relation, $owner, $target)[0];

		self::assertSame($relation->getThrough()->getCollection(), $effect->getCollection());
		self::assertSame([$owner, $target], array_map(static fn ($t) => $t->getRecord(), $effect->getBefore()));
		self::assertSame([], $effect->getAfter());
		self::assertSame(['tenant_id' => 7, 'user_id' => 10, 'tag_id' => 3], $effect->getTarget()->getFields());
		self::assertSame([['field' => 'tenant_id', 'value' => 7]], $effect->getValueAgreements());
	}

	public function testAddedAndRemovedEffectsPreserveInsertThenDeleteOrder(): void
	{
		[$relation, $users, $tags] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$addOne = RecordSnapshot::clean($tags->getKey(1), ['id' => 1]);
		$addTwo = RecordSnapshot::clean($tags->getKey(2), ['id' => 2]);
		$removeOne = RecordSnapshot::clean($tags->getKey(3), ['id' => 3]);
		$removeTwo = RecordSnapshot::clean($tags->getKey(4), ['id' => 4]);

		$change = new ToManyRelationChange(
			$owner,
			'tags',
			[$removeOne, $removeTwo],
			[$addOne, $addTwo],
			[$removeOne, $removeTwo],
			RelationLoadKnowledge::Full,
		);

		$effects = iterator_to_array((new ManyToManyPersistencePlanner())->plan($relation, $change), false);

		self::assertCount(4, $effects);
		self::assertSame(RowEffectOperation::Insert, $effects[0]->getOperation());
		self::assertSame(1, $effects[0]->getValues()['tag_id']->resolve());
		self::assertSame(RowEffectOperation::Insert, $effects[1]->getOperation());
		self::assertSame(2, $effects[1]->getValues()['tag_id']->resolve());
		self::assertSame(RowEffectOperation::Delete, $effects[2]->getOperation());
		self::assertSame(['user_id' => 10, 'tag_id' => 3], $effects[2]->getTarget()->getFields());
		self::assertSame(RowEffectOperation::Delete, $effects[3]->getOperation());
		self::assertSame(['user_id' => 10, 'tag_id' => 4], $effects[3]->getTarget()->getFields());
	}

	public function testThroughEffectValuesAreKeyedByThroughFields(): void
	{
		[$relation, $users, $tags] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$target = RecordSnapshot::clean($tags->getKey(3), ['id' => 3]);

		$effects = $this->planAdd($relation, $owner, $target);

		self::assertSame(['user_id', 'tag_id'], array_keys($effects[0]->getValues()));
	}

	public function testAddedItemWithGeneratedOwnerKeyCreatesInsertEffectContainingValueRef(): void
	{
		[$relation, $users, $tags] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($users, ['name' => 'Owner']);
		$target = RecordSnapshot::clean($tags->getKey(3), ['id' => 3]);

		$effect = $this->planAdd($relation, $owner, $target)[0];

		$this->assertValueRefFor($effect->getValues()['user_id'], $owner, 'id');
		$this->assertValueRefFor($effect->getValues()['tag_id'], $target, 'id');
		self::assertTrue($effect->getValues()['tag_id']->isResolved());
		self::assertFalse($effect->getValues()['user_id']->isResolved());
	}

	public function testAddedItemWithGeneratedTargetKeyCreatesInsertEffectContainingValueRef(): void
	{
		[$relation, $users, $tags] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$target = RecordSnapshot::new($tags, ['name' => 'Tag']);

		$effect = $this->planAdd($relation, $owner, $target)[0];

		$this->assertValueRefFor($effect->getValues()['user_id'], $owner, 'id');
		$this->assertValueRefFor($effect->getValues()['tag_id'], $target, 'id');
		self::assertTrue($effect->getValues()['user_id']->isResolved());
		self::assertFalse($effect->getValues()['tag_id']->isResolved());
	}

	public function testAddedItemWithGeneratedOwnerAndTargetKeysCreatesTwoValueRefs(): void
	{
		[$relation, $users, $tags] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($users, ['name' => 'Owner']);
		$target = RecordSnapshot::new($tags, ['name' => 'Tag']);

		$effect = $this->planAdd($relation, $owner, $target)[0];

		$this->assertValueRefFor($effect->getValues()['user_id'], $owner, 'id');
		$this->assertValueRefFor($effect->getValues()['tag_id'], $target, 'id');
		self::assertFalse($effect->getValues()['user_id']->isResolved());
		self::assertFalse($effect->getValues()['tag_id']->isResolved());
	}

	public function testCustomThroughFieldNamesWork(): void
	{
		[$relation, $accounts, $roles] = $this->customKeyModel();
		$owner = RecordSnapshot::clean($accounts->getKey(10), ['id' => 10]);
		$target = RecordSnapshot::clean($roles->getKey(3), ['id' => 3]);

		$effect = $this->planAdd($relation, $owner, $target)[0];

		self::assertSame(10, $effect->getValues()['account_ref']->resolve());
		self::assertSame(3, $effect->getValues()['role_ref']->resolve());
	}

	public function testCompositeOwnerAndTargetKeysWork(): void
	{
		[$relation, $users, $roles] = $this->compositeKeyModel();
		$owner = RecordSnapshot::clean($users->getKey([5, 10]), ['tenant_id' => 5, 'user_id' => 10]);
		$target = RecordSnapshot::clean($roles->getKey([3, 1]), ['tenant_id' => 6, 'role_id' => 3, 'shard_id' => 1]);

		$effect = $this->planAdd($relation, $owner, $target)[0];
		$values = $effect->getValues();

		self::assertSame(5, $values['tenant_ref']->resolve());
		self::assertSame(10, $values['user_ref']->resolve());
		self::assertSame(6, $values['role_tenant_ref']->resolve());
		self::assertSame(3, $values['role_ref']->resolve());
	}

	public function testSharedThroughColumnRecordsValueAgreement(): void
	{
		[$relation, $users, $tags] = $this->sharedThroughColumnModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['tenant_id' => 7, 'id' => 10]);
		$target = RecordSnapshot::clean($tags->getKey([3, 1]), ['tenant_id' => 7, 'id' => 3, 'shard_id' => 1]);

		$effect = $this->planAdd($relation, $owner, $target)[0];
		self::assertCount(1, $effect->getValueAgreements());
		self::assertSame('tenant_id', $effect->getValueAgreements()[0]['field']);
		$this->assertValueRefFor($effect->getValueAgreements()[0]['value'], $target, 'tenant_id');
	}

	public function testPassingNonM2MRelationThrows(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->end();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('posts');
		self::assertInstanceOf(HasManyRelation::class, $relation);
		$change = new ToManyRelationChange(RecordSnapshot::new($users, ['id' => 10]), 'posts', [], [], [], RelationLoadKnowledge::Unknown);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('must be a many-to-many relation');

		iterator_to_array((new ManyToManyPersistencePlanner())->plan($relation, $change), false);
	}

	public function testPassingToOneRelationChangeThrows(): void
	{
		[$relation, $users] = $this->singleKeyModel();
		$change = new ToOneRelationChange(RecordSnapshot::new($users, ['id' => 10]), 'tags', null, null, RelationLoadKnowledge::Unknown);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('must be a related collection');

		iterator_to_array((new ManyToManyPersistencePlanner())->plan($relation, $change), false);
	}

	public function testValidateRejectsInvalidCollectionAndUnknownDetach(): void
	{
		[$relation, $users, $tags] = $this->singleKeyModel();
		$planner = new ManyToManyPersistencePlanner();

		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$wrongAdded = new ToManyRelationState($owner, 'tags');
		$wrongAdded->add(RecordState::new($users));

		try {
			$planner->validate($relation, $wrongAdded);
			self::fail('Expected validate() to reject added target from wrong collection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$wrongRemoved = new ToManyRelationState($owner, 'tags');
		$wrongRemoved->remove(RecordState::new($users));

		try {
			$planner->validate($relation, $wrongRemoved);
			self::fail('Expected validate() to reject removed target from wrong collection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$known = RecordState::clean($tags->getKey(1), ['id' => 1]);
		$unknown = RecordState::clean($tags->getKey(2), ['id' => 2]);
		$full = ToManyRelationState::full($owner, 'tags', [$known]);
		$full->remove($unknown);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('Cannot detach unknown target');
		$planner->validate($relation, $full);
	}

	private function assertValueRefFor(mixed $value, RecordSnapshot $record, string $field): void
	{
		self::assertInstanceOf(ValueRef::class, $value);
		self::assertSame($record, $value->getRecord());
		self::assertSame($field, $value->getField());
	}

	/**
	 * @return list<RowEffect>
	 */
	private function planAdd(M2MRelation $relation, RecordSnapshot $owner, RecordSnapshot $target): array
	{
		$change = new ToManyRelationChange($owner, $relation->getName(), [], [$target], [], RelationLoadKnowledge::Partial);

		return iterator_to_array((new ManyToManyPersistencePlanner())->plan($relation, $change), false);
	}

	/**
	 * @return list<RowEffect>
	 */
	private function planRemove(M2MRelation $relation, RecordSnapshot $owner, RecordSnapshot $target): array
	{
		$change = new ToManyRelationChange($owner, $relation->getName(), [$target], [], [$target], RelationLoadKnowledge::Full);

		return iterator_to_array((new ManyToManyPersistencePlanner())->plan($relation, $change), false);
	}

	/**
	 * @return array{0: M2MRelation, 1: CollectionInterface, 2: CollectionInterface, 3: CollectionInterface}
	 */
	private function singleKeyModel(): array
	{
		$definitions = new Definitions();
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end()->end();
		$definitions->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$users->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('tags');
		$tags = $registry->getCollection('tags');
		$through = $registry->getCollection('user_tag');
		self::assertInstanceOf(M2MRelation::class, $relation);
		self::assertInstanceOf(CollectionInterface::class, $tags);
		self::assertInstanceOf(CollectionInterface::class, $through);

		return [$relation, $users, $tags, $through];
	}

	/**
	 * @return array{0: M2MRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function customKeyModel(): array
	{
		$definitions = new Definitions();
		$definitions->collection('roles')->primaryKey('id')->field('id', 'int')->end()->end();
		$definitions->collection('account_role')
			->field('account_ref', 'int')->end()
			->field('role_ref', 'int')->end()
			->end();
		$accounts = $definitions->collection('accounts')
			->primaryKey('id')
			->field('id', 'int')->end();
		$accounts->relation('roles', MutableM2MRelation::class)
			->collection('roles')
			->innerKey('id')
			->outerKey('id')
			->through('account_role')
				->innerKey('account_ref')
				->outerKey('role_ref')
				->end();
		$registry = $definitions->build();
		$accounts = $registry->getCollection('accounts');
		$relation = $accounts->getRelation('roles');
		$roles = $registry->getCollection('roles');
		self::assertInstanceOf(M2MRelation::class, $relation);
		self::assertInstanceOf(CollectionInterface::class, $roles);

		return [$relation, $accounts, $roles];
	}

	/**
	 * @return array{0: M2MRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function compositeKeyModel(): array
	{
		$definitions = new Definitions();
		$definitions->collection('roles')
			->primaryKey('role_id', 'shard_id')
			->field('tenant_id', 'int')->end()
			->field('role_id', 'int')->end()
			->field('shard_id', 'int')->end()
			->end();
		$definitions->collection('user_role')
			->field('tenant_ref', 'int')->end()
			->field('user_ref', 'int')->end()
			->field('role_tenant_ref', 'int')->end()
			->field('role_ref', 'int')->end()
			->end();
		$users = $definitions->collection('users')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end();
		$users->relation('roles', MutableM2MRelation::class)
			->collection('roles')
			->innerKey(['tenant_id', 'user_id'])
			->outerKey(['tenant_id', 'role_id'])
			->through('user_role')
				->innerKey(['tenant_ref', 'user_ref'])
				->outerKey(['role_tenant_ref', 'role_ref'])
				->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('roles');
		$roles = $registry->getCollection('roles');
		self::assertInstanceOf(M2MRelation::class, $relation);
		self::assertInstanceOf(CollectionInterface::class, $roles);

		return [$relation, $users, $roles];
	}

	/**
	 * @return array{M2MRelation, CollectionInterface, CollectionInterface}
	 */
	private function sharedThroughColumnModel(): array
	{
		$definitions = new Definitions();
		$tags = $definitions->collection('tags')->primaryKey('id', 'shard_id')->field('tenant_id', 'int')->end()->field('id', 'int')->end()->field('shard_id', 'int')->end();
		$definitions->collection('user_tag')->field('tenant_id', 'int')->end()->field('user_id', 'int')->end()->field('tag_id', 'int')->end();
		$users = $definitions->collection('users')->primaryKey('id')->field('tenant_id', 'int')->end()->field('id', 'int')->end();
		$users->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey(['tenant_id', 'id'])
			->outerKey(['tenant_id', 'id'])
			->through('user_tag')
				->innerKey(['tenant_id', 'user_id'])
				->outerKey(['tenant_id', 'tag_id'])
				->end();
		$registry = $definitions->build();
		$tags = $registry->getCollection('tags');
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $relation);

		return [$relation, $users, $tags];
	}
}
