<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\Persistence\BelongsToPersistencePlanner;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class BelongsToPersistencePlannerTest extends TestCase
{
	use OrmFixture;

	public function testSetTrackedTargetCopiesTargetKeyIntoOwnerInnerKeyEffect(): void
	{
		[$relation, $posts, $users] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'author_id' => null]);
		$target = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);

		$effects = $this->planSet($relation, $owner, $target);

		self::assertCount(1, $effects);
		self::assertSame(RowEffectOperation::Update, $effects[0]->getOperation());
		self::assertSame($owner, $effects[0]->getTarget()->getRecord());
		$ref = $effects[0]->getValues()['author_id'];
		self::assertInstanceOf(ValueRef::class, $ref);
		self::assertSame(10, $ref->resolve());
	}

	public function testSetTrackedTargetWithCustomKeyNamesWorks(): void
	{
		[$relation, $posts, $accounts] = $this->customKeyModel();
		$owner = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'author_uuid' => null]);
		$target = RecordSnapshot::clean($accounts->getKey('account-1'), ['uuid' => 'account-1']);

		$effects = $this->planSet($relation, $owner, $target);

		$ref = $effects[0]->getValues()['author_uuid'];
		self::assertInstanceOf(ValueRef::class, $ref);
		self::assertSame('account-1', $ref->resolve());
	}

	public function testSetTrackedTargetWithCompositeKeysWorks(): void
	{
		[$relation, $posts, $users] = $this->compositeKeyModel();
		$owner = RecordSnapshot::clean($posts->getKey([1, 2]), ['tenant_ref' => null, 'author_ref' => null]);
		$target = RecordSnapshot::clean($users->getKey([7, 10]), ['tenant_id' => 7, 'user_id' => 10]);

		$effects = $this->planSet($relation, $owner, $target);

		$values = $effects[0]->getValues();
		self::assertInstanceOf(ValueRef::class, $values['tenant_ref']);
		self::assertInstanceOf(ValueRef::class, $values['author_ref']);
		self::assertSame(7, $values['tenant_ref']->resolve());
		self::assertSame(10, $values['author_ref']->resolve());
	}

	public function testSetTargetThatIsNewIsAllowedWhenTargetKeyValuesAreAvailable(): void
	{
		[$relation, $posts, $users] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($posts, ['id' => 5, 'author_id' => null]);
		$target = RecordSnapshot::new($users, ['id' => 10, 'name' => 'Ada']);

		$effects = $this->planSet($relation, $owner, $target);

		$ref = $effects[0]->getValues()['author_id'];
		self::assertInstanceOf(ValueRef::class, $ref);
		self::assertSame(10, $ref->resolve());
	}

	public function testMissingTargetKeyValueProducesUnresolvedValueRef(): void
	{
		[$relation, $posts, $users] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($posts, ['author_id' => null]);
		$target = RecordSnapshot::new($users, ['name' => 'Ada']);

		$effects = $this->planSet($relation, $owner, $target);

		$value = $effects[0]->getValues()['author_id'];
		self::assertInstanceOf(ValueRef::class, $value);
		self::assertSame($target, $value->getRecord());
		self::assertSame('id', $value->getField());
		self::assertFalse($value->isResolved());
	}

	public function testNullTargetKeyValueProducesUnresolvedValueRef(): void
	{
		[$relation, $posts, $users] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($posts, ['author_id' => null]);
		$target = RecordSnapshot::new($users, ['id' => null]);

		$effects = $this->planSet($relation, $owner, $target);

		$value = $effects[0]->getValues()['author_id'];
		self::assertInstanceOf(ValueRef::class, $value);
		self::assertSame($target, $value->getRecord());
		self::assertSame('id', $value->getField());
		self::assertFalse($value->isResolved());
	}

	public function testClearNullableBelongsToSetsOwnerInnerKeyFieldsToNull(): void
	{
		[$relation, $posts] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'author_id' => 10]);

		$effects = $this->planClear($relation, $owner);

		self::assertCount(1, $effects);
		self::assertSame(RowEffectOperation::Update, $effects[0]->getOperation());
		self::assertSame(['author_id' => null], $effects[0]->getValues());
	}

	public function testClearNullableCompositeBelongsToSetsAllOwnerInnerKeyFieldsToNull(): void
	{
		[$relation, $posts] = $this->compositeKeyModel();
		$owner = RecordSnapshot::clean($posts->getKey([7, 10]), ['tenant_ref' => 7, 'author_ref' => 10]);

		$effects = $this->planClear($relation, $owner);

		self::assertSame(['tenant_ref' => null, 'author_ref' => null], $effects[0]->getValues());
	}

	public function testClearNonNullableBelongsToThrows(): void
	{
		[$relation, $posts] = $this->singleKeyModel(nullable: false);
		$owner = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'author_id' => 10]);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'author'");
		$this->expectExceptionMessage("owner collection 'posts'");
		$this->expectExceptionMessage('not nullable');

		$this->planClear($relation, $owner);
	}

	public function testPassingNonBelongsToRelationThrows(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end()->end();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('posts');
		self::assertInstanceOf(HasManyRelation::class, $relation);
		$owner = RecordSnapshot::new($users, ['id' => 10]);
		$change = new ToOneRelationChange($owner, 'posts', null, RecordSnapshot::new($users), RelationLoadKnowledge::Unknown);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('must be a belongs-to relation');

		iterator_to_array((new BelongsToPersistencePlanner())->plan($relation, $change), false);
	}

	public function testPassingToManyRelationChangeThrows(): void
	{
		[$relation, $posts] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($posts, ['author_id' => 10]);
		$change = new ToManyRelationChange($owner, 'author', [], [RecordSnapshot::new($posts)], [], RelationLoadKnowledge::Unknown);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('must be a related reference');

		iterator_to_array((new BelongsToPersistencePlanner())->plan($relation, $change), false);
	}

	public function testValidateRejectsWrongCollectionAndAllowsUnloadedClear(): void
	{
		[$relation, $posts, $users] = $this->singleKeyModel(nullable: true);
		$planner = new BelongsToPersistencePlanner();

		$owner = RecordState::clean($posts->getKey(5), ['id' => 5]);
		$wrong = new ToOneRelationState($owner, 'author');
		$wrong->set(RecordState::new($posts));

		try {
			$planner->validate($relation, $wrong);
			self::fail('Expected validate() to reject target from wrong collection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$unloaded = new ToOneRelationState($owner, 'author');
		$unloaded->clear();
		$planner->validate($relation, $unloaded);

		$effects = iterator_to_array($planner->plan($relation, new ToOneRelationChange(
			RecordSnapshot::fromState($owner),
			'author',
			null,
			null,
			RelationLoadKnowledge::Unknown,
		)), false);

		self::assertCount(1, $effects);
		self::assertSame(['author_id' => null], $effects[0]->getValues());
	}

	/**
	 * @return list<RowEffect>
	 */
	private function planSet(BelongsToRelation $relation, RecordSnapshot $owner, RecordSnapshot $target): array
	{
		$change = new ToOneRelationChange($owner, $relation->getName(), null, $target, RelationLoadKnowledge::Unknown);

		return iterator_to_array((new BelongsToPersistencePlanner())->plan($relation, $change), false);
	}

	/**
	 * @return list<RowEffect>
	 */
	private function planClear(BelongsToRelation $relation, RecordSnapshot $owner): array
	{
		$baseline = RecordSnapshot::new($owner->getCollection());
		$change = new ToOneRelationChange($owner, $relation->getName(), $baseline, null, RelationLoadKnowledge::Full);

		return iterator_to_array((new BelongsToPersistencePlanner())->plan($relation, $change), false);
	}

	/**
	 * @return array{0: BelongsToRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function singleKeyModel(bool $nullable = true): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_id', 'int')->end();
		$posts->belongsTo('author', 'users')->innerKey('author_id')->outerKey('id')->nullable($nullable);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$relation = $posts->getRelation('author');
		self::assertInstanceOf(BelongsToRelation::class, $relation);

		return [$relation, $posts, $users];
	}

	/**
	 * @return array{0: BelongsToRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function customKeyModel(): array
	{
		$definitions = new Definitions();
		$accounts = $definitions->collection('accounts')
			->primaryKey('uuid')
			->field('uuid', 'string')->end();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_uuid', 'string')->end();
		$posts->belongsTo('author', 'accounts')->innerKey('author_uuid')->outerKey('uuid');
		$registry = $definitions->build();
		$accounts = $registry->getCollection('accounts');
		$posts = $registry->getCollection('posts');
		$relation = $posts->getRelation('author');
		self::assertInstanceOf(BelongsToRelation::class, $relation);

		return [$relation, $posts, $accounts];
	}

	/**
	 * @return array{0: BelongsToRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function compositeKeyModel(): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end();
		$posts = $definitions->collection('posts')
			->primaryKey('tenant_ref', 'author_ref')
			->field('tenant_ref', 'int')->end()
			->field('author_ref', 'int')->end();
		$posts
			->belongsTo('author', 'users')
			->innerKey(['tenant_ref', 'author_ref'])
			->outerKey(['tenant_id', 'user_id']);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$relation = $posts->getRelation('author');
		self::assertInstanceOf(BelongsToRelation::class, $relation);

		return [$relation, $posts, $users];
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
}
