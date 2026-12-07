<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\M2MRelation;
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
use ON\Data\Schema\RepresentationSchema;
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
		$target = RecordSnapshot::clean($roles->getKey([6, 3]), ['tenant_id' => 6, 'role_id' => 3]);

		$effect = $this->planAdd($relation, $owner, $target)[0];
		$values = $effect->getValues();

		self::assertSame(5, $values['tenant_ref']->resolve());
		self::assertSame(10, $values['user_ref']->resolve());
		self::assertSame(6, $values['role_tenant_ref']->resolve());
		self::assertSame(3, $values['role_ref']->resolve());
	}

	public function testSharedThroughColumnRecordsValueAgreement(): void
	{
		$registry = new Registry();
		$tags = $registry->collection('tags')->primaryKey('tenant_id', 'id')->field('tenant_id', 'int')->end()->field('id', 'int')->end();
		$registry->collection('user_tag')->field('tenant_id', 'int')->end()->field('user_id', 'int')->end()->field('tag_id', 'int')->end();
		$users = $registry->collection('users')->primaryKey('tenant_id', 'id')->field('tenant_id', 'int')->end()->field('id', 'int')->end();
		$relation = $users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey(['tenant_id', 'id'])
			->outerKey(['tenant_id', 'id'])
			->through('user_tag')
				->innerKey(['tenant_id', 'user_id'])
				->outerKey(['tenant_id', 'tag_id'])
				->end();
		self::assertInstanceOf(M2MRelation::class, $relation);

		$owner = RecordSnapshot::clean($users->getKey([7, 10]), ['tenant_id' => 7, 'id' => 10]);
		$target = RecordSnapshot::clean($tags->getKey([7, 3]), ['tenant_id' => 7, 'id' => 3]);

		$effect = $this->planAdd($relation, $owner, $target)[0];
		self::assertCount(1, $effect->getValueAgreements());
		self::assertSame('tenant_id', $effect->getValueAgreements()[0]['field']);
		$this->assertValueRefFor($effect->getValueAgreements()[0]['value'], $target, 'tenant_id');
	}

	public function testComputedThroughCollectionWorksWithoutExplicitThroughDeclaration(): void
	{
		$registry = new Registry();
		$tags = $registry->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$users = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$relation = $users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		self::assertInstanceOf(M2MRelation::class, $relation);
		self::assertNull($registry->getDeclaredCollection('user_tag'));

		$computedThrough = $registry->getCollection('user_tag');
		self::assertInstanceOf(CollectionInterface::class, $computedThrough);

		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$target = RecordSnapshot::clean($tags->getKey(3), ['id' => 3]);

		$addEffects = $this->planAdd($relation, $owner, $target);
		self::assertCount(1, $addEffects);
		self::assertSame(RowEffectOperation::Insert, $addEffects[0]->getOperation());
		self::assertSame($computedThrough, $addEffects[0]->getCollection());
		self::assertTrue($addEffects[0]->getTarget()->isUnique());
		self::assertSame(10, $addEffects[0]->getValues()['user_id']->resolve());
		self::assertSame(3, $addEffects[0]->getValues()['tag_id']->resolve());

		$removeEffects = $this->planRemove($relation, $owner, $target);
		self::assertCount(1, $removeEffects);
		self::assertSame(RowEffectOperation::Delete, $removeEffects[0]->getOperation());
		self::assertSame($computedThrough, $removeEffects[0]->getCollection());
		self::assertSame(['user_id' => 10, 'tag_id' => 3], $removeEffects[0]->getTarget()->getFields());
	}

	public function testRemovedTargetMissingBaselineOrdersAfterEndpointAndSharedFieldFallsBackToValueRefs(): void
	{
		$registry = new Registry();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('tenant_id', 'int')->end();
		$tags = $registry->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('tenant_id', 'int')->end();

		$distinctRelation = $users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('tenant_id')
			->outerKey('id')
			->through('user_tag_distinct')
				->innerKey('user_tenant')
				->outerKey('tag_id')
				->end();
		self::assertInstanceOf(M2MRelation::class, $distinctRelation);

		$ownerWithoutTenant = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$targetWithId = RecordSnapshot::clean($tags->getKey(3), ['id' => 3, 'tenant_id' => 10]);

		$distinctEffect = $this->planRemove($distinctRelation, $ownerWithoutTenant, $targetWithId)[0];
		self::assertSame([$targetWithId], array_map(static fn ($t) => $t->getRecord(), $distinctEffect->getBefore()));
		self::assertSame([$ownerWithoutTenant], array_map(static fn ($t) => $t->getRecord(), $distinctEffect->getAfter()));
		$this->assertValueRefFor($distinctEffect->getTarget()->getFields()['user_tenant'], $ownerWithoutTenant, 'tenant_id');
		self::assertSame(3, $distinctEffect->getTarget()->getFields()['tag_id']);

		$sharedTags = $registry->collection('shared_tags')
			->primaryKey('id', 'shard')
			->field('id', 'int')->end()
			->field('shard', 'int')->end()
			->field('tenant_id', 'int')->end();

		$sharedRelation = $users->relation('shared_tags', M2MRelation::class)
			->collection('shared_tags')
			->innerKey(['tenant_id', 'id'])
			->outerKey(['tenant_id', 'id'])
			->through('user_tag_shared')
				->innerKey(['tenant_id', 'user_id'])
				->outerKey(['tenant_id', 'tag_id'])
				->end();
		self::assertInstanceOf(M2MRelation::class, $sharedRelation);

		$ownerWithTenant = RecordSnapshot::clean($users->getKey(1), ['id' => 1, 'tenant_id' => 10]);
		$targetWithoutTenant = RecordSnapshot::clean($sharedTags->getKey([3, 1]), ['id' => 3, 'shard' => 1]);

		$sharedEffect = $this->planRemove($sharedRelation, $ownerWithTenant, $targetWithoutTenant)[0];
		self::assertSame([], $sharedEffect->getBefore());
		self::assertSame([$ownerWithTenant, $targetWithoutTenant], array_map(static fn ($t) => $t->getRecord(), $sharedEffect->getAfter()));
		$this->assertValueRefFor($sharedEffect->getTarget()->getFields()['tenant_id'], $ownerWithTenant, 'tenant_id');
		self::assertCount(1, $sharedEffect->getValueAgreements());
		self::assertSame('tenant_id', $sharedEffect->getValueAgreements()[0]['field']);
		$this->assertValueRefFor($sharedEffect->getValueAgreements()[0]['value'], $targetWithoutTenant, 'tenant_id');
	}

	public function testPassingNonM2MRelationThrows(): void
	{
		$registry = new Registry();
		$registry->collection('posts')->primaryKey('id')->field('id', 'int')->end()->end();
		$users = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$relation = $users->hasMany('posts', 'posts')->innerKey('id')->outerKey('id');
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
		$wrongAdded = new ToManyRelationState($owner, 'tags', new RepresentationSchema($tags));
		$wrongAdded->add(RecordState::new($users));

		try {
			$planner->validate($relation, $wrongAdded);
			self::fail('Expected validate() to reject added target from wrong collection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$wrongRemoved = new ToManyRelationState($owner, 'tags', new RepresentationSchema($tags));
		$wrongRemoved->remove(RecordState::new($users));

		try {
			$planner->validate($relation, $wrongRemoved);
			self::fail('Expected validate() to reject removed target from wrong collection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$known = RecordState::clean($tags->getKey(1), ['id' => 1]);
		$unknown = RecordState::clean($tags->getKey(2), ['id' => 2]);
		$full = ToManyRelationState::full($owner, 'tags', new RepresentationSchema($tags), [$known]);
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
		$registry = new Registry();
		$registry->collection('tags')->primaryKey('id')->field('id', 'int')->end()->end();
		$registry->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$relation = $users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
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
		$registry = new Registry();
		$registry->collection('roles')->primaryKey('id')->field('id', 'int')->end()->end();
		$registry->collection('account_role')
			->field('account_ref', 'int')->end()
			->field('role_ref', 'int')->end()
			->end();
		$accounts = $registry->collection('accounts')
			->primaryKey('id')
			->field('id', 'int')->end();
		$relation = $accounts->relation('roles', M2MRelation::class)
			->collection('roles')
			->innerKey('id')
			->outerKey('id')
			->through('account_role')
				->innerKey('account_ref')
				->outerKey('role_ref')
				->end();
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
		$registry = new Registry();
		$registry->collection('roles')
			->primaryKey('tenant_id', 'role_id')
			->field('tenant_id', 'int')->end()
			->field('role_id', 'int')->end()
			->end();
		$registry->collection('user_role')
			->field('tenant_ref', 'int')->end()
			->field('user_ref', 'int')->end()
			->field('role_tenant_ref', 'int')->end()
			->field('role_ref', 'int')->end()
			->end();
		$users = $registry->collection('users')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end();
		$relation = $users->relation('roles', M2MRelation::class)
			->collection('roles')
			->innerKey(['tenant_id', 'user_id'])
			->outerKey(['tenant_id', 'role_id'])
			->through('user_role')
				->innerKey(['tenant_ref', 'user_ref'])
				->outerKey(['role_tenant_ref', 'role_ref'])
				->end();
		$roles = $registry->getCollection('roles');
		self::assertInstanceOf(M2MRelation::class, $relation);
		self::assertInstanceOf(CollectionInterface::class, $roles);

		return [$relation, $users, $roles];
	}
}
