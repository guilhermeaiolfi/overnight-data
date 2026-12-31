<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\RelationHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationUnlink;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Record\RelationCoverage;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use UnexpectedValueException;

#[RequiresPhpExtension('pdo_sqlite')]
final class TransactionalHasOneTest extends TestCase
{
	#[TestWith(['set'])]
	#[TestWith(['replace'])]
	#[TestWith(['clear'])]
	public function testPlannedMutationsIdentifyTheDisplacedProfile(string $action): void
	{
		[$database, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$session = new Session($database, $registry);
		$owner = $session->load($users, ['id' => 10]);
		$session->loadRelation($users->getRelation('profile'), [10]);
		$profile = $session->relation($owner, 'profile');
		match ($action) {
			'set' => $profile->set(2),
			'replace' => $profile->replace([2]),
			'clear' => $profile->clear(),
		};
		$planned = [];
		$session->forCollection('users')->on(RelationHook::Planned, static function (RelationMutationInterface $mutation) use (&$planned): void {
			$planned[] = [$mutation::class, $mutation->getTargets()[0]->getKey()->getValue()];
		});
		$inverse = [];
		$session->forCollection('profiles')->on(PlanHook::Plan, static function (ChangeSet $change) use (&$inverse): void {
			if ($change->origin === Origin::Inferred) {
				$inverse[] = [$change->getRelations()[0]::class, $change->getRecord()->getKey()->getValue()];
			}
		});

		self::assertTrue($session->flush());
		$expected = [[RelationUnlink::class, 1]];
		if ($action !== 'clear') {
			$expected[] = [RelationLink::class, 2];
		}
		self::assertSame($expected, $planned);
		self::assertSame($expected, $inverse);
	}

	public function testNativeNavigationReportsLoadedAndEmptySlices(): void
	{
		[$database, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('profile');
		$session = new Session($database, $registry);
		$owner = $session->load($users, ['id' => 10]);
		$empty = $session->load($users, ['id' => 20]);

		self::assertSame(['members' => [], 'coverage' => RelationCoverage::Unknown], $session->navigate($relation, $owner));

		$members = $session->loadRelation($relation, [10]);
		self::assertCount(1, $members);
		self::assertSame(['members' => $members, 'coverage' => RelationCoverage::Full], $session->navigate($relation, $owner));

		self::assertSame([], $session->loadRelation($relation, [20]));
		self::assertSame(['members' => [], 'coverage' => RelationCoverage::Full], $session->navigate($relation, $empty));
	}

	public function testSetWritesGeneratedOwnerAndTargetKeys(): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$owner = $session->create([], $registry->getCollection('users'));
		$profile = $session->create([], $registry->getCollection('profiles'));
		$session->relation($owner, 'profile')->set($profile);

		self::assertTrue($session->flush());
		self::assertSame(
			['id' => $profile->getKey()->getValue(), 'user_id' => $owner->getKey()->getValue()],
			$database->fetchOne('SELECT id, user_id FROM profiles WHERE id = 3'),
		);
		$relation = $registry->getCollection('users')->getRelation('profile');
		self::assertSame(
			['members' => [$profile->getInternalRecord()], 'coverage' => RelationCoverage::Full],
			$session->navigate($relation, $owner->getInternalRecord()),
		);
	}

	public function testSetUnlinksBeforeTheReplacementInsertUnderUniqueForeignKey(): void
	{
		[$database, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('profile');
		$session = new Session($database, $registry);
		$owner = $session->load($users, ['id' => 10]);
		$session->loadRelation($relation, [10]);
		$replacement = $session->create([], $registry->getCollection('profiles'));

		$session->relation($owner, 'profile')->set($replacement);
		self::assertTrue($session->flush());
		self::assertSame([['id' => 1, 'user_id' => null], ['id' => 2, 'user_id' => null], ['id' => 3, 'user_id' => 10]], $this->rows($database));
		self::assertSame(
			['members' => [$replacement->getInternalRecord()], 'coverage' => RelationCoverage::Full],
			$session->navigate($relation, $owner),
		);
	}

	public function testSetAndClearAConfirmedEmptyBaseline(): void
	{
		[$database, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('profile');
		$session = new Session($database, $registry);
		$owner = $session->load($users, ['id' => 20]);
		$session->loadRelation($relation, [20]);
		$handle = $session->relation($owner, 'profile');

		$handle->clear();
		self::assertTrue($session->flush());
		$handle->set(2);
		self::assertTrue($session->flush());
		self::assertSame([['id' => 1, 'user_id' => 10], ['id' => 2, 'user_id' => 20]], $this->rows($database));

		$handle->clear();
		self::assertTrue($session->flush());
		self::assertSame([['id' => 1, 'user_id' => 10], ['id' => 2, 'user_id' => null]], $this->rows($database));
		self::assertSame(['members' => [], 'coverage' => RelationCoverage::Full], $session->navigate($relation, $owner));
	}

	public function testExclusiveReplaceAndClearDeleteTargetsWithRequiredForeignKeys(): void
	{
		[$database, $registry] = $this->fixture(nullable: false, exclusive: true);
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('profile');
		$session = new Session($database, $registry);
		$owner = $session->identify($users, 10);
		$session->loadRelation($relation, [10]);
		$replacement = $session->create(['id' => 2], $registry->getCollection('profiles'));
		$handle = $session->relation($owner, 'profile');

		$handle->replace([$replacement]);
		self::assertTrue($session->flush());
		self::assertSame([['id' => 2, 'user_id' => 10]], $this->rows($database));
		$handle->clear();
		self::assertTrue($session->flush());
		self::assertSame([], $this->rows($database));
	}

	public function testExclusiveReplacementCanReuseTheDeletedTargetsPrimaryKey(): void
	{
		[$database, $registry] = $this->fixture(nullable: false, exclusive: true);
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('profile');
		$session = new Session($database, $registry);
		$owner = $session->load($users, ['id' => 10]);
		[$previous] = $session->loadRelation($relation, [10]);
		$replacement = $session->create(['id' => 1], $registry->getCollection('profiles'));

		$session->relation($owner, 'profile')->set($replacement);
		self::assertTrue($session->flush());
		self::assertTrue($session->recordStore->isDeleted($previous));
		self::assertNotSame($previous, $replacement->getInternalRecord());
		self::assertSame([['id' => 1, 'user_id' => 10]], $this->rows($database));
		self::assertSame([$replacement->getInternalRecord()], $session->navigate($relation, $owner)['members']);
	}

	public function testInsertCannotTakeTheIdentityOfAnAlreadyIdentifiedRecord(): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$profiles = $registry->getCollection('profiles');
		$session->identify($profiles, 3);
		$replacement = $session->create(['id' => 3], $profiles);

		try {
			$session->flush();
			self::fail('Expected an identity collision with the record already identified by the session.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString('Identity collision', $failure->getMessage());
		}
		self::assertFalse($replacement->hasKey());
		self::assertSame([['id' => 1, 'user_id' => 10], ['id' => 2, 'user_id' => null]], $this->rows($database));
	}

	public function testInsertCannotReuseAUniqueKeyStillOccupiedAfterAnUpdate(): void
	{
		// Leave uniqueness to the transaction store so SQLite does not reject the insert first.
		[$database, $registry] = $this->fixture(uniqueInStorage: false);
		$session = new Session($database, $registry);
		$profiles = $registry->getCollection('profiles');
		$session->load($profiles, ['id' => 1, 'user' => 10]);
		$session->update(['id' => 1, 'label' => 'Updated'], $profiles);
		$session->create(['user' => 10], $profiles);

		try {
			$session->flush();
			self::fail('Expected the existing record to keep occupying the unique foreign key.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString('Identity collision', $failure->getMessage());
		}
		self::assertSame(['id' => 1, 'user_id' => 10, 'label' => null], $database->fetchOne('SELECT * FROM profiles WHERE user_id = 10'));
		self::assertSame([['id' => 1, 'user_id' => 10], ['id' => 2, 'user_id' => null]], $this->rows($database));
	}

	public function testNonNullableNonExclusiveClearIsRejected(): void
	{
		[$database, $registry] = $this->fixture(nullable: false);
		$users = $registry->getCollection('users');
		$session = new Session($database, $registry);
		$session->loadRelation($users->getRelation('profile'), [10]);
		$session->relation($session->identify($users, 10), 'profile')->clear();

		try {
			$session->flush();
			self::fail('Expected the required foreign key to prevent clearing the relation.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString('the relation is not nullable', $failure->getMessage());
		}
		self::assertSame([['id' => 1, 'user_id' => 10]], $this->rows($database));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testExistingOwnerWithoutFullBaselineIsRejected(bool $clear): void
	{
		[$database, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$session = new Session($database, $registry);
		$owner = $session->load($users, ['id' => 10]);
		$session->load($registry->getCollection('profiles'), ['id' => 1, 'user' => 10]);
		self::assertSame(RelationCoverage::Partial, $session->navigate($users->getRelation('profile'), $owner)['coverage']);

		$handle = $session->relation($owner, 'profile');
		if ($clear) {
			$handle->clear();
		} else {
			$handle->set(2);
		}

		try {
			$session->flush();
			self::fail('Expected the existing owner to require a known baseline.');
		} catch (RelationPersistenceException $failure) {
			self::assertStringContainsString('requires a known baseline', $failure->getMessage());
		}
		self::assertSame([['id' => 1, 'user_id' => 10], ['id' => 2, 'user_id' => null]], $this->rows($database));
	}

	public function testSetCannotAppropriateATargetByIdentityAndCanRetryWhenItIsReleased(): void
	{
		[$database, $registry] = $this->fixture();
		$database->sql('UPDATE profiles SET user_id = 20 WHERE id = 2');
		$users = $registry->getCollection('users');
		$session = new Session($database, $registry);
		$session->loadRelation($users->getRelation('profile'), [10]);
		$session->relation($session->identify($users, 10), 'profile')->set(2);

		try {
			$session->flush();
			self::fail('Expected the guarded link to reject a target owned by someone else.');
		} catch (UnexpectedValueException $failure) {
			self::assertStringContainsString('ExpectedAffectedRows (exactly): got 0', $failure->getMessage());
		}
		self::assertSame([['id' => 1, 'user_id' => 10], ['id' => 2, 'user_id' => 20]], $this->rows($database));

		$database->sql('UPDATE profiles SET user_id = NULL WHERE id = 2');
		self::assertTrue($session->flush());
		self::assertSame([['id' => 1, 'user_id' => null], ['id' => 2, 'user_id' => 10]], $this->rows($database));
	}

	public function testClearDoesNotModifyAConcurrentlyReassignedTarget(): void
	{
		[$database, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$session = new Session($database, $registry);
		$session->loadRelation($users->getRelation('profile'), [10]);
		$session->relation($session->identify($users, 10), 'profile')->clear();
		$database->sql('UPDATE profiles SET user_id = 20 WHERE id = 1');

		try {
			$session->flush();
			self::fail('Expected the guarded unlink to reject a moved target.');
		} catch (UnexpectedValueException $failure) {
			self::assertStringContainsString('ExpectedAffectedRows (exactly): got 0', $failure->getMessage());
		}
		self::assertSame([['id' => 1, 'user_id' => 20], ['id' => 2, 'user_id' => null]], $this->rows($database));
	}

	public function testCompositeForeignKeyRejectsATargetSharingOnlyOneOwnerKey(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('tenant', 'id');
		$users->field('tenant', 'int')->column('tenant_id');
		$users->field('id', 'int');
		$users->hasOne('profile', 'profiles')->innerKey(['tenant', 'id'])->outerKey(['tenantRef', 'user'])->nullable(true);
		$profiles = $definitions->collection('profiles')->primaryKey('id');
		$profiles->field('id', 'int');
		$profiles->field('tenantRef', 'int')->column('tenant_ref')->nullable(true);
		$profiles->field('user', 'int')->column('user_id')->nullable(true);
		$profiles->unique(['tenantRef', 'user']);
		$registry = $definitions->build();

		$database = Database::sqliteMemory();
		$database->sql('PRAGMA foreign_keys = ON');
		$database->sql('CREATE TABLE users (tenant_id INTEGER, id INTEGER, PRIMARY KEY (tenant_id, id))');
		$database->sql('CREATE TABLE profiles (id INTEGER PRIMARY KEY, tenant_ref INTEGER, user_id INTEGER, UNIQUE (tenant_ref, user_id), FOREIGN KEY (tenant_ref, user_id) REFERENCES users (tenant_id, id))');
		$database->sql('INSERT INTO users VALUES (1, 10), (1, 20)');
		$database->sql('INSERT INTO profiles VALUES (1, 1, 20)');
		$session = new Session($database, $registry);
		$users = $registry->getCollection('users');
		$session->loadRelation($users->getRelation('profile'), [1, 10]);
		$session->relation($session->identify($users, ['tenant' => 1, 'id' => 10]), 'profile')->set(1);

		try {
			$session->flush();
			self::fail('Expected all columns of the composite foreign key to match the owner.');
		} catch (UnexpectedValueException $failure) {
			self::assertStringContainsString('ExpectedAffectedRows (exactly): got 0', $failure->getMessage());
		}
		self::assertSame(['tenant_ref' => 1, 'user_id' => 20], $database->fetchOne('SELECT tenant_ref, user_id FROM profiles WHERE id = 1'));
	}

	public function testRollbackKeepsTheBaselineAndRetriesAGeneratedReplacement(): void
	{
		[$database, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('profile');
		$session = new Session($database, $registry);
		$owner = $session->load($users, ['id' => 10]);
		$previous = $session->loadRelation($relation, [10]);
		$replacement = $session->create([], $registry->getCollection('profiles'));
		$session->relation($owner, 'profile')->set($replacement);
		$veto = new RuntimeException('Commit vetoed');
		$attempts = 0;
		$session->on(ReportHook::BeforeCommit, function () use ($database, $veto, &$attempts): void {
			self::assertSame([['id' => 1, 'user_id' => null], ['id' => 2, 'user_id' => null], ['id' => 3, 'user_id' => 10]], $this->rows($database));
			if (++$attempts === 1) {
				throw $veto;
			}
		});

		try {
			$session->flush();
			self::fail('Expected the commit veto.');
		} catch (RuntimeException $failure) {
			self::assertSame($veto, $failure);
		}
		self::assertFalse($replacement->hasKey());
		self::assertSame([['id' => 1, 'user_id' => 10], ['id' => 2, 'user_id' => null]], $this->rows($database));
		self::assertSame(['members' => $previous, 'coverage' => RelationCoverage::Full], $session->navigate($relation, $owner));

		self::assertTrue($session->flush());
		self::assertSame(3, $replacement->getKey()->getValue());
		self::assertTrue($session->flush());
		self::assertSame(2, $attempts);
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testWritableProjectionReplacesTheTarget(bool $separate): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$profiles = $registry->getCollection('profiles');
		$replacement = $session->query($profiles)->to(stdClass::class)->writable($session)->fetchOne(2);
		$query = $session->query($registry->getCollection('users'));
		$query->select($query->field('id'));
		$profile = $query->relation('profile');
		if ($separate) {
			$profile->separate();
		}
		$profile->select('id');
		$owner = $query->to(stdClass::class)->writable($session)->fetchOne(10);
		self::assertInstanceOf(stdClass::class, $owner);
		self::assertSame(1, $owner->profile->id);
		$owner->profile = $replacement;

		self::assertTrue($session->flush());
		self::assertTrue($session->getLastReconciliation()->isComplete());
		self::assertSame([['id' => 1, 'user_id' => null], ['id' => 2, 'user_id' => 10]], $this->rows($database));
	}

	public function testJoinedProjectionProvidesAFullEmptySliceForTheLoadedOwnerOnly(): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('profile');
		$query = $session->query($users);
		$query->select($query->field('id'));
		$query->relation('profile')->select('id');
		$owner = $query->to(stdClass::class)->writable($session)->fetchOne(20);
		self::assertInstanceOf(stdClass::class, $owner);
		self::assertNull($owner->profile);
		$loaded = $session->load($users, ['id' => 20]);
		$other = $session->load($users, ['id' => 30]);
		self::assertSame(['members' => [], 'coverage' => RelationCoverage::Full], $session->navigate($relation, $loaded));
		self::assertSame(['members' => [], 'coverage' => RelationCoverage::Unknown], $session->navigate($relation, $other));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testScopeThatHidesTheJoinedTargetCannotAuthorizeAClearOrReplacement(bool $clear): void
	{
		[$database, $registry] = $this->fixture();
		$users = $registry->getCollection('users');
		$profiles = $registry->getCollection('profiles');
		$scope = new Scope('visible_profiles', static fn ($source) => $source->field('id')->gt(1));
		$scopeContext = ScopeContext::fromSet((new ScopeSet())->with($profiles, $scope));
		$session = new Session($database, $registry, scopeContext: $scopeContext);
		$query = $session->query($users);
		$query->select($query->field('id'));
		$query->relation('profile')->select('id');
		$owner = $query->to(stdClass::class)->writable($session)->fetchOne(10);
		self::assertInstanceOf(stdClass::class, $owner);
		self::assertNull($owner->profile);
		$loaded = $session->load($users, ['id' => 10]);
		self::assertSame(
			['members' => [], 'coverage' => RelationCoverage::Partial],
			$session->navigate($users->getRelation('profile'), $loaded),
		);
		$handle = $session->relation($owner, 'profile');
		if ($clear) {
			$handle->clear();
		} else {
			$handle->replace([2]);
		}

		try {
			$session->flush();
			self::fail('Expected a scoped query to leave the physical relation baseline incomplete.');
		} catch (RelationPersistenceException $failure) {
			self::assertStringContainsString('requires a known baseline', $failure->getMessage());
		}
		self::assertSame([['id' => 1, 'user_id' => 10], ['id' => 2, 'user_id' => null]], $this->rows($database));
	}

	/** @return list<array<string, mixed>> */
	private function rows(Database $database): array
	{
		return $database->fetchAll('SELECT id, user_id FROM profiles ORDER BY id');
	}

	/** @return array{Database, Registry} */
	private function fixture(bool $nullable = true, bool $exclusive = false, bool $uniqueInStorage = true): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user')
			->nullable($nullable)->exclusive($exclusive);
		$profiles = $definitions->collection('profiles')->primaryKey('id');
		$profiles->field('id', 'int');
		$profiles->field('user', 'int')->column('user_id')->nullable($nullable);
		$profiles->field('label', 'string')->nullable(true);
		$profiles->unique('user');
		$profiles->belongsTo('account', 'users')->innerKey('user')->outerKey('id')->nullable($nullable);

		$database = Database::sqliteMemory();
		$database->sql('PRAGMA foreign_keys = ON');
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY)');
		$required = $nullable ? '' : ' NOT NULL';
		$unique = $uniqueInStorage ? ' UNIQUE' : '';
		$database->sql("CREATE TABLE profiles (id INTEGER PRIMARY KEY, user_id INTEGER{$required}{$unique} REFERENCES users(id), label TEXT)");
		$database->sql('INSERT INTO users VALUES (10), (20), (30)');
		$database->sql('INSERT INTO profiles (id, user_id) VALUES (1, 10)' . ($nullable ? ', (2, NULL)' : ''));

		return [$database, $definitions->build()];
	}
}
