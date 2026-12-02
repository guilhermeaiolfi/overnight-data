<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation\Persistence;

use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Sql\SqlCommandExecutor;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\Persistence\CommandBuffer;
use ON\Data\ORM\Persistence\CommandExecutor;
use ON\Data\ORM\Persistence\FlushExecutor;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\Persistence\HasManyPersistencePlanner;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\ORM\Support\RepresentationStateObjectRegistry;

final class HasManyPersistencePlannerTest extends TestCase
{
	use OrmFixture;

	public function testAddedTrackedChildCopiesOwnerKeyIntoChildOuterKey(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => null]);

		$this->planSingleAdd($relation, $owner, $child);

		self::assertSame(10, $child->getValue('user_id'));
	}

	public function testAddedTrackedChildWithCustomKeyNamesWorks(): void
	{
		[$relation, $accounts, $posts] = $this->customKeyModel();
		$owner = RecordState::clean($accounts->getKey('account-1'), ['account_uuid' => 'account-1']);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'author_uuid' => null]);

		$this->planSingleAdd($relation, $owner, $child);

		self::assertSame('account-1', $child->getValue('author_uuid'));
	}

	public function testAddedTrackedChildWithCompositeKeysWorks(): void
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

	public function testMissingTrackedChildRepresentationThrows(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5]);
		$collection = new ToManyRelationState($owner, 'posts', $this->schemaFor($child));
		$collection->add(new stdClass());

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'posts' child item is not tracked");

		$this->plan($relation, $collection, $this->records($owner, $child), new RepresentationStateStore());
	}

	public function testTrackedChildRepresentationThatCannotResolveToRecordStateThrows(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5]);
		$item = new stdClass();
		$collection = new ToManyRelationState($owner, 'posts', $this->schemaFor($child));
		$collection->add($item);
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('id', $posts, 'id'));
		$tracked = RepresentationStateObjectRegistry::remember($item, RepresentationState::fromRecords(new RepresentationSchema($schema->getCollection()), []));

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('cannot be resolved to a record state');

		$this->plan($relation, $collection, $this->records($owner, $child), $this->representations($tracked));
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

	public function testRemovedChildOnNullableRelationSetsChildOuterKeyFieldsToNull(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => 10]);

		$this->planSingleRemove($relation, $owner, $child);

		self::assertNull($child->getValue('user_id'));
		self::assertSame(['user_id' => null], $child->getDirtyValues());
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

	public function testRemovedChildOnExclusiveRelationMarksChildRemoved(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(exclusive: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => 10]);

		$this->planSingleRemove($relation, $owner, $child);

		self::assertTrue($child->isRemoved());
		self::assertSame(10, $child->getValue('user_id'));
	}

	public function testRemovedChildThatIsNotTrackedThrows(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5]);
		$item = new stdClass();
		$collection = ToManyRelationState::full($owner, 'posts', $this->schemaFor($child), [$item]);
		$collection->remove($item);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('child item is not tracked');

		$this->plan($relation, $collection, $this->records($owner, $child), new RepresentationStateStore());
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
		$item = new stdClass();
		$collection = new ToManyRelationState($owner, 'posts', $this->schemaFor($child));
		$collection->add($item);

		$this->plan($relation, $collection, $this->records($owner, $child), $this->representations($this->tracked($item, $child)));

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

	public function testValidateRejectsInvalidCollectionUnknownAndConflict(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(nullable: true);
		$planner = new HasManyPersistencePlanner();

		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$wrongAdded = new ToManyRelationState($owner, 'posts', new RepresentationSchema($posts));
		$wrongAdded->add(RecordState::new($users));

		try {
			$planner->validate($relation, $wrongAdded);
			self::fail('Expected wrong added collection in validate() to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$wrongRemoved = new ToManyRelationState($owner, 'posts', new RepresentationSchema($posts));
		$wrongRemoved->remove(RecordState::new($users));

		try {
			$planner->validate($relation, $wrongRemoved);
			self::fail('Expected wrong removed collection in validate() to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$knownPost = RecordState::clean($posts->getKey(1), ['id' => 1, 'user_id' => 10]);
		$unknownPost = RecordState::clean($posts->getKey(2), ['id' => 2, 'user_id' => 10]);
		$full = ToManyRelationState::full($owner, 'posts', new RepresentationSchema($posts), [$knownPost]);
		$full->remove($unknownPost);

		try {
			$planner->validate($relation, $full);
			self::fail('Expected removing unknown target from fully loaded relation to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Cannot detach unknown target', $exception->getMessage());
		}

		$foreignPost = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => 99]);
		$unloaded = new ToManyRelationState($owner, 'posts', new RepresentationSchema($posts));
		$unloaded->remove($foreignPost);
		$this->expectException(StateException::class);
		$this->expectExceptionMessage('no longer belongs to this owner');
		$planner->validate($relation, $unloaded);
	}

	public function testPlanRejectsInMemoryOwnershipConflictAndUnpersistedOwnerOnPersistedChild(): void
	{
		[$relation, $users, $posts] = $this->singleKeyModel(nullable: true);

		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$foreignChild = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => 99]);

		try {
			$this->planSingleRemove($relation, $owner, $foreignChild);
			self::fail('Expected ownership conflict in plan() to throw.');
		} catch (RelationPersistenceException $exception) {
			self::assertStringContainsString('no longer belongs to this owner', $exception->getMessage());
		}

		$newOwner = RecordState::new($users, ['name' => 'Draft']);
		$persistedChild = RecordState::clean($posts->getKey(5), ['id' => 5]);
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
		$manyNullable = new ToManyRelationState($owner, $nullableRelation->getName(), new RepresentationSchema($posts));
		$manyNullable->remove($owned);
		$relations = new RelationStateStore();
		$relations->add($manyNullable);
		$flusher->flush($this->context(records: $this->records($owner, $owned), manyStates: $relations));
		self::assertNull($pdo->query('SELECT user_id FROM posts WHERE id = 1')->fetchColumn());

		// Foreign post on nullable detach fails affected-rows guard and leaves DB row intact.
		$foreign = RecordState::clean($posts->getKey(3), ['id' => 3]);
		$manyForeign = new ToManyRelationState($owner, $nullableRelation->getName(), new RepresentationSchema($posts));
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
		$exMany = new ToManyRelationState($exOwner, $exclusiveRelation->getName(), new RepresentationSchema($exPosts));
		$exMany->remove($exOwned);
		$exRelations = new RelationStateStore();
		$exRelations->add($exMany);
		$flusher->flush($this->context(records: $this->records($exOwner, $exOwned), manyStates: $exRelations));
		self::assertFalse($pdo->query('SELECT id FROM posts WHERE id = 2')->fetchColumn());

		$exForeign = RecordState::clean($exPosts->getKey(3), ['id' => 3]);
		$exForeignMany = new ToManyRelationState($exOwner, $exclusiveRelation->getName(), new RepresentationSchema($exPosts));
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
	public function testSqliteNonPkJoinedUnloadedDetachRunsExistsBeforeOwnerUpdateAndProtectsForeign(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, code TEXT)');
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, author_code TEXT)');
		$pdo->exec("INSERT INTO users VALUES (10, 'alice'), (99, 'bob')");
		$pdo->exec("INSERT INTO posts VALUES (1, 'alice'), (2, 'bob')");

		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_code', 'string')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$users->hasMany('posts', 'posts')
			->innerKey('code')
			->outerKey('author_code')
			->nullable(true);

		$flusher = new FlushExecutor(new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo))));

		// Update $owner->code concurrently in the same flush; EXISTS check must run BEFORE $owner updates.
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$owner->setValue('code', 'alice-new');
		$owned = RecordState::clean($posts->getKey(1), ['id' => 1]);
		$many = new ToManyRelationState($owner, 'posts', new RepresentationSchema($posts));
		$many->remove($owned);
		$relations = new RelationStateStore();
		$relations->add($many);

		$flusher->flush($this->context(records: $this->records($owner, $owned), manyStates: $relations));
		self::assertNull($pdo->query('SELECT author_code FROM posts WHERE id = 1')->fetchColumn());
		self::assertSame('alice-new', $pdo->query('SELECT code FROM users WHERE id = 10')->fetchColumn());

		// Foreign post fails EXISTS guard and rolls back owner update too.
		$ownerForFail = RecordState::clean($users->getKey(10), ['id' => 10]);
		$ownerForFail->setValue('code', 'should-rollback');
		$foreign = RecordState::clean($posts->getKey(2), ['id' => 2]);
		$failMany = new ToManyRelationState($ownerForFail, 'posts', new RepresentationSchema($posts));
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
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSqliteSelfTableNonPkUnloadedDetachUsesDerivedSubquery(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY, code TEXT, parent_code TEXT)');
		$pdo->exec("INSERT INTO categories VALUES (1, 'root', NULL), (2, 'child', 'root')");

		$registry = new Registry();
		$categories = $registry->collection('categories')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end()
			->field('parent_code', 'string')->end();
		$categories->hasMany('children', 'categories')
			->innerKey('code')
			->outerKey('parent_code')
			->nullable(true);

		$parent = RecordState::clean($categories->getKey(1), ['id' => 1]);
		$child = RecordState::clean($categories->getKey(2), ['id' => 2]);
		$many = new ToManyRelationState($parent, 'children', new RepresentationSchema($categories));
		$many->remove($child);
		$relations = new RelationStateStore();
		$relations->add($many);

		$flusher = new FlushExecutor(new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo))));
		$flusher->flush($this->context(records: $this->records($parent, $child), manyStates: $relations));

		self::assertNull($pdo->query('SELECT parent_code FROM categories WHERE id = 2')->fetchColumn());
	}

	private function planSingleAdd(HasManyRelation $relation, RecordState $owner, RecordState $child): CommandBuffer
	{
		$item = new stdClass();
		$collection = new ToManyRelationState($owner, $relation->getName(), $this->schemaFor($child));
		$collection->add($item);

		return $this->plan($relation, $collection, $this->records($owner, $child), $this->representations(
			$this->tracked($item, $child),
		));
	}

	private function planSingleRemove(HasManyRelation $relation, RecordState $owner, RecordState $child): void
	{
		$item = new stdClass();
		$collection = ToManyRelationState::full(
			$owner,
			$relation->getName(),
			$this->schemaFor($child),
			[$item],
		);
		$collection->remove($item);

		$this->plan($relation, $collection, $this->records($owner, $child), $this->representations(
			$this->tracked($item, $child),
		));
	}

	private function plan(
		HasManyRelation $relation,
		ToManyRelationState $collection,
		RecordStateStore $records,
		RepresentationStateStore $representations,
	): CommandBuffer {
		$commands = new CommandBuffer();
		(new HasManyPersistencePlanner())->plan(
			new PersistenceContext($this->context($representations, $records), $commands),
			$relation,
			$collection,
		);

		return $commands;
	}

	private function tracked(object $representation, RecordState $record): RepresentationState
	{
		return RepresentationStateObjectRegistry::remember(
			$representation,
			RepresentationState::fromRecords($this->schemaFor($record), ['' => $record])
		);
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
