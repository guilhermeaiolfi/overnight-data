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
use ON\Data\ORM\Persistence\CommandExecutor;
use ON\Data\ORM\Persistence\FlushExecutor;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Persistence\RowTarget;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\Persistence\HasOnePersistencePlanner;
use ON\Data\ORM\Relation\Persistence\InverseOwnershipGuard;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\Query\Condition\ComparisonCondition;
use ON\Data\Query\Condition\ExistsCondition;
use ON\Data\Schema\RelationLoadKnowledge;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class HasOnePersistencePlannerTest extends TestCase
{
	use OrmFixture;

	public function testSetTrackedTargetProducesUpdateEffectWithOwnerKeyRef(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$target = RecordSnapshot::clean($profiles->getKey(5), ['id' => 5, 'user_id' => null]);

		$effects = $this->planSet($relation, $owner, $target);

		self::assertCount(1, $effects);
		self::assertSame(RowEffectOperation::Update, $effects[0]->getOperation());
		self::assertSame($target, $effects[0]->getTarget()->getRecord());
		$ref = $effects[0]->getValues()['user_id'];
		self::assertInstanceOf(ValueRef::class, $ref);
		self::assertSame(10, $ref->resolve());
	}

	public function testSetTrackedTargetWithCustomKeyNamesWorks(): void
	{
		[$relation, $accounts, $profiles] = $this->customKeyModel();
		$owner = RecordSnapshot::clean($accounts->getKey('account-1'), ['account_uuid' => 'account-1']);
		$target = RecordSnapshot::clean($profiles->getKey(5), ['id' => 5, 'owner_uuid' => null]);

		$effects = $this->planSet($relation, $owner, $target);

		$ref = $effects[0]->getValues()['owner_uuid'];
		self::assertInstanceOf(ValueRef::class, $ref);
		self::assertSame('account-1', $ref->resolve());
	}

	public function testSetTrackedTargetWithCompositeKeysWorks(): void
	{
		[$relation, $users, $profiles] = $this->compositeKeyModel();
		$owner = RecordSnapshot::clean($users->getKey([7, 10]), ['tenant_id' => 7, 'user_id' => 10]);
		$target = RecordSnapshot::clean($profiles->getKey([1, 2]), ['tenant_ref' => null, 'user_ref' => null]);

		$effects = $this->planSet($relation, $owner, $target);

		$values = $effects[0]->getValues();
		self::assertInstanceOf(ValueRef::class, $values['tenant_ref']);
		self::assertInstanceOf(ValueRef::class, $values['user_ref']);
		self::assertSame(7, $values['tenant_ref']->resolve());
		self::assertSame(10, $values['user_ref']->resolve());
	}

	public function testSetTargetThatIsNewIsAllowedWhenOwnerKeyValuesAreAvailable(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($users, ['id' => 10]);
		$target = RecordSnapshot::new($profiles, ['id' => 5, 'label' => 'Draft']);

		$effects = $this->planSet($relation, $owner, $target);

		$ref = $effects[0]->getValues()['user_id'];
		self::assertInstanceOf(ValueRef::class, $ref);
		self::assertSame(10, $ref->resolve());
	}

	public function testMissingOwnerKeyValueProducesUnresolvedValueRef(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($users, []);
		$target = RecordSnapshot::new($profiles, ['id' => 5]);

		$effects = $this->planSet($relation, $owner, $target);

		$value = $effects[0]->getValues()['user_id'];
		self::assertInstanceOf(ValueRef::class, $value);
		self::assertSame($owner, $value->getRecord());
		self::assertSame('id', $value->getField());
		self::assertFalse($value->isResolved());
	}

	public function testNullOwnerKeyValueProducesUnresolvedValueRef(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordSnapshot::new($users, ['id' => null]);
		$target = RecordSnapshot::new($profiles, ['id' => 5]);

		$effects = $this->planSet($relation, $owner, $target);

		$value = $effects[0]->getValues()['user_id'];
		self::assertInstanceOf(ValueRef::class, $value);
		self::assertSame($owner, $value->getRecord());
		self::assertSame('id', $value->getField());
		self::assertFalse($value->isResolved());
	}

	public function testClearNullableHasOneNullsBaselineTargetOuterKeyFieldsWithGuard(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(nullable: true);
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$baseline = RecordSnapshot::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);

		$effects = $this->planClear($relation, $owner, $baseline);

		self::assertCount(1, $effects);
		self::assertSame(RowEffectOperation::Update, $effects[0]->getOperation());
		self::assertSame(['user_id' => null], $effects[0]->getValues());
		self::assertCount(1, $effects[0]->getConditions());
	}

	public function testClearNonNullableHasOneThrows(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$baseline = RecordSnapshot::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'profile'");
		$this->expectExceptionMessage("owner collection 'users'");
		$this->expectExceptionMessage('not nullable');

		$this->planClear($relation, $owner, $baseline);
	}

	public function testClearExclusiveHasOneProducesDeleteEffectWithGuard(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(exclusive: true);
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$baseline = RecordSnapshot::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);

		$effects = $this->planClear($relation, $owner, $baseline);

		self::assertCount(1, $effects);
		self::assertSame(RowEffectOperation::Delete, $effects[0]->getOperation());
		self::assertSame($baseline, $effects[0]->getTarget()->getRecord());
		self::assertCount(1, $effects[0]->getConditions());
	}

	public function testReplacementNullableNullsOldTargetBeforeSettingNewTarget(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(nullable: true);
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$oldTarget = RecordSnapshot::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);
		$newTarget = RecordSnapshot::clean($profiles->getKey(6), ['id' => 6, 'user_id' => null]);

		$effects = $this->planReplacement($relation, $owner, $oldTarget, $newTarget);

		self::assertCount(2, $effects);
		self::assertSame(RowEffectOperation::Update, $effects[0]->getOperation());
		self::assertSame($oldTarget, $effects[0]->getTarget()->getRecord());
		self::assertSame(['user_id' => null], $effects[0]->getValues());
		self::assertSame(RowEffectOperation::Update, $effects[1]->getOperation());
		self::assertSame($newTarget, $effects[1]->getTarget()->getRecord());
		self::assertCount(1, $effects[1]->getAfter());
		self::assertSame($oldTarget, $effects[1]->getAfter()[0]->getRecord());
	}

	public function testReplacementNonNullableThrows(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$oldTarget = RecordSnapshot::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);
		$newTarget = RecordSnapshot::clean($profiles->getKey(6), ['id' => 6, 'user_id' => null]);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('not nullable');

		$this->planReplacement($relation, $owner, $oldTarget, $newTarget);
	}

	public function testReplacementExclusiveDeletesOldTargetBeforeLinkingNewTarget(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(exclusive: true);
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$oldTarget = RecordSnapshot::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 10]);
		$newTarget = RecordSnapshot::clean($profiles->getKey(6), ['id' => 6, 'user_id' => null]);

		$effects = $this->planReplacement($relation, $owner, $oldTarget, $newTarget);

		self::assertCount(2, $effects);
		self::assertSame(RowEffectOperation::Delete, $effects[0]->getOperation());
		self::assertSame($oldTarget, $effects[0]->getTarget()->getRecord());
		self::assertSame(RowEffectOperation::Update, $effects[1]->getOperation());
		self::assertSame($newTarget, $effects[1]->getTarget()->getRecord());
		self::assertSame($oldTarget, $effects[1]->getAfter()[0]->getRecord());
	}

	public function testPassingBelongsToRelationThrows(): void
	{
		$registry = new Registry();
		$registry->collection('users')->primaryKey('id')->field('id', 'int')->end()->end();
		$posts = $registry->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end();
		$relation = $posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id');
		self::assertInstanceOf(BelongsToRelation::class, $relation);
		$change = new ToOneRelationChange(RecordSnapshot::new($posts, ['user_id' => null]), 'author', null, RecordSnapshot::new($posts), RelationLoadKnowledge::Full);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('must be a has-one relation');

		iterator_to_array((new HasOnePersistencePlanner())->plan($relation, $change), false);
	}

	public function testPassingToManyRelationChangeThrows(): void
	{
		[$relation, $users] = $this->singleKeyModel();
		$change = new ToManyRelationChange(RecordSnapshot::new($users, ['id' => 10]), 'profile', [], [RecordSnapshot::new($users)], [], RelationLoadKnowledge::Full);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('must be a related reference');

		iterator_to_array((new HasOnePersistencePlanner())->plan($relation, $change), false);
	}

	public function testValidateAndPlanEnforceTargetCollectionBaselineAndConflict(): void
	{
		[$relation, $users, $profiles] = $this->singleKeyModel(nullable: true);
		$planner = new HasOnePersistencePlanner();

		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$wrongTarget = new ToOneRelationState($owner, 'profile');
		$wrongTarget->set(RecordState::new($users));

		try {
			$planner->validate($relation, $wrongTarget);
			self::fail('Expected validate() to reject target from wrong collection even before baseline check.');
		} catch (StateException $exception) {
			self::assertStringContainsString('expects targets from collection', $exception->getMessage());
		}

		$unloaded = new ToOneRelationState($owner, 'profile');
		$unloaded->set(RecordState::new($profiles));

		try {
			$planner->validate($relation, $unloaded);
			self::fail('Expected validate() on unloaded existing owner to require a known baseline.');
		} catch (StateException $exception) {
			self::assertStringContainsString('requires a known baseline', $exception->getMessage());
		}

		try {
			iterator_to_array($planner->plan($relation, new ToOneRelationChange(
				RecordSnapshot::fromState($owner),
				'profile',
				null,
				RecordSnapshot::new($profiles),
				RelationLoadKnowledge::Unknown,
			)), false);
			self::fail('Expected plan() on unloaded existing owner to require a known baseline.');
		} catch (RelationPersistenceException $exception) {
			self::assertStringContainsString('requires a known baseline', $exception->getMessage());
		}

		$foreignBaseline = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => 99]);
		$conflict = ToOneRelationState::known($owner, 'profile', $foreignBaseline);
		$conflict->clear();
		$this->expectException(StateException::class);
		$this->expectExceptionMessage('no longer belongs to this owner');
		$planner->validate($relation, $conflict);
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
		$reference = ToOneRelationState::known($owner, 'profile', $oldProfile);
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
		$exRef = ToOneRelationState::known($exOwner, $exclusiveRelation->getName(), $exOld);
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
		$reference = ToOneRelationState::known($owner, $relation->getName(), $staleBaseline);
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

	public function testGuardEffectUsesDirectComparisonOrFallsBackOnNullAndUnloadedNonPkKey(): void
	{
		$registry = new Registry();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$profiles = $registry->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('owner_code', 'string')->end();
		$relation = $users->hasOne('profile', 'profiles')->innerKey('code')->outerKey('owner_code')->nullable(true);

		$target = RecordSnapshot::clean($profiles->getKey(5), ['id' => 5, 'owner_code' => 'alice']);
		$baseEffect = RowEffect::update($target, ['owner_code' => null]);

		$loadedOwner = RecordSnapshot::clean($users->getKey(10), ['id' => 10, 'code' => 'alice']);
		$loadedEffect = InverseOwnershipGuard::guardEffect($baseEffect, $relation, $loadedOwner);
		self::assertCount(1, $loadedEffect->getConditions());
		self::assertInstanceOf(ComparisonCondition::class, $loadedEffect->getConditions()[0]);
		self::assertSame([$loadedOwner], array_map(static fn (RowTarget $target): ?RecordSnapshot => $target->getRecord(), $loadedEffect->getBefore()));

		$nullOwner = RecordSnapshot::clean($users->getKey(10), ['id' => 10, 'code' => null]);
		$nullEffect = InverseOwnershipGuard::guardEffect($baseEffect, $relation, $nullOwner);
		self::assertCount(1, $nullEffect->getConditions());
		self::assertInstanceOf(ExistsCondition::class, $nullEffect->getConditions()[0]);

		$unloadedOwner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$unloadedEffect = InverseOwnershipGuard::guardEffect($baseEffect, $relation, $unloadedOwner);
		self::assertCount(1, $unloadedEffect->getConditions());
		self::assertInstanceOf(ExistsCondition::class, $unloadedEffect->getConditions()[0]);
	}

	/**
	 * @return list<RowEffect>
	 */
	private function planSet(HasOneRelation $relation, RecordSnapshot $owner, RecordSnapshot $target): array
	{
		$change = new ToOneRelationChange($owner, $relation->getName(), null, $target, RelationLoadKnowledge::Full);

		return iterator_to_array((new HasOnePersistencePlanner())->plan($relation, $change), false);
	}

	/**
	 * @return list<RowEffect>
	 */
	private function planClear(HasOneRelation $relation, RecordSnapshot $owner, RecordSnapshot $baseline): array
	{
		$change = new ToOneRelationChange($owner, $relation->getName(), $baseline, null, RelationLoadKnowledge::Full);

		return iterator_to_array((new HasOnePersistencePlanner())->plan($relation, $change), false);
	}

	/**
	 * @return list<RowEffect>
	 */
	private function planReplacement(
		HasOneRelation $relation,
		RecordSnapshot $owner,
		RecordSnapshot $oldTarget,
		RecordSnapshot $newTarget,
	): array {
		$change = new ToOneRelationChange($owner, $relation->getName(), $oldTarget, $newTarget, RelationLoadKnowledge::Full);

		return iterator_to_array((new HasOnePersistencePlanner())->plan($relation, $change), false);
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
