<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation\Persistence;

use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Sql\SqlCommandExecutor;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasOneRelation;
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
use ON\Data\ORM\Relation\Persistence\HasOnePersistencePlanner;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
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

final class HasOnePersistencePlannerTest extends TestCase
{
	use OrmFixture;

	public function testSetTrackedTargetCopiesOwnerKeyIntoTargetOuterKey(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => null]);

		$this->planSet($relation, $owner, $target);

		self::assertSame(10, $target->getValue('user_id'));
	}

	public function testSetTrackedTargetWithCustomKeyNamesWorks(): void
	{
		[$relation, $accounts, $profiles] = $this->customKeyModel();
		$owner = RecordState::clean($accounts->getKey('account-1'), ['account_uuid' => 'account-1']);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'owner_uuid' => null]);

		$this->planSet($relation, $owner, $target);

		self::assertSame('account-1', $target->getValue('owner_uuid'));
	}

	public function testSetTrackedTargetWithCompositeKeysWorks(): void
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

	public function testMissingTrackedCurrentTargetThrows(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5]);
		$reference = ToOneRelationState::known($owner, 'profile', $this->schemaFor($target));
		$reference->set(new stdClass());

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'profile' target item is not tracked");

		$this->plan($relation, $reference, $this->records($owner, $target), new RepresentationStateStore());
	}

	public function testTrackedCurrentTargetThatCannotResolveToRecordStateThrows(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5]);
		$item = new stdClass();
		$reference = ToOneRelationState::known($owner, 'profile', $this->schemaFor($target));
		$reference->set($item);
		$schema = new RepresentationSchema($profiles);
		$schema->addField(new RepresentationFieldSchema('id', $profiles, 'id'));
		$tracked = RepresentationStateObjectRegistry::remember($item, RepresentationState::fromRecords(new RepresentationSchema($schema->getCollection()), []));

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('cannot be resolved to a record state');

		$this->plan($relation, $reference, $this->records($owner, $target), $this->representations($tracked));
	}

	public function testClearNullableHasOneNullsBaselineTargetOuterKeyFields(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$baseline = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);

		$this->planClear($relation, $owner, $baseline);

		self::assertNull($baseline->getValue('user_id'));
		self::assertSame(['user_id' => null], $baseline->getDirtyValues());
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

	public function testReplacementNullableNullsOldTargetAndSetsNewTargetOuterKey(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$oldTarget = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);
		$newTarget = RecordState::clean($profiles->getKey(6), ['id' => 6, 'user_id' => null]);

		$this->planReplacement($relation, $owner, $oldTarget, $newTarget);

		self::assertNull($oldTarget->getValue('user_id'));
		self::assertSame(10, $newTarget->getValue('user_id'));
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

	public function testReplacementExclusiveMarksOldTargetRemovedAndSetsNewTargetOuterKey(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(exclusive: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$oldTarget = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);
		$newTarget = RecordState::clean($profiles->getKey(6), ['id' => 6, 'user_id' => null]);

		$this->planReplacement($relation, $owner, $oldTarget, $newTarget);

		self::assertTrue($oldTarget->isRemoved());
		self::assertSame(10, $oldTarget->getValue('user_id'));
		self::assertSame(10, $newTarget->getValue('user_id'));
	}

	public function testPassingBelongsToRelationThrows(): void
	{
		$registry = new Registry();
		$registry->collection('users')->primaryKey('id')->field('id', 'int')->end()->end();
		$posts = $registry->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end();
		$relation = $posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id');
		self::assertInstanceOf(BelongsToRelation::class, $relation);
		$reference = new ToOneRelationState(RecordState::new($posts, ['user_id' => null]), 'author', new RepresentationSchema($posts));
		$reference->set(new stdClass());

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
		[$relation, $users] = $this->singleKeyModel();
		$collection = new ToManyRelationState(RecordState::new($users, ['id' => 10]), 'profile', new RepresentationSchema($users));
		$collection->add(new stdClass());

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
		$targetObject = $reference->getTarget();
		self::assertNotNull($targetObject);

		$this->plan($relation, $reference, $this->records($owner, $target), $this->representations($this->tracked($targetObject, $target)));

		self::assertTrue($reference->hasChanges());
	}

	public function testPlannerDoesNotAddCommandsToCommandBuffer(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => null]);

		$commands = $this->planSet($relation, $owner, $target);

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

	public function testValidateTargetValidateStateAndUnloadedPlanGuards(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(nullable: true);
		$planner = new HasOnePersistencePlanner();

		try {
			$planner->validateTarget($relation, RecordState::new($users));
			self::fail('Expected wrong target collection to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$unloaded = new ToOneRelationState($owner, 'profile', new RepresentationSchema($profiles));
		$unloaded->set(RecordState::new($profiles));

		try {
			$planner->validateState($relation, $unloaded);
			self::fail('Expected validateState() on unloaded existing owner to require a known baseline.');
		} catch (StateException $exception) {
			self::assertStringContainsString('requires a known baseline', $exception->getMessage());
		}

		try {
			$planner->plan(new PersistenceContext($this->context(), new CommandBuffer()), $relation, $unloaded);
			self::fail('Expected plan() on unloaded existing owner to require a known baseline.');
		} catch (RelationPersistenceException $exception) {
			self::assertStringContainsString('requires a known baseline', $exception->getMessage());
		}

		$wrongTarget = ToOneRelationState::known($owner, 'profile', new RepresentationSchema($profiles));
		$wrongTarget->set(RecordState::new($users));

		try {
			$planner->validateState($relation, $wrongTarget);
			self::fail('Expected validateState() to reject target from wrong collection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$foreignBaseline = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 99]);
		$conflict = ToOneRelationState::known($owner, 'profile', new RepresentationSchema($profiles), $foreignBaseline);
		$conflict->clear();
		$this->expectException(StateException::class);
		$this->expectExceptionMessage('no longer belongs to this owner');
		$planner->validateState($relation, $conflict);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSqliteReplacementOrdersUnlinkBeforeLinkUnderUniqueForeignKey(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$pdo->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, label TEXT, user_id INTEGER UNIQUE)');
		$pdo->exec("INSERT INTO users VALUES (10, 'Alice')");
		$pdo->exec("INSERT INTO profiles VALUES (1, 'First', 10), (2, 'Second', NULL), (3, 'Third', NULL)");

		[$nullableRelation, $users, $profiles] = $this->singleKeyModel(nullable: true);
		$flusher = new FlushExecutor(new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo))));

		// Nullable replacement: register $newProfile BEFORE $oldProfile in RecordStateStore to prove ordering edge works.
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$oldProfile = RecordState::clean($profiles->getKey(1), ['id' => 1, 'label' => 'First', 'user_id' => 10]);
		$newProfile = RecordState::clean($profiles->getKey(2), ['id' => 2, 'label' => 'Second', 'user_id' => null]);
		$reference = ToOneRelationState::known($owner, 'profile', new RepresentationSchema($profiles), $oldProfile);
		$reference->set($newProfile);
		$relations = new RelationStateStore();
		$relations->add($reference);

		$flusher->flush($this->context(records: $this->records($owner, $newProfile, $oldProfile), oneStates: $relations));

		self::assertNull($pdo->query('SELECT user_id FROM profiles WHERE id = 1')->fetchColumn());
		self::assertSame(10, (int) $pdo->query('SELECT user_id FROM profiles WHERE id = 2')->fetchColumn());

		// Exclusive replacement: deletes profile #2 BEFORE linking profile #3.
		[$exclusiveRelation, $exUsers, $exProfiles] = $this->singleKeyModel(exclusive: true);
		$exOwner = RecordState::clean($exUsers->getKey(10), ['id' => 10]);
		$exOld = RecordState::clean($exProfiles->getKey(2), ['id' => 2, 'label' => 'Second', 'user_id' => 10]);
		$exNew = RecordState::clean($exProfiles->getKey(3), ['id' => 3, 'label' => 'Third', 'user_id' => null]);
		$exRef = ToOneRelationState::known($exOwner, $exclusiveRelation->getName(), new RepresentationSchema($exProfiles), $exOld);
		$exRef->set($exNew);
		$exRelations = new RelationStateStore();
		$exRelations->add($exRef);

		$flusher->flush($this->context(records: $this->records($exOwner, $exNew, $exOld), oneStates: $exRelations));

		self::assertFalse($pdo->query('SELECT id FROM profiles WHERE id = 2')->fetchColumn());
		self::assertSame(10, (int) $pdo->query('SELECT user_id FROM profiles WHERE id = 3')->fetchColumn());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSqliteHasOneUnlinkOwnershipGuardProtectsConcurrentlyMovedProfile(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$pdo->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, label TEXT, user_id INTEGER)');
		$pdo->exec("INSERT INTO users VALUES (10, 'Alice'), (99, 'Bob')");
		// Simulate profile 5 having been moved to user 99 in the database after baseline was known as user 10.
		$pdo->exec("INSERT INTO profiles VALUES (5, 'Moved', 99)");

		[$relation, $users, $profiles] = $this->singleKeyModel(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$staleBaseline = RecordState::clean($profiles->getKey(5), ['id' => 5]);
		$reference = ToOneRelationState::known($owner, $relation->getName(), new RepresentationSchema($profiles), $staleBaseline);
		$reference->clear();
		$relations = new RelationStateStore();
		$relations->add($reference);

		$flusher = new FlushExecutor(new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo))));

		try {
			$flusher->flush($this->context(records: $this->records($owner, $staleBaseline), oneStates: $relations));
			self::fail('Expected UnexpectedAffectedRowsException when HasOne baseline moved concurrently.');
		} catch (UnexpectedAffectedRowsException) {
		}

		self::assertSame(99, (int) $pdo->query('SELECT user_id FROM profiles WHERE id = 5')->fetchColumn());
	}

	private function planSet(HasOneRelation $relation, RecordState $owner, RecordState $target): CommandBuffer
	{
		$reference = $this->changedReference($relation, $owner, $target);
		$targetObject = $reference->getTarget();
		self::assertNotNull($targetObject);

		return $this->plan($relation, $reference, $this->records($owner, $target), $this->representations(
			$this->tracked($targetObject, $target),
		));
	}

	private function planClear(HasOneRelation $relation, RecordState $owner, RecordState $baseline): void
	{
		$baselineObject = new stdClass();
		$reference = new ToOneRelationState($owner, $relation->getName(), $this->schemaFor($baseline), $baselineObject);
		$reference->clear();

		$this->plan($relation, $reference, $this->records($owner, $baseline), $this->representations(
			$this->tracked($baselineObject, $baseline),
		));
	}

	private function planReplacement(
		HasOneRelation $relation,
		RecordState $owner,
		RecordState $oldTarget,
		RecordState $newTarget,
	): void {
		$oldObject = new stdClass();
		$newObject = new stdClass();
		$reference = new ToOneRelationState($owner, $relation->getName(), $this->schemaFor($newTarget), $oldObject);
		$reference->set($newObject);

		$this->plan($relation, $reference, $this->records($owner, $oldTarget, $newTarget), $this->representations(
			$this->tracked($oldObject, $oldTarget),
			$this->tracked($newObject, $newTarget),
		));
	}

	private function changedReference(HasOneRelation $relation, RecordState $owner, RecordState $target): ToOneRelationState
	{
		$targetObject = new stdClass();
		$reference = ToOneRelationState::known($owner, $relation->getName(), $this->schemaFor($target));
		$reference->set($targetObject);

		return $reference;
	}

	private function plan(
		HasOneRelation $relation,
		ToOneRelationState $reference,
		RecordStateStore $records,
		RepresentationStateStore $representations,
	): CommandBuffer {
		$commands = new CommandBuffer();
		(new HasOnePersistencePlanner())->plan(
			new PersistenceContext($this->context($representations, $records), $commands),
			$relation,
			$reference,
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
