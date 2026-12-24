<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use InvalidArgumentException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PHPUnit\Framework\TestCase;
use stdClass;

final class RelationBaselinePreparationTest extends TestCase
{
	private Database $db;
	private Registry $registry;
	private SimpleServiceResolver $services;

	protected function setUp(): void
	{
		$this->db = Database::sqliteMemory();
		$this->db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$this->db->sql('CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL, bio TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1)');

		$this->services = new SimpleServiceResolver();
		$definitions = new Definitions();
		$definitions->collection('users')->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true)->exclusive(true)->end();

		$definitions->collection('profiles')->policy(ActiveOnlyProfilePolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('bio', 'string')->end()
			->field('active', 'int')->default(1)->end();


		$this->registry = $definitions->build($this->services);
	}

	public function testScopedSessionRejectsReplacementEvenWhenVisibleSliceIsEmpty(): void
	{
		$this->db->sql("INSERT INTO users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
		$this->db->sql("INSERT INTO profiles (user_id, bio, active) VALUES (2, 'Hidden', 0)");
		$users = $this->registry->getCollection('users');
		$profiles = $this->registry->getCollection('profiles');

		foreach ([1, 2] as $id) {
			$session = DataRuntime::fromDatabase($this->db)->withServices($this->services)->forUser(null)->session($this->registry);
			self::assertSame([], $session->loadRelation($users->getRelation('profile'), [$id]));
			$replacement = $session->create(['bio' => 'New'], $profiles);
			$session->relation($session->identify($users, $id), 'profile')->set($replacement);

			try {
				$session->flush();
				self::fail('A scoped slice cannot authorize replacing the relation.');
			} catch (RelationPersistenceException $error) {
				self::assertStringContainsString("Relation 'users.profile' requires a known baseline", $error->getMessage());
			}
		}

		self::assertSame([['user_id' => 2, 'bio' => 'Hidden']], $this->db->fetchAll('SELECT user_id, bio FROM profiles'));
	}

	public function testNestedDtoCannotReplaceAnOccupiedProfileWithoutKnownBaseline(): void
	{
		$this->db->sql("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$this->db->sql("INSERT INTO profiles (user_id, bio) VALUES (1, 'Old')");
		$users = $this->registry->getCollection('users');
		$session = DataRuntime::fromDatabase($this->db)->session($this->registry);
		$query = $session->query($users);
		$query->relation('profile')->select('bio');
		$dto = (object) ['id' => 1, 'profile' => (object) ['bio' => 'New']];
		$session->update($dto, $query->projection());

		try {
			$session->flush();
			self::fail('The relation requires a known baseline.');
		} catch (RelationPersistenceException $error) {
			self::assertStringContainsString("Relation 'users.profile' requires a known baseline", $error->getMessage());
		}
		self::assertSame([['bio' => 'Old']], $this->db->fetchAll('SELECT bio FROM profiles'));
	}

	public function testOnlyExplicitReplacementCanDisplaceAnExistingProfile(): void
	{
		$this->db->sql("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$this->db->sql("INSERT INTO profiles (id, user_id, bio) VALUES (1, 1, 'Old')");
		$users = $this->registry->getCollection('users');
		$profiles = $this->registry->getCollection('profiles');
		$runtime = DataRuntime::fromDatabase($this->db);
		$session = $runtime->session($this->registry);
		$query = $runtime->query($users);
		$query->relation('profile')->select('id', 'bio');
		$owner = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertIsObject($owner);
		$replacement = (object) ['bio' => 'New'];
		$schema = new RepresentationSchema($profiles);
		$schema->addField(new RepresentationFieldSchema('bio', $profiles, 'bio'));
		$creation = $session->create($replacement, $schema);
		$session->relation($owner, 'profile')->set($creation);
		$session->flush();

		self::assertNull($runtime->query($profiles)->fetchOne(1));
		self::assertSame(['New'], array_column($runtime->query($profiles)->fetchAll(), 'bio'));
	}

	public function testAnAssignedNestedIdNeverUpdatesAnAlreadyTrackedChild(): void
	{
		$this->db->sql("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$this->db->sql("INSERT INTO profiles (id, user_id, bio) VALUES (1, 1, 'Old')");
		$session = DataRuntime::fromDatabase($this->db)->session($this->registry);
		$session->identify($this->registry->getCollection('profiles'), 1);

		try {
			$session->update(['profile' => ['id' => 1, 'bio' => 'New']], $this->registry->getCollection('users'))->identity(['id' => 1]);
			self::fail('The nested array must require an explicit write.');
		} catch (InvalidArgumentException $error) {
			self::assertSame("Nested array update of relation 'users.profile' requires an explicit relation or child write.", $error->getMessage());
		}
		self::assertTrue($session->flush());
		self::assertSame([['bio' => 'Old']], $this->db->fetchAll('SELECT bio FROM profiles'));

	}

	public function testSessionNeverInfersEmptyBaselineFromRestrictedQuery(): void
	{
		$this->db->sql("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		// Hidden profile row exists in DB (active = 0), so a scoped query returns profile = null!
		$this->db->sql("INSERT INTO profiles (user_id, bio, active) VALUES (1, 'Hidden', 0)");

		$users = $this->registry->getCollection('users');
		$profiles = $this->registry->getCollection('profiles');
		self::assertInstanceOf(CollectionInterface::class, $users);
		self::assertInstanceOf(CollectionInterface::class, $profiles);

		$restrictedScopes = ScopeSet::empty()->with(
			$profiles,
			new Scope('active', static fn (FieldSourceInterface $s) => x()->eq($s->field('active'), 1)),
		);
		$restrictedRuntime = DataRuntime::fromDatabase($this->db)->withScopes($restrictedScopes);

		// Case 1: Caller loads writable representation through restricted query .
		$session = DataRuntime::fromDatabase($this->db)->session($this->registry);
		$query = $restrictedRuntime->query($users);
		$query->relation('profile')->select('id');
		$rootRep = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertIsObject($rootRep);
		self::assertNull($rootRep->profile); // Null ONLY because the active=1 scope hid the existing row!

		$replacement = $session->create(['bio' => 'Forbidden'], $profiles);
		$session->relation($rootRep, 'profile')->set($replacement);

		try {
			$session->flush();
			self::fail('A filtered projection cannot establish a complete relation baseline.');
		} catch (RelationPersistenceException $error) {
			self::assertStringContainsString("Relation 'users.profile' requires a known baseline", $error->getMessage());
		}
		self::assertSame([['bio' => 'Hidden']], $this->db->fetchAll('SELECT bio FROM profiles'));
	}

	public function testUnrestrictedWritableQueryAllowsStageIntoExisting(): void
	{
		$this->db->sql("INSERT INTO users (id, name) VALUES (1, 'Ada')");

		$users = $this->registry->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);

		// Unrestricted query yields RelationLoadKnowledge::Full on empty HasOne!
		$session = DataRuntime::fromDatabase($this->db)->session($this->registry);
		$query = DataRuntime::fromDatabase($this->db)->query($users);
		$query->relation('profile')->select('id');
		$rootRep = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertIsObject($rootRep);

		$replacement = $session->create(['bio' => 'Fresh'], $this->registry->getCollection('profiles'));
		$session->relation($rootRep, 'profile')->set($replacement);
		self::assertTrue($session->flush());

		self::assertSame('Fresh', $this->db->fetchOne('SELECT bio FROM profiles WHERE user_id = 1')['bio'] ?? null);
	}
}

final class ActiveOnlyProfilePolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		return true;
	}

	public function scope(mixed $user, ScopeContext $scope): Scope
	{
		return new Scope('active', static fn (FieldSourceInterface $s) => x()->eq($s->field('active'), 1));
	}
}
