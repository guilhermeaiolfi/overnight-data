<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation\Persistence;

use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Sql\SqlCommandExecutor;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\Persistence\CommandExecutor;
use ON\Data\ORM\Persistence\FlushExecutor;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\Persistence\HasManyPersistencePlanner;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\Schema\RelationLoadKnowledge;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class HasManyPersistencePlannerTest extends TestCase
{
	use OrmFixture;

	public function testAddedTrackedChildProducesForeignKeyUpdateEffect(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$child = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'user_id' => null]);

		$effects = $this->planSingleAdd($relation, $owner, $child);

		self::assertCount(1, $effects);
		self::assertSame(RowEffectOperation::Update, $effects[0]->getOperation());
		self::assertSame($child, $effects[0]->getTarget()->getRecord());
		$ref = $effects[0]->getValues()['user_id'];
		self::assertInstanceOf(ValueRef::class, $ref);
		self::assertSame(10, $ref->resolve());
	}

	public function testAddedTrackedChildWithCustomKeyNamesWorks(): void
	{
		[$relation, $accounts, $posts] = $this->customKeyModel();
		$owner = RecordSnapshot::clean($accounts->getKey('account-1'), ['account_uuid' => 'account-1']);
		$child = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'author_uuid' => null]);

		$effects = $this->planSingleAdd($relation, $owner, $child);

		$ref = $effects[0]->getValues()['author_uuid'];
		self::assertInstanceOf(ValueRef::class, $ref);
		self::assertSame('account-1', $ref->resolve());
	}

	public function testAddedTrackedChildWithCompositeKeysWorks(): void
	{
		[$relation, $users, $posts] = $this->compositeKeyModel();
		$owner = RecordSnapshot::clean($users->getKey([7, 10]), ['tenant_id' => 7, 'user_id' => 10]);
		$child = RecordSnapshot::clean($posts->getKey([1, 2]), ['tenant_ref' => null, 'user_ref' => null]);

		$effects = $this->planSingleAdd($relation, $owner, $child);

		$values = $effects[0]->getValues();
		self::assertInstanceOf(ValueRef::class, $values['tenant_ref']);
		self::assertInstanceOf(ValueRef::class, $values['user_ref']);
		self::assertSame(7, $values['tenant_ref']->resolve());
		self::assertSame(10, $values['user_ref']->resolve());
	}

	public function testAddedChildThatIsNewIsAllowedWhenOwnerKeysAreAvailable(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($users, ['id' => 10]);
		$child = RecordSnapshot::new($posts, ['title' => 'Draft']);

		$effects = $this->planSingleAdd($relation, $owner, $child);

		self::assertSame($child, $effects[0]->getTarget()->getRecord());
		$ref = $effects[0]->getValues()['user_id'];
		self::assertInstanceOf(ValueRef::class, $ref);
		self::assertSame(10, $ref->resolve());
	}

	public function testMissingOwnerKeyValueProducesUnresolvedValueRef(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($users, []);
		$child = RecordSnapshot::new($posts, ['title' => 'Draft']);

		$effects = $this->planSingleAdd($relation, $owner, $child);

		$value = $effects[0]->getValues()['user_id'];
		self::assertInstanceOf(ValueRef::class, $value);
		self::assertSame($owner, $value->getRecord());
		self::assertSame('id', $value->getField());
		self::assertFalse($value->isResolved());
	}

	public function testNullOwnerKeyValueProducesUnresolvedValueRef(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($users, ['id' => null]);
		$child = RecordSnapshot::new($posts, ['title' => 'Draft']);

		$effects = $this->planSingleAdd($relation, $owner, $child);

		$value = $effects[0]->getValues()['user_id'];
		self::assertInstanceOf(ValueRef::class, $value);
		self::assertSame($owner, $value->getRecord());
		self::assertSame('id', $value->getField());
		self::assertFalse($value->isResolved());
	}

	public function testRemovedChildOnNullableRelationSetsChildOuterKeyFieldsToNullWithGuard(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(nullable: true);
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$child = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'user_id' => 10]);

		$effects = $this->planSingleRemove($relation, $owner, $child);

		self::assertCount(1, $effects);
		self::assertSame(RowEffectOperation::Update, $effects[0]->getOperation());
		self::assertSame(['user_id' => null], $effects[0]->getValues());
		self::assertCount(1, $effects[0]->getConditions());
	}

	public function testRemovedChildOnNullableCompositeRelationSetsAllChildOuterKeysToNull(): void
	{
		[$relation, $users, $posts] = $this->compositeKeyModel(nullable: true);
		$owner = RecordSnapshot::clean($users->getKey([7, 10]), ['tenant_id' => 7, 'user_id' => 10]);
		$child = RecordSnapshot::clean($posts->getKey([7, 10]), ['tenant_ref' => 7, 'user_ref' => 10]);

		$effects = $this->planSingleRemove($relation, $owner, $child);

		self::assertSame(['tenant_ref' => null, 'user_ref' => null], $effects[0]->getValues());
		self::assertCount(2, $effects[0]->getConditions());
	}

	public function testRemovedChildOnNonNullableRelationThrows(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$child = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'user_id' => 10]);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'posts'");
		$this->expectExceptionMessage("owner collection 'users'");
		$this->expectExceptionMessage('not nullable');

		$this->planSingleRemove($relation, $owner, $child);
	}

	public function testRemovedChildOnExclusiveRelationProducesDeleteEffectWithGuard(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(exclusive: true);
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$child = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'user_id' => 10]);

		$effects = $this->planSingleRemove($relation, $owner, $child);

		self::assertCount(1, $effects);
		self::assertSame(RowEffectOperation::Delete, $effects[0]->getOperation());
		self::assertSame($child, $effects[0]->getTarget()->getRecord());
		self::assertCount(1, $effects[0]->getConditions());
	}

	public function testPassingNonHasManyRelationThrows(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->end();
		$posts = $definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end();
		$posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id');
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$relation = $posts->getRelation('author');
		self::assertInstanceOf(BelongsToRelation::class, $relation);
		$change = new ToManyRelationChange(RecordSnapshot::new($posts, ['user_id' => 10]), 'author', [], [], [], RelationLoadKnowledge::Unknown);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('must be a has-many relation');

		iterator_to_array((new HasManyPersistencePlanner())->plan($relation, $change), false);
	}

	public function testPassingToOneRelationChangeThrows(): void
	{
		[$relation, $users] = $this->singleKeyModel();
		$change = new ToOneRelationChange(RecordSnapshot::new($users, ['id' => 10]), 'posts', null, null, RelationLoadKnowledge::Unknown);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('must be a related collection');

		iterator_to_array((new HasManyPersistencePlanner())->plan($relation, $change), false);
	}

	public function testValidateRejectsInvalidCollectionUnknownAndConflict(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(nullable: true);
		$planner = new HasManyPersistencePlanner();

		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$wrongAdded = new ToManyRelationState($owner, 'posts');
		$wrongAdded->add(RecordState::new($users));

		try {
			$planner->validate($relation, $wrongAdded);
			self::fail('Expected wrong added collection in validate() to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$wrongRemoved = new ToManyRelationState($owner, 'posts');
		$wrongRemoved->remove(RecordState::new($users));

		try {
			$planner->validate($relation, $wrongRemoved);
			self::fail('Expected wrong removed collection in validate() to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$knownPost = RecordState::clean($posts->getKey(1), ['id' => 1, 'user_id' => 10]);
		$unknownPost = RecordState::clean($posts->getKey(2), ['id' => 2, 'user_id' => 10]);
		$full = ToManyRelationState::full($owner, 'posts', [$knownPost]);
		$full->remove($unknownPost);

		try {
			$planner->validate($relation, $full);
			self::fail('Expected removing unknown target from fully loaded relation to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Cannot detach unknown target', $exception->getMessage());
		}

		$foreignPost = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => 99]);
		$unloaded = new ToManyRelationState($owner, 'posts');
		$unloaded->remove($foreignPost);
		$this->expectException(StateException::class);
		$this->expectExceptionMessage('no longer belongs to this owner');
		$planner->validate($relation, $unloaded);
	}

	public function testPlanRejectsInMemoryOwnershipConflictAndUnpersistedOwnerOnPersistedChild(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(nullable: true);

		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$foreignChild = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'user_id' => 99]);

		try {
			$this->planSingleRemove($relation, $owner, $foreignChild);
			self::fail('Expected ownership conflict in plan() to throw.');
		} catch (RelationPersistenceException $exception) {
			self::assertStringContainsString('no longer belongs to this owner', $exception->getMessage());
		}

		$newOwner = RecordSnapshot::new($users, ['name' => 'Draft']);
		$persistedChild = RecordSnapshot::clean($posts->getKey(5), ['id' => 5]);
		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('without a persisted owner identity');
		$this->planSingleRemove($relation, $newOwner, $persistedChild);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSqlitePkJoinedUnloadedDetachGuardsOwnershipAndRollsBackOnMismatch(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER)');
		$pdo->exec("INSERT INTO users VALUES (10, 'Alice'), (99, 'Bob')");
		$pdo->exec("INSERT INTO posts VALUES (1, 'Owned Null', 10), (2, 'Owned Excl', 10), (3, 'Foreign', 99)");

		[$nullableRelation, $users, $posts] = $this->singleKeyModel(nullable: true);
		$flusher = new FlushExecutor(new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo))));

		// Nullable detach of owned post clears user_id in DB.
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$owned = RecordState::clean($posts->getKey(1), ['id' => 1]);
		$manyNullable = new ToManyRelationState($owner, $nullableRelation->getName());
		$manyNullable->remove($owned);
		$relations = new RelationStateStore();
		$relations->add($manyNullable);
		$flusher->flush($this->context(records: $this->records($owner, $owned), manyStates: $relations));
		self::assertNull($pdo->query('SELECT user_id FROM posts WHERE id = 1')->fetchColumn());

		// Foreign post on nullable detach fails affected-rows guard and leaves DB row intact.
		$foreign = RecordState::clean($posts->getKey(3), ['id' => 3]);
		$manyForeign = new ToManyRelationState($owner, $nullableRelation->getName());
		$manyForeign->remove($foreign);
		$foreignRelations = new RelationStateStore();
		$foreignRelations->add($manyForeign);

		try {
			$flusher->flush($this->context(records: $this->records($owner, $foreign), manyStates: $foreignRelations));
			self::fail('Expected UnexpectedAffectedRowsException when detaching foreign child.');
		} catch (UnexpectedAffectedRowsException) {
		}

		self::assertSame(99, (int) $pdo->query('SELECT user_id FROM posts WHERE id = 3')->fetchColumn());
		self::assertTrue($manyForeign->hasChanges());

		// Exclusive detach deletes owned post only when DB ownership matches.
		[$exclusiveRelation, $exUsers, $exPosts] = $this->singleKeyModel(exclusive: true);
		$exOwner = RecordState::clean($exUsers->getKey(10), ['id' => 10]);
		$exOwned = RecordState::clean($exPosts->getKey(2), ['id' => 2]);
		$exMany = new ToManyRelationState($exOwner, $exclusiveRelation->getName());
		$exMany->remove($exOwned);
		$exRelations = new RelationStateStore();
		$exRelations->add($exMany);
		$flusher->flush($this->context(records: $this->records($exOwner, $exOwned), manyStates: $exRelations));
		self::assertFalse($pdo->query('SELECT id FROM posts WHERE id = 2')->fetchColumn());

		$exForeign = RecordState::clean($exPosts->getKey(3), ['id' => 3]);
		$exForeignMany = new ToManyRelationState($exOwner, $exclusiveRelation->getName());
		$exForeignMany->remove($exForeign);
		$exForeignRelations = new RelationStateStore();
		$exForeignRelations->add($exForeignMany);

		try {
			$flusher->flush($this->context(records: $this->records($exOwner, $exForeign), manyStates: $exForeignRelations));
			self::fail('Expected UnexpectedAffectedRowsException when deleting foreign child.');
		} catch (UnexpectedAffectedRowsException) {
		}

		self::assertSame(99, (int) $pdo->query('SELECT user_id FROM posts WHERE id = 3')->fetchColumn());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSqliteNonPkDetachChecksCurrentOwnershipBeforeUpdatingOwner(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, code TEXT)');
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, author_code TEXT)');
		$pdo->exec("INSERT INTO users VALUES (10, 'alice'), (99, 'bob')");
		$pdo->exec("INSERT INTO posts VALUES (1, 'alice'), (2, 'bob')");

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_code', 'string')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$users->hasMany('posts', 'posts')
			->innerKey('code')
			->outerKey('author_code')
			->nullable(true);
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');

		$flusher = new FlushExecutor(new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo))));

		// Update $owner->code concurrently in the same flush; EXISTS check must run BEFORE $owner updates.
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$owner->setValue('code', 'alice-new');
		$owned = RecordState::clean($posts->getKey(1), ['id' => 1]);
		$many = new ToManyRelationState($owner, 'posts');
		$many->remove($owned);
		$relations = new RelationStateStore();
		$relations->add($many);

		$flusher->flush($this->context(records: $this->records($owner, $owned), manyStates: $relations));
		self::assertNull($pdo->query('SELECT author_code FROM posts WHERE id = 1')->fetchColumn());
		self::assertSame('alice-new', $pdo->query('SELECT code FROM users WHERE id = 10')->fetchColumn());

		// A stale owner snapshot matches the foreign post, but the database owner does not.
		$ownerForFail = RecordState::clean($users->getKey(10), ['id' => 10, 'code' => 'bob']);
		$ownerForFail->setValue('code', 'should-rollback');
		$foreign = RecordState::clean($posts->getKey(2), ['id' => 2]);
		$failMany = new ToManyRelationState($ownerForFail, 'posts');
		$failMany->remove($foreign);
		$failRelations = new RelationStateStore();
		$failRelations->add($failMany);

		try {
			$flusher->flush($this->context(records: $this->records($ownerForFail, $foreign), manyStates: $failRelations));
			self::fail('Expected UnexpectedAffectedRowsException on foreign non-PK child.');
		} catch (UnexpectedAffectedRowsException) {
		}

		self::assertSame('bob', $pdo->query('SELECT author_code FROM posts WHERE id = 2')->fetchColumn());
		self::assertSame('alice-new', $pdo->query('SELECT code FROM users WHERE id = 10')->fetchColumn());
		self::assertTrue($failMany->hasChanges());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSqliteSelfTableNonPkUnloadedDetachUsesDerivedSubquery(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY, code TEXT, parent_code TEXT)');
		$pdo->exec("INSERT INTO categories VALUES (1, 'root', NULL), (2, 'child', 'root')");

		$definitions = new Definitions();
		$categories = $definitions->collection('categories')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end()
			->field('parent_code', 'string')->end();
		$categories->hasMany('children', 'categories')
			->innerKey('code')
			->outerKey('parent_code')
			->nullable(true);
		$registry = $definitions->build();
		$categories = $registry->getCollection('categories');

		$parent = RecordState::clean($categories->getKey(1), ['id' => 1]);
		$child = RecordState::clean($categories->getKey(2), ['id' => 2]);
		$many = new ToManyRelationState($parent, 'children');
		$many->remove($child);
		$relations = new RelationStateStore();
		$relations->add($many);

		$flusher = new FlushExecutor(new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo))));
		$flusher->flush($this->context(records: $this->records($parent, $child), manyStates: $relations));

		self::assertNull($pdo->query('SELECT parent_code FROM categories WHERE id = 2')->fetchColumn());
	}

	/**
	 * @return list<RowEffect>
	 */
	private function planSingleAdd(HasManyRelation $relation, RecordSnapshot $owner, RecordSnapshot $child): array
	{
		$change = new ToManyRelationChange($owner, $relation->getName(), [], [$child], [], RelationLoadKnowledge::Partial);

		return iterator_to_array((new HasManyPersistencePlanner())->plan($relation, $change), false);
	}

	/**
	 * @return list<RowEffect>
	 */
	private function planSingleRemove(HasManyRelation $relation, RecordSnapshot $owner, RecordSnapshot $child): array
	{
		$change = new ToManyRelationChange($owner, $relation->getName(), [$child], [], [$child], RelationLoadKnowledge::Full);

		return iterator_to_array((new HasManyPersistencePlanner())->plan($relation, $change), false);
	}

	/**
	 * @return array{0: HasManyRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function singleKeyModel(bool $nullable = false, bool $exclusive = false): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('user_id')
			->nullable($nullable)
			->exclusive($exclusive);
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('posts');
		self::assertInstanceOf(HasManyRelation::class, $relation);

		return [$relation, $users, $posts];
	}

	/**
	 * @return array{0: HasManyRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function customKeyModel(): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_uuid', 'string')->end();
		$accounts = $definitions->collection('accounts')
			->primaryKey('account_uuid')
			->field('account_uuid', 'string')->end();
		$accounts->hasMany('posts', 'posts')->innerKey('account_uuid')->outerKey('author_uuid');
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$accounts = $registry->getCollection('accounts');
		$relation = $accounts->getRelation('posts');
		self::assertInstanceOf(HasManyRelation::class, $relation);

		return [$relation, $accounts, $posts];
	}

	/**
	 * @return array{0: HasManyRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function compositeKeyModel(bool $nullable = false): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('tenant_ref', 'user_ref')
			->field('tenant_ref', 'int')->end()
			->field('user_ref', 'int')->end();
		$users = $definitions->collection('users')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end();
		$users
			->hasMany('posts', 'posts')
			->innerKey(['tenant_id', 'user_id'])
			->outerKey(['tenant_ref', 'user_ref'])
			->nullable($nullable);
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('posts');
		self::assertInstanceOf(HasManyRelation::class, $relation);

		return [$relation, $users, $posts];
	}
}
