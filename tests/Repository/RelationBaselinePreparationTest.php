<?php

declare(strict_types=1);

namespace Tests\ON\Data\Repository;

use InvalidArgumentException;
use ON\Data\Behavior\Behavior;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Relation\Persistence\BaselineRequiredPlannerInterface;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Relation\Loader\AbstractLoader;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationLoadBranch;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;
use ON\Data\Repository\RepositoryManager;
use ON\Data\Repository\WriteGraph;
use ON\Data\Support\SimpleServiceResolver;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

/**
 * Regression tests for Audit Finding (4):
 * - Relation-owned baseline preparation via BaselineRequiredPlannerInterface (ZERO HasOneRelation branches in generic code)
 * - Authoritative baseline loaded for nested updates on existing owners
 * - Rejects occupied (including scope-hidden occupants!) and unknown baselines
 * - NEVER infers an empty baseline from a restricted/scoped query
 * - Works identically for custom relation types implementing BaselineRequiredPlannerInterface
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class RelationBaselinePreparationTest extends TestCase
{
	private SqliteMemoryHarness $db;
	private Registry $registry;
	private SimpleServiceResolver $services;
	private RepositoryManager $repository;

	protected function setUp(): void
	{
		$this->db = SqliteMemoryHarness::create();
		$this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$this->db->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, bio TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1)');
		$this->db->exec('CREATE TABLE custom_badges (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, label TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1)');

		$this->services = new SimpleServiceResolver();
		$definitions = new Definitions();
		$definitions->collection('users')->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true)->end()
			->relation('badge', CustomInverseOneRelation::class)
				->collection('custom_badges')
				->innerKey('id')
				->outerKey('user_id')
				->nullable(true)
				->end();

		$definitions->collection('profiles')->policy(AllowAllPolicy::class)
			->use(ActiveOnlyProfileBehavior::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('bio', 'string')->end()
			->field('active', 'int')->default(1)->end();

		$definitions->collection('custom_badges')->policy(AllowAllPolicy::class)
			->use(ActiveOnlyProfileBehavior::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('label', 'string')->end()
			->field('active', 'int')->default(1)->end();

		$this->registry = $definitions->build($this->services);
		$this->repository = RepositoryManager::fromRuntime($this->registry, $this->db->database, $this->services);
	}

	public function testRepositoryUpdateCreatesHasOneWhenAuthoritativelyEmptyEvenWhenTargetCollectionIsScoped(): void
	{
		$this->db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");

		// Even though `profiles` has ActiveOnlyProfileBehavior (which restricts scoped queries),
		// RepositoryManager loads an authoritative baseline, proves user 1 has no profile, and succeeds!
		$this->repository->update('users', 1, ['profile' => ['bio' => 'Mathematician']]);

		$pdo = $this->db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);
		self::assertSame('Mathematician', $pdo->query('SELECT bio FROM profiles WHERE user_id = 1')->fetchColumn());
	}

	public function testRepositoryUpdateRejectsHasOneOccupiedByVisibleOrScopeHiddenRow(): void
	{
		$this->db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
		// User 1 has an ACTIVE (visible) profile; User 2 has an INACTIVE (hidden by ActiveOnlyProfileBehavior!) profile!
		$this->db->exec("INSERT INTO profiles (user_id, bio, active) VALUES (1, 'Visible', 1), (2, 'Hidden', 0)");

		// Visible occupant rejected.
		try {
			$this->repository->update('users', 1, ['profile' => ['bio' => 'Duplicate']]);
			self::fail('Expected occupied HasOne relation to be rejected.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("Relation 'profile' already has a related record.", $error->getMessage());
		}

		// Scope-hidden occupant MUST ALSO be rejected via authoritative baseline!
		try {
			$this->repository->update('users', 2, ['profile' => ['bio' => 'SneakDuplicate']]);
			self::fail('Expected scope-hidden HasOne occupant to be rejected.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("Relation 'profile' already has a related record.", $error->getMessage());
		}

		$pdo = $this->db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);
		self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM profiles')->fetchColumn());
	}

	public function testWriteGraphNeverInfersEmptyBaselineFromRestrictedQuery(): void
	{
		$this->db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		// Hidden profile row exists in DB (active = 0), so a scoped query returns profile = null!
		$this->db->exec("INSERT INTO profiles (user_id, bio, active) VALUES (1, 'Hidden', 0)");

		$users = $this->registry->getCollection('users');
		$profiles = $this->registry->getCollection('profiles');
		self::assertInstanceOf(CollectionInterface::class, $users);
		self::assertInstanceOf(CollectionInterface::class, $profiles);

		$restrictedScopes = ScopeSet::empty()->with(
			$profiles,
			new Scope('active', static fn (FieldSourceInterface $s) => x()->eq($s->field('active'), 1)),
		);
		$restrictedRuntime = $this->db->database->withScopes($restrictedScopes);

		// Case 1: Caller loads writable representation through restricted query without passing an unscoped baselineRuntime.
		$session = $this->db->database->session();
		$query = $restrictedRuntime->query($users);
		$query->relation('profile')->select('id');
		$rootRep = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertIsObject($rootRep);
		self::assertNull($rootRep->profile); // Null ONLY because the active=1 scope hid the existing row!
		$rootRecord = $session->getRepresentations()->get($rootRep)?->getSingleRecord();
		self::assertNotNull($rootRecord);

		$gate = new PolicyGate(new PolicyResolver($this->services));
		$graphNoBaseline = new WriteGraph($session, $gate, authorize: false);
		$context = new OperationContext($users, Action::Update, key: $users->getKey(1), data: ['profile' => ['bio' => 'Forbidden']]);

		try {
			$graphNoBaseline->stageIntoExisting($rootRep, $rootRecord, $context);
			self::fail('WriteGraph must NEVER infer an empty baseline from a restricted query.');
		} catch (StateException $error) {
			self::assertStringContainsString('requires a known baseline', $error->getMessage());
		}

		// Case 2: Even if a caller passes a RESTRICTED runtime as baselineRuntime, WriteGraph still refuses to infer empty!
		$graphRestrictedBaseline = new WriteGraph($session, $gate, authorize: false, baselineRuntime: $restrictedRuntime);

		try {
			$graphRestrictedBaseline->stageIntoExisting($rootRep, $rootRecord, $context);
			self::fail('RelationBaselinePreparer must NEVER infer empty from a restricted runtime.');
		} catch (StateException $error) {
			self::assertStringContainsString('requires a known baseline', $error->getMessage());
		}

		// Case 3: With an unrestricted baselineRuntime, WriteGraph discovers the hidden row and rejects as occupied!
		$graphUnrestricted = new WriteGraph($session, $gate, authorize: false, baselineRuntime: $this->db->database->withScopes(ScopeSet::empty()));

		try {
			$graphUnrestricted->stageIntoExisting($rootRep, $rootRecord, $context);
			self::fail('Authoritative baseline must detect the scope-hidden occupant.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("Relation 'profile' already has a related record.", $error->getMessage());
		}
	}

	public function testCustomInverseOneRelationUsesBaselineCapabilityWithoutHasOneBranching(): void
	{
		$this->db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
		// User 2 already has a hidden custom badge (active = 0).
		$this->db->exec("INSERT INTO custom_badges (user_id, label, active) VALUES (2, 'HiddenBadge', 0)");

		// User 1 has no badge -> succeeds through custom relation's BaselineRequiredPlannerInterface!
		$this->repository->update('users', 1, ['badge' => ['label' => 'Pioneer']]);

		$pdo = $this->db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);
		self::assertSame('Pioneer', $pdo->query('SELECT label FROM custom_badges WHERE user_id = 1')->fetchColumn());

		// User 1 is now occupied -> rejected by custom planner!
		try {
			$this->repository->update('users', 1, ['badge' => ['label' => 'Second']]);
			self::fail('Expected occupied custom inverse-to-one relation to be rejected.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("Relation 'badge' already has a related record.", $error->getMessage());
		}

		// User 2 has a scope-hidden occupant -> detected via authoritative baseline and rejected!
		try {
			$this->repository->update('users', 2, ['badge' => ['label' => 'Duplicate']]);
			self::fail('Expected scope-hidden custom relation occupant to be rejected.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("Relation 'badge' already has a related record.", $error->getMessage());
		}
	}

	public function testUnrestrictedWritableQueryAllowsStageIntoExistingWithoutBaselineRuntime(): void
	{
		$this->db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");

		$users = $this->registry->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);

		// Unrestricted query yields RelationLoadKnowledge::Full on empty HasOne -> no baselineRuntime needed!
		$session = $this->db->database->session();
		$query = $this->db->database->query($users);
		$query->relation('profile')->select('id');
		$rootRep = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertIsObject($rootRep);
		$rootRecord = $session->getRepresentations()->get($rootRep)?->getSingleRecord();
		self::assertNotNull($rootRecord);

		$gate = new PolicyGate(new PolicyResolver($this->services));
		$graph = new WriteGraph($session, $gate, authorize: false);
		$context = new OperationContext($users, Action::Update, key: $users->getKey(1), data: ['profile' => ['bio' => 'Fresh']]);
		$graph->stageIntoExisting($rootRep, $rootRecord, $context);
		$session->flush();

		$pdo = $this->db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);
		self::assertSame('Fresh', $pdo->query('SELECT bio FROM profiles WHERE user_id = 1')->fetchColumn());
	}
}

final class ActiveOnlyProfileBehavior extends Behavior
{
	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('active', static fn (FieldSourceInterface $s) => x()->eq($s->field('active'), 1));
	}
}

final class CustomInverseOneRelation extends AbstractRelation
{
	protected static function defaultLoader(): ?string
	{
		return CustomInverseOneLoader::class;
	}

	protected static function defaultPersistencePlanner(): ?string
	{
		return CustomInverseOnePersistencePlanner::class;
	}

	public function validate(DefinitionBuildContext $context): void
	{
		$this->validateRequiredTargetAndKeys($context);
		parent::validate($context);
	}
}

final class CustomInverseOneLoader extends AbstractLoader
{
	public function getDefaultLoadStrategy(): LoadStrategy
	{
		return LoadStrategy::SEPARATE_QUERY;
	}

	public function load(RelationLoadBranch $branch, LoadRuntime $runtime): void
	{
		$this->configureSeparateQuery($branch, $runtime, function (RelationLoadBranch $branch, LoadRuntime $runtime): void {
			$this->applySeparateQueryOptions($branch);
			$this->executeSeparateByReferences(
				$branch,
				$runtime,
				$branch->getRelationRef()->getDefinition()->getKeyPairing(),
			);
		});
	}
}

final class CustomInverseOnePersistencePlanner implements BaselineRequiredPlannerInterface
{
	public function requiresBaselineForExistingOwner(RelationInterface $relation): bool
	{
		return true;
	}

	public function assertBaselineAllowsCreate(RelationInterface $relation, ?RelationStateInterface $state): void
	{
		if ($state instanceof ToOneRelationState && ($state->getBaselineTarget() !== null || $state->getTarget() !== null)) {
			throw new InvalidArgumentException(sprintf("Relation '%s' already has a related record.", $relation->getName()));
		}

		if (! $state instanceof ToOneRelationState || ! $state->isBaselineKnown()) {
			throw new StateException(sprintf("Relation '%s' requires a known baseline.", $relation->getName()));
		}
	}

	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
		if ($state instanceof ToOneRelationState && $state->hasChanges() && ! $state->getOwner()->isNew() && ! $state->isBaselineKnown()) {
			throw new StateException(sprintf("Relation '%s' requires a known baseline.", $relation->getName()));
		}
	}

	public function plan(RelationInterface $relation, RelationChange $change): iterable
	{
		if (! $change instanceof ToOneRelationChange) {
			return;
		}
		$target = $change->getTarget();
		if ($target === null) {
			return;
		}

		$owner = $change->getOwner();
		$values = [];
		foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $childField]) {
			$values[$childField] = $owner->getValueRef($ownerField);
		}

		yield RowEffect::update($target, $values);
	}
}
