<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeProviderInterface;
use ON\Data\ORM\Execution\AffectedRecord;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\FieldRef;
use ON\Data\ORM\Write\PendingBulkWrite;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Relation\KeyEncoder;
use ON\Data\Query\Result\ConfirmedComputation;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\Computed;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\Exception\ImmutableValueException;
use ON\Database\Database;
use ON\Database\Query\Condition\ComparisonCondition;
use ON\Database\Query\Condition\ExistsCondition;
use ON\Database\Query\Condition\InCondition;
use ON\Database\Query\Condition\LogicalCondition;
use ON\Database\Query\Condition\LogicalOperator;
use ON\Database\Query\Condition\NotCondition;
use ON\Database\Query\Condition\RawCondition;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\LiteralExpr;
use ON\Database\Query\Expression\RawExpr;
use ON\Database\Query\Tag\TagSet;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class ValueOwnershipTest extends TestCase
{
	// ── Boundary 1: Record / RecordStore / SharedState ──────────────────────

	public function testRecordAndStoreDetachExternalArrayReferences(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');
		$store = new RecordStore();

		$slug = 'alpha';
		$tag = 'v1';
		$payload = ['tags' => [&$tag]];
		$record = $store->ingest($items, [
			'id' => 1,
			'code' => &$slug,
			'payload' => &$payload,
		]);

		$slug = 'mutated';
		$tag = 'mutated-tag';
		$payload['tags'][] = 'injected';

		self::assertSame('alpha', $record->get('code'));
		self::assertSame(['tags' => ['v1']], $record->get('payload'));
		self::assertSame([$record], $store->query($items)->where('code', 'alpha')->getAll());
		self::assertSame([], $store->query($items)->where('code', 'mutated')->getAll());
	}

	public function testRecordRejectsMutableObjectsWithFieldQualifiedException(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');
		$store = new RecordStore();

		foreach ([new DateTime('2026-01-01T00:00:00Z'), (object) ['x' => 1]] as $mutable) {
			try {
				$store->ingest($items, ['id' => 1, 'payload' => $mutable]);
				self::fail('Expected mutable object to be rejected on Record::ingest().');
			} catch (ImmutableValueException $error) {
				self::assertStringContainsString("items.payload", $error->getMessage());
			}
		}
	}

	public function testSharedStateEncapsulationAndAtomicRollback(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');
		$store = new RecordStore();

		$record = $store->ingest($items, ['id' => 1, 'code' => 'a', 'payload' => ['step' => 1]]);
		$fields = $record->getFields();
		$fields['payload']['step'] = 999;
		self::assertSame(['step' => 1], $record->get('payload'));

		try {
			$store->atomic(static function () use ($store, $items, $record): void {
				$store->ingest($items, ['id' => 1, 'code' => 'b', 'payload' => ['step' => 2]]);
				self::assertSame(['step' => 2], $record->get('payload'));

				throw new RuntimeException('abort');
			});
			self::fail('Expected atomic operation to throw.');
		} catch (RuntimeException) {
		}

		self::assertSame('a', $record->get('code'));
		self::assertSame(['step' => 1], $record->get('payload'));
		self::assertSame([$record], $store->query($items)->where('code', 'a')->getAll());
	}

	public function testPartialCompositePrimaryKeyMismatchInWithKeyThrowsLogicException(): void
	{
		$definitions = new Definitions();
		$memberships = $definitions->collection('memberships')->primaryKey('tenantId', 'userId');
		$memberships->field('tenantId', 'int');
		$memberships->field('userId', 'int');
		$registry = $definitions->build();
		$collection = $registry->getCollection('memberships');

		$record = new Record($collection);
		$record->confirmValues(['tenantId' => 1]);

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage("different 'tenantId'");
		$record->confirmKey($collection->getKey(['tenantId' => 2, 'userId' => 10]));
	}

	public function testPerFieldIsolationBudgetAllowsMultipleLargeFields(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');
		$store = new RecordStore();

		$largeA = range(1, 3000);
		$largeB = range(1, 3000);
		$record = $store->ingest($items, ['id' => 1, 'payload' => $largeA, 'extra' => $largeB]);

		$fields = $record->getFields();
		self::assertCount(3000, $fields['payload']);
		self::assertCount(3000, $fields['extra']);
	}

	public function testStructuralNoOpIngestPreservesSharedStateInstance(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');

		$record = new Record($items);
		$record->confirmValues([
			'id' => 1,
			'at' => new DateTimeImmutable('2026-06-01T10:00:00Z'),
			'payload' => ['k' => [1, 2]],
			'price' => new OwnershipMoney(500, 'BRL'),
		]);
		$before = $record->getSharedState();

		$tag = 2;
		$candidate = $record->prepareValues([
			'at' => new DateTimeImmutable('2026-06-01T10:00:00Z'),
			'payload' => ['k' => [1, &$tag]],
			'price' => new OwnershipMoney(500, 'BRL'),
		]);
		$tag = 99;

		self::assertSame($before, $candidate);
		self::assertSame(['k' => [1, 2]], $record->get('payload'));
	}

	public function testLockedStoreReattachmentUsesStrictValueComparison(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');
		$store = new RecordStore();
		$store->ingest($items, [
			'id' => 1,
			'at' => new DateTimeImmutable('2026-06-01T10:00:00', new DateTimeZone('UTC')),
			'price' => new OwnershipMoney(500, 'BRL'),
			'payload' => ['n' => 1],
		]);

		$store->lock();

		try {
			$matched = $store->ingest($items, [
				'id' => 1,
				'at' => new DateTimeImmutable('2026-06-01T10:00:00', new DateTimeZone('UTC')),
				'price' => new OwnershipMoney(500, 'BRL'),
				'payload' => ['n' => 1],
			]);
			self::assertSame(1, $matched->getKey()->getValue());

			try {
				$store->ingest($items, ['id' => 1, 'payload' => ['n' => '1']]);
				self::fail('Expected type mismatch in locked ingest() to throw LogicException.');
			} catch (LogicException $error) {
				self::assertStringContainsString('locked', $error->getMessage());
			}
		} finally {
			$store->unlock();
		}
	}

	// ── Boundary 2: DTO baselines, Synchronizer, Reconciler, stdClass FieldMap ──

	public function testDateTimeImmutableAndReadonlyVoReplacementDirtyDetection(): void
	{
		[$db, $registry, $gateway] = $this->sqliteMoneyFixture();
		$session = new Session($db, $registry, gateway: $gateway);
		$orders = $registry->getCollection('orders');

		$initialAt = new DateTimeImmutable('2026-06-01 12:00:00');
		$initialTotal = new OwnershipMoney(1500, 'BRL');
		$session->create([
			'id' => 1,
			'placedAt' => $initialAt,
			'total' => $initialTotal,
			'meta' => ['channel' => 'web'],
		], $orders);
		self::assertTrue($session->flush());

		$order = $session->query($orders)->to(OwnershipOrderDto::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(OwnershipOrderDto::class, $order);
		self::assertEquals($initialAt, $order->placedAt);
		self::assertEquals($initialTotal, $order->total);

		// Replacing with equal immutable instances produces zero SQL writes.
		$order->placedAt = new DateTimeImmutable('2026-06-01 12:00:00');
		$order->total = new OwnershipMoney(1500, 'BRL');
		$changesBefore = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($changesBefore, $db->fetchOne('SELECT total_changes() AS n')['n']);

		// Replacing with new immutable values triggers UPDATE and reconciles cleanly.
		$order->placedAt = new DateTimeImmutable('2026-07-02 09:15:00');
		$order->total = new OwnershipMoney(2750, 'USD');
		self::assertTrue($session->flush());
		self::assertGreaterThan($changesBefore, $db->fetchOne('SELECT total_changes() AS n')['n']);
		self::assertSame(
			['placed_at' => '2026-07-02 09:15:00', 'total' => 'USD:2750'],
			$db->fetchOne('SELECT placed_at, total FROM orders WHERE id = 1'),
		);

		// Unchanged flush afterwards does zero SQL writes again.
		$changesAfter = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($changesAfter, $db->fetchOne('SELECT total_changes() AS n')['n']);
	}

	public function testMutableObjectsRejectedOnDtoAdoptionAndSync(): void
	{
		[$db, $registry, $gateway] = $this->sqliteMoneyFixture();
		$session = new Session($db, $registry, gateway: $gateway);
		$orders = $registry->getCollection('orders');

		$badAdopted = new stdClass();
		$badAdopted->id = 1;
		$badAdopted->placedAt = new DateTime('2026-06-01 12:00:00');

		try {
			$session->adopt($badAdopted, RepresentationSchema::forDefaults($orders), 1);
			self::fail('Expected DateTime to be rejected on adopt().');
		} catch (ImmutableValueException $error) {
			self::assertStringContainsString('placedAt', $error->getMessage());
		}

		$session->create([
			'id' => 1,
			'placedAt' => new DateTimeImmutable('2026-06-01 12:00:00'),
			'total' => new OwnershipMoney(100, 'BRL'),
			'meta' => ['ok' => true],
		], $orders);
		self::assertTrue($session->flush());

		$tracked = $session->query($orders)->to(stdClass::class)->writable($session)->fetchOne(1);
		$tracked->meta = (object) ['mut' => true];

		try {
			$session->flush();
			self::fail('Expected stdClass field value to be rejected during sync.');
		} catch (ImmutableValueException $error) {
			self::assertStringContainsString('meta', $error->getMessage());
		}
	}

	public function testSyncConflictDetectionUsesStrictValueComparison(): void
	{
		[$db, $registry, $gateway] = $this->sqliteMoneyFixture();
		$session = new Session($db, $registry, gateway: $gateway);
		$orders = $registry->getCollection('orders');
		$session->create([
			'id' => 1,
			'placedAt' => new DateTimeImmutable('2026-06-01 12:00:00'),
			'total' => new OwnershipMoney(100, 'BRL'),
			'meta' => ['n' => 0],
		], $orders);
		self::assertTrue($session->flush());

		// Equal readonly VOs across two intents agree cleanly.
		$session->update(['total' => new OwnershipMoney(250, 'BRL')], $orders)->identity(1);
		$session->update(['total' => new OwnershipMoney(250, 'BRL')], $orders)->identity(1);
		self::assertTrue($session->flush());
		self::assertSame(['total' => 'BRL:250'], $db->fetchOne('SELECT total FROM orders WHERE id = 1'));

		// Strict array type mismatch between two tracked projections raises a sync conflict.
		$p1 = $session->query($orders)->to(stdClass::class)->writable($session)->fetchOne(1);
		$p2 = $session->query($orders)->to(stdClass::class)->writable($session)->fetchOne(1);
		$p1->meta = ['n' => 1];
		$p2->meta = ['n' => '1'];

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Sync conflict on orders.meta');
		$session->flush();
	}

	public function testSharedColumnAgreementsUseStrictValueComparison(): void
	{
		[$db, $registry, $gateway] = $this->sqliteMoneyFixture();
		$orders = $registry->getCollection('orders');

		$session = new Session($db, $registry, gateway: $gateway);
		$session->on(CommandHook::Enrich, static function (Command $cmd): void {
			$cmd->requireSame('placedAt', new DateTimeImmutable('2026-06-01 12:00:00'));
			$cmd->requireSame('total', new OwnershipMoney(100, 'BRL'));
			$cmd->requireSame('meta', ['n' => 1]);
		});
		$session->create([
			'id' => 1,
			'placedAt' => new DateTimeImmutable('2026-06-01 12:00:00'),
			'total' => new OwnershipMoney(100, 'BRL'),
			'meta' => ['n' => 1],
		], $orders);
		self::assertTrue($session->flush());

		$failingSession = new Session($db, $registry, gateway: $gateway);
		$failingSession->on(CommandHook::Enrich, static function (Command $cmd): void {
			$cmd->requireSame('meta', ['n' => '1']);
		});
		$failingSession->update(['meta' => ['n' => 1]], $orders)->identity(1);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage("Shared column agreement failed on 'orders.meta'");
		$failingSession->flush();
	}

	public function testStdClassProjectionPreservesJsonArraysAcrossFlatGroupedIterateAndPromotedPaths(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, preferences TEXT)');
		$db->sql('CREATE TABLE profiles (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, badges TEXT)');
		$db->sql('CREATE TABLE companies (id INTEGER PRIMARY KEY, profile_id INTEGER NOT NULL, config TEXT)');
		$db->sql("INSERT INTO users VALUES (1, 'Ada', '{\"theme\":\"dark\",\"flags\":[1,2]}')");
		$db->sql("INSERT INTO profiles VALUES (10, 1, '{\"gold\":true}')");
		$db->sql("INSERT INTO companies VALUES (20, 10, '{\"region\":\"BR\"}')");

		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('preferences', 'json');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('userId');

		$profiles = $definitions->collection('profiles')->primaryKey('id');
		$profiles->field('id', 'int');
		$profiles->field('userId', 'int')->column('user_id');
		$profiles->field('badges', 'json');
		$profiles->hasOne('company', 'companies')->innerKey('id')->outerKey('profileId');

		$companies = $definitions->collection('companies')->primaryKey('id');
		$companies->field('id', 'int');
		$companies->field('profileId', 'int')->column('profile_id');
		$companies->field('config', 'json');

		$registry = $definitions->build();
		$session = new Session($db, $registry);
		$usersCol = $registry->getCollection('users');

		// 1. Flat read-only default star: keeps lazy schema null and preferences as PHP array.
		$flatStar = $session->query($usersCol)->to(stdClass::class);
		$row = $flatStar->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $row);
		self::assertSame(['theme' => 'dark', 'flags' => [1, 2]], $row->preferences);
		self::assertNull($flatStar->getFetchSchema());

		// 2. Flat read-only explicit selection + iterate(): keeps preferences as PHP array.
		$flatExplicit = $session->query($usersCol);
		$flatExplicit->select($flatExplicit->id, $flatExplicit->preferences)->to(stdClass::class);
		$iterated = iterator_to_array($flatExplicit->iterate(), false);
		self::assertCount(1, $iterated);
		self::assertInstanceOf(stdClass::class, $iterated[0]);
		self::assertSame(['theme' => 'dark', 'flags' => [1, 2]], $iterated[0]->preferences);
		self::assertNull($flatExplicit->getFetchSchema());

		// 3. Writable grouped projection: details stays stdClass, details->json stays PHP array.
		$grouped = $session->query($usersCol);
		$grouped->select('id', $grouped->name->as('details.name'), $grouped->preferences->as('details.json'));
		$user = $grouped->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $user->details);
		self::assertSame('Ada', $user->details->name);
		self::assertSame(['theme' => 'dark', 'flags' => [1, 2]], $user->details->json);

		// 4. Hidden promoted relation: company is promoted as stdClass, company->config stays PHP array.
		$promoted = $session->query($usersCol)->to(stdClass::class);
		$profileRef = $promoted->relation('profile')->visible(false);
		$profileRef->relation('company')->load();
		$withPromoted = $promoted->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $withPromoted);
		self::assertSame(['theme' => 'dark', 'flags' => [1, 2]], $withPromoted->preferences);
		self::assertObjectNotHasProperty('profile', $withPromoted);
		self::assertInstanceOf(stdClass::class, $withPromoted->company);
		self::assertSame(['region' => 'BR'], $withPromoted->company->config);
	}

	// ── Boundary 3: Frozen ChangeSet / Command / PendingBulkWrite / RelationReplace ──

	public function testChangeSetIsolatesValuesConditionsMetaSubqueriesAndPreservesExplicitFilter(): void
	{
		$db = Database::sqliteMemory();
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');

		$valRef = 'v1';
		$litRef = 'lit1';
		$rawExprRef = 'raw-expr-1';
		$rawCondRef = 'raw-cond-1';
		$nestedRawRef = 'nested-raw-1';
		$metaRef = 'meta-1';
		$subRef = 'sub-1';
		$directCondRef = 'direct-1';

		$subquery = $db->table('items')->select('id')->where(Expr::column('payload')->eq(Expr::literal(['s' => &$subRef])));

		$cs = ChangeSet::update($items)
			->set('payload', ['v' => &$valRef])
			->where(
				FieldRef::forCollection($items, 'payload')->eq(Expr::literal(['k' => &$litRef])),
				FieldRef::forCollection($items, 'code')->eq(new RawExpr('LOWER(?)', [['r' => &$rawExprRef]])),
				new RawCondition('1 = ?', [['rc' => &$rawCondRef]]),
				new LogicalCondition(LogicalOperator::AND, [
					new NotCondition(new RawCondition('0 = ?', [['nrc' => &$nestedRawRef]])),
				]),
				new ExistsCondition($subquery),
			);

		$cs->addExplicitConditions(
			[FieldRef::forCollection($items, 'code')->eq('explicit')],
			TagSet::of(ConditionTag::USER),
			['tag' => &$metaRef],
		);
		$cs->getConditions()->add(
			FieldRef::forCollection($items, 'payload')->eq(Expr::literal(['d' => &$directCondRef])),
			ConditionTag::SCOPE,
			['directMeta' => &$metaRef],
		);

		$cs->freeze();

		$valRef = 'MUTATED';
		$litRef = 'MUTATED';
		$rawExprRef = 'MUTATED';
		$rawCondRef = 'MUTATED';
		$nestedRawRef = 'MUTATED';
		$metaRef = 'MUTATED';
		$subRef = 'MUTATED';
		$directCondRef = 'MUTATED';

		self::assertSame(['v' => 'v1'], $cs->values->get('payload'));

		$condItems = $cs->getConditions()->getItems();
		/** @var ComparisonCondition $c0 */
		$c0 = $condItems[0]->getCondition();
		/** @var LiteralExpr $c0Right */
		$c0Right = $c0->right;
		self::assertSame(['k' => 'lit1'], $c0Right->value);

		/** @var ComparisonCondition $c1 */
		$c1 = $condItems[1]->getCondition();
		/** @var RawExpr $c1Right */
		$c1Right = $c1->right;
		self::assertSame([['r' => 'raw-expr-1']], $c1Right->parameters);

		/** @var RawCondition $c2 */
		$c2 = $condItems[2]->getCondition();
		self::assertSame([['rc' => 'raw-cond-1']], $c2->parameters);

		/** @var LogicalCondition $c3 */
		$c3 = $condItems[3]->getCondition();
		/** @var NotCondition $c3Not */
		$c3Not = $c3->conditions[0];
		/** @var RawCondition $c3Raw */
		$c3Raw = $c3Not->condition;
		self::assertSame([['nrc' => 'nested-raw-1']], $c3Raw->parameters);

		/** @var ExistsCondition $c4 */
		$c4 = $condItems[4]->getCondition();
		/** @var ComparisonCondition $subCond */
		$subCond = $c4->query->conditions()->getAll()[0];
		/** @var LiteralExpr $subLit */
		$subLit = $subCond->right;
		self::assertSame(['s' => 'sub-1'], $subLit->value);

		self::assertSame(['tag' => 'meta-1'], $condItems[5]->getMeta());

		/** @var ComparisonCondition $c6 */
		$c6 = $condItems[6]->getCondition();
		/** @var LiteralExpr $c6Right */
		$c6Right = $c6->right;
		self::assertSame(['d' => 'direct-1'], $c6Right->value);
		self::assertSame(['directMeta' => 'meta-1'], $condItems[6]->getMeta());

		// Explicit user condition identity is preserved through freeze() -> Command::fromChangeSet()->freeze().
		$cmd = Command::fromChangeSet($cs);
		$cmd->freeze();
		self::assertTrue($cmd->isFrozen());
	}

	public function testChangeSetRejectsMutableObjectsInValuesConditionsAndMeta(): void
	{
		$db = Database::sqliteMemory();
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');

		$cases = [
			static fn () => ChangeSet::update($items)->set('payload', new DateTime()),
			static fn () => ChangeSet::update($items)->where(FieldRef::forCollection($items, 'payload')->eq(Expr::literal(new stdClass()))),
			static fn () => ChangeSet::update($items)->where(FieldRef::forCollection($items, 'code')->eq(new RawExpr('LOWER(?)', [new DateTime()]))),
			static fn () => ChangeSet::update($items)->where(new RawCondition('1 = ?', [new stdClass()])),
			static fn () => ChangeSet::update($items)->where(new LogicalCondition(LogicalOperator::AND, [new RawCondition('1 = ?', [new DateTime()])])),
			static fn () => ChangeSet::update($items)->where(new InCondition(FieldRef::forCollection($items, 'id'), $db->table('items')->select('id')->where(Expr::column('payload')->eq(Expr::literal(new stdClass()))))),
			static fn () => ChangeSet::update($items)->addExplicitConditions([FieldRef::forCollection($items, 'code')->eq('ok')], TagSet::of(ConditionTag::USER), ['bad' => new DateTime()]),
			static function () use ($items): void {
				$cs = ChangeSet::update($items)->all();
				$cs->getConditions()->add(new RawCondition('1 = ?', [new stdClass()]));
				$cs->freeze();
			},
		];

		foreach ($cases as $index => $case) {
			try {
				$case();
				self::fail("Case #{$index} should have thrown ImmutableValueException.");
			} catch (ImmutableValueException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testCommandIsolatesDerivedWhereRequireSameAndLocksAuthorizedHelpersAfterFreeze(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');
		$source = ChangeSet::update($items)->set('code', 'x')->all();

		$ownerRef = 'owner-1';
		$whereRef = 'where-1';
		$agreeRef = 'agree-1';
		$directRef = 'direct-1';

		$cmd = Command::derived(
			ChangeOperation::Update,
			$items,
			$source,
			[FieldRef::forCollection($items, 'payload')->eq(Expr::literal(['o' => &$ownerRef]))],
		);
		$cmd->values->set('code', 'y');
		$cmd->where(FieldRef::forCollection($items, 'payload')->eq(Expr::literal(['w' => &$whereRef])), ConditionTag::POLICY);
		$cmd->requireSame('payload', ['a' => &$agreeRef]);
		$cmd->getConditions()->add(new RawCondition('1 = ?', [['d' => &$directRef]]), ConditionTag::SCOPE);
		$cmd->freeze();

		$ownerRef = 'MUTATED';
		$whereRef = 'MUTATED';
		$agreeRef = 'MUTATED';
		$directRef = 'MUTATED';

		$conds = $cmd->getConditions()->getAll();
		/** @var ComparisonCondition $ownerCond */
		$ownerCond = $conds[0];
		/** @var LiteralExpr $ownerLit */
		$ownerLit = $ownerCond->right;
		self::assertSame(['o' => 'owner-1'], $ownerLit->value);

		/** @var ComparisonCondition $whereCond */
		$whereCond = $conds[1];
		/** @var LiteralExpr $whereLit */
		$whereLit = $whereCond->right;
		self::assertSame(['w' => 'where-1'], $whereLit->value);

		/** @var RawCondition $directCond */
		$directCond = $conds[2];
		self::assertSame([['d' => 'direct-1']], $directCond->parameters);

		self::assertSame([['payload', ['a' => 'agree-1']]], $cmd->getAgreements());

		try {
			$cmd->captureAuthorizedValues();
			self::fail('Expected captureAuthorizedValues() to reject frozen Command.');
		} catch (LogicException $error) {
			self::assertStringContainsString('frozen', $error->getMessage());
		}

		try {
			$cmd->inheritAuthorizedValuesFrom($source);
			self::fail('Expected inheritAuthorizedValuesFrom() to reject frozen Command.');
		} catch (LogicException $error) {
			self::assertStringContainsString('frozen', $error->getMessage());
		}

		// Mutable objects rejected in derived(), where(), requireSame(), and direct condition freeze().
		$mutableCmd = Command::derived(ChangeOperation::Update, $items, $source);
		foreach ([
			static fn () => Command::derived(ChangeOperation::Update, $items, $source, [new RawCondition('1 = ?', [new DateTime()])]),
			static fn () => $mutableCmd->where(FieldRef::forCollection($items, 'payload')->eq(Expr::literal(new stdClass()))),
			static fn () => $mutableCmd->requireSame('payload', new DateTime()),
		] as $index => $case) {
			try {
				$case();
				self::fail("Command mutable case #{$index} should have thrown ImmutableValueException.");
			} catch (ImmutableValueException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testPendingBulkWriteAndRelationReplaceIsolateValuesConditionsAndTargets(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');

		$valRef = 'bulk-v1';
		$condRef = 'bulk-c1';
		$metaRef = 'bulk-m1';

		$pending = new PendingBulkWrite(
			ChangeOperation::Update,
			$items,
			['payload' => ['v' => &$valRef]],
			[[
				'condition' => new RawCondition('payload = ?', [['c' => &$condRef]]),
				'tags' => TagSet::of(ConditionTag::USER),
				'explicit' => true,
				'meta' => ['m' => &$metaRef],
			]],
			allowAll: false,
		);

		$valRef = 'MUTATED';
		$condRef = 'MUTATED';
		$metaRef = 'MUTATED';

		self::assertSame(['v' => 'bulk-v1'], $pending->values['payload']);
		/** @var RawCondition $pendingCond */
		$pendingCond = $pending->conditions[0]['condition'];
		self::assertSame([['c' => 'bulk-c1']], $pendingCond->parameters);
		self::assertSame(['m' => 'bulk-m1'], $pending->conditions[0]['meta']);

		foreach ([
			static fn () => new PendingBulkWrite(ChangeOperation::Update, $items, ['payload' => new DateTime()], [], true),
			static fn () => new PendingBulkWrite(ChangeOperation::Delete, $items, [], [[
				'condition' => FieldRef::forCollection($items, 'payload')->eq(Expr::literal(new stdClass())),
				'tags' => TagSet::of(ConditionTag::USER),
				'explicit' => true,
				'meta' => [],
			]], false),
			static fn () => new PendingBulkWrite(ChangeOperation::Delete, $items, [], [[
				'condition' => FieldRef::forCollection($items, 'code')->eq('ok'),
				'tags' => TagSet::of(ConditionTag::USER),
				'explicit' => true,
				'meta' => ['bad' => new DateTime()],
			]], false),
		] as $index => $case) {
			try {
				$case();
				self::fail("PendingBulkWrite mutable case #{$index} should have thrown ImmutableValueException.");
			} catch (ImmutableValueException) {
				$this->addToAssertionCount(1);
			}
		}

		// RelationReplace detaches & references on $targets list.
		$r1 = new Record($items);
		$r2 = new Record($items);
		$targetRef = $r1;
		$replace = new RelationReplace('tags', [&$targetRef]);
		$targetRef = $r2;
		self::assertSame([$r1], $replace->targets);
	}

	// ── Boundary 4: Outcome / AffectedRecord / RecordRepresentation / ConfirmedComputation ──

	public function testOutcomeAffectedRecordRepresentationAndComputationIsolateValues(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');

		$cs = ChangeSet::update($items)->set('code', 'x')->all();
		$cmd = Command::fromChangeSet($cs);
		$cmd->freeze();

		$rowRef = 'row-1';
		$outcome = new Outcome($cmd, affectedRows: 1, rows: [['payload' => ['r' => &$rowRef]]]);
		$rowRef = 'MUTATED';
		self::assertSame(['r' => 'row-1'], $outcome->getRows()[0]['payload']);

		$affectedRef = 'aff-1';
		$affected = new AffectedRecord(['payload' => ['a' => &$affectedRef]]);
		$affectedRef = 'MUTATED';
		self::assertSame(['a' => 'aff-1'], $affected->get('payload'));

		$computed = new OwnershipEchoComputed();
		$node = new ComputedNode('echo', $computed, ['payload' => new FieldNode('payload', $items, 'payload')]);
		$inputRef = 'comp-1';
		$confirmed = new ConfirmedComputation($node, ['payload' => ['c' => &$inputRef]]);
		$inputRef = 'MUTATED';
		self::assertSame(['c' => 'comp-1'], $confirmed->value());

		$repRef = 'rep-1';
		$schema = RepresentationSchema::forPrimaryKey($items);
		$record = new Record($items);
		$rep = new RecordRepresentation($schema, $record, [], [], [
			'expr' => ['e' => &$repRef],
			'comp' => $confirmed,
		]);
		$repRef = 'MUTATED';
		self::assertSame(['e' => 'rep-1'], $rep->get('expr'));
		self::assertSame(['c' => 'comp-1'], $rep->get('comp'));

		// Mutable objects rejected across all four Boundary 4 types.
		foreach ([
			static fn () => new Outcome($cmd, affectedRows: 1, rows: [['payload' => new DateTime()]]),
			static fn () => new AffectedRecord(['payload' => new stdClass()]),
			static fn () => new ConfirmedComputation($node, ['payload' => new DateTime()]),
			static fn () => new RecordRepresentation($schema, $record, [], [], ['expr' => new stdClass()]),
		] as $index => $case) {
			try {
				$case();
				self::fail("Boundary 4 mutable case #{$index} should have thrown ImmutableValueException.");
			} catch (ImmutableValueException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	// ── Key normalization: KeyEncoder + SQLite stringified fetch + PartitionedRelationQuery ──

	public function testKeyEncoderAndStringifiedSqlitePartitionedRelationQueryCorrelateCleanly(): void
	{
		self::assertSame(KeyTuple::encodeValue(16), KeyEncoder::encodeValue(16));
		self::assertSame(KeyTuple::encodeValue('16'), KeyEncoder::encodeValue('16'));
		self::assertNotSame(KeyEncoder::encodeValue(16), KeyEncoder::encodeValue('16'));

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
		$pdo->exec('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, author_id INTEGER NOT NULL, title TEXT NOT NULL)');
		$pdo->exec("INSERT INTO authors VALUES (1, 'Ada'), (2, 'Grace')");
		$pdo->exec("INSERT INTO posts VALUES (10, 1, 'First'), (11, 1, 'Latest'), (20, 2, 'Only')");

		$definitions = new Definitions();
		$authors = $definitions->collection('authors')->primaryKey('id');
		$authors->field('id', 'int');
		$authors->field('name', 'string');
		$authors->relation('latestPost', FirstOfManyRelation::class)
			->collection('posts')
			->innerKey('id')
			->outerKey('authorId')
			->orderBy(['id' => 'DESC']);

		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('authorId', 'int')->column('author_id');
		$posts->field('title', 'string');

		$registry = $definitions->build();
		$db = Database::fromPdo($pdo);
		$session = new Session($db, $registry);
		$authorsCol = $registry->getCollection('authors');
		$postsCol = $registry->getCollection('posts');

		$query = $session->query($authorsCol)->to(stdClass::class)->writable($session);
		$query->orderBy($query->id->asc());
		$query->relation('latestPost')->load();
		$rows = $query->fetchAll();

		self::assertCount(2, $rows);
		self::assertSame(1, $rows[0]->id);
		self::assertSame(11, $rows[0]->latestPost->id);
		self::assertSame('Latest', $rows[0]->latestPost->title);
		self::assertSame(2, $rows[1]->id);
		self::assertSame(20, $rows[1]->latestPost->id);
		self::assertSame('Only', $rows[1]->latestPost->title);

		$postRecord = $session->recordStore->find($postsCol->getKey(['id' => 11]));
		self::assertNotNull($postRecord);
		self::assertSame(1, $postRecord->get('authorId'));
	}

	// ── Reconciliation late-edit regressions (PR 1 review P1 #1 & P1 #2) ────

	public function testLateMutableEditOnPublishedScalarRecordsIssueWithoutAbortingReconciliation(): void
	{
		[$db, $registry, $gateway] = $this->sqliteMoneyFixture();
		$db->sql("INSERT INTO orders (id, meta) VALUES (1, '{\"a\":1}')");
		$orders = $registry->getCollection('orders');
		$session = new Session($db, $registry, gateway: $gateway);

		$dto = $session->query($orders)->select('id', 'meta')->to(stdClass::class)->writable($session)->fetchOne(1);
		$late = (object) ['bad' => true];
		$session->update(['id' => 1, 'meta' => ['a' => 2]], $orders);
		$session->on(ReportHook::BeforeCommit, static function () use ($dto, $late): void {
			$dto->meta = $late;
		});

		self::assertTrue($session->flush());
		self::assertTrue($session->getLastReconciliation()->hasIssueFor($dto, 'meta', ReconciliationIssueKind::LateLocalEdit));
		self::assertSame($late, $dto->meta);
		self::assertSame(['a' => 2], $session->recordStore->find($orders->getKey(['id' => 1]))?->get('meta'));

		try {
			$session->flush();
			self::fail('Expected the subsequent flush to reject the mutable value pre-SQL.');
		} catch (ImmutableValueException $error) {
			self::assertStringContainsString('stdClass', $error->getMessage());
		}

		self::assertSame(['meta' => '{"a":2}'], $db->fetchOne('SELECT meta FROM orders WHERE id = 1'));
	}

	public function testLateMutableEditOnComputedPropertyRecordsIssueWithoutAbortingReconciliation(): void
	{
		[$db, $registry, $gateway] = $this->sqliteMoneyFixture();
		$db->sql("INSERT INTO orders (id, total, meta) VALUES (1, 'USD:100', '{\"a\":1}')");
		$orders = $registry->getCollection('orders');
		$session = new Session($db, $registry, gateway: $gateway);

		$query = $session->query($orders)->select('id', new OwnershipMetaEchoComputed());
		$completeDto = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$lateComplete = (object) ['bad' => 'complete'];

		$incompleteSchema = new RepresentationSchema($orders, ['id', 'pair' => new OwnershipWritablePairComputed()]);
		$incompleteDto = (object) [
			'id' => 1,
			'pair' => ['meta' => ['a' => 1], 'total' => new OwnershipMoney(100, 'USD')],
		];
		$session->adopt($incompleteDto, $incompleteSchema);
		$lateIncomplete = (object) ['bad' => 'incomplete'];

		$session->update(['id' => 1, 'meta' => ['a' => 2]], $orders);
		$session->on(ReportHook::BeforeCommit, static function () use ($completeDto, $incompleteDto, $lateComplete, $lateIncomplete): void {
			$completeDto->echo = $lateComplete;
			$incompleteDto->pair = $lateIncomplete;
		});

		self::assertTrue($session->flush());
		$report = $session->getLastReconciliation();
		self::assertTrue($report->hasIssueFor($completeDto, 'echo', ReconciliationIssueKind::LateLocalEdit));
		self::assertTrue($report->hasIssueFor($incompleteDto, 'pair', ReconciliationIssueKind::LateLocalEdit));
		self::assertSame($lateComplete, $completeDto->echo);
		self::assertSame($lateIncomplete, $incompleteDto->pair);
		self::assertSame(['a' => 2], $session->recordStore->find($orders->getKey(['id' => 1]))?->get('meta'));
	}

	public function testLateEditReplacingReadonlyRelationDtoWithEqualValuesIsDetected(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL, label TEXT NOT NULL)');
		$db->sql('INSERT INTO parents VALUES (1)');
		$db->sql("INSERT INTO children VALUES (10, 1, 'ok')");

		$definitions = new Definitions();
		$parents = $definitions->collection('parents')->primaryKey('id');
		$parents->field('id', 'int');
		$parents->hasMany('children', 'children')->innerKey('id')->outerKey('parentId');

		$children = $definitions->collection('children')->primaryKey('id');
		$children->field('id', 'int');
		$children->field('parentId', 'int')->column('parent_id');
		$children->field('label', 'string');

		$registry = $definitions->build();
		$parentsCol = $registry->getCollection('parents');
		$childrenCol = $registry->getCollection('children');
		$session = new Session($db, $registry);

		$schema = new RepresentationSchema($parentsCol, [
			'id',
			'children' => ['id', 'parentId', 'label'],
		]);
		$parent = (object) [
			'id' => 1,
			'children' => [new OwnershipReadonlyChild(10, 1, 'ok')],
		];
		$session->adopt($parent, $schema);

		$replacement = new OwnershipReadonlyChild(10, 1, 'ok');
		$session->delete($session->identify($childrenCol, ['id' => 10]));
		$session->on(ReportHook::BeforeCommit, static function () use ($parent, $replacement): void {
			$parent->children = [$replacement];
		});

		self::assertTrue($session->flush());
		self::assertTrue($session->getLastReconciliation()->hasIssueFor($parent, 'children', ReconciliationIssueKind::LateLocalEdit));
		self::assertSame([$replacement], $parent->children);
	}

	// ── Round-2 regressions (created DTO late edits & relation array refs) ──

	public function testCreatedAndDiscoveredDtosHandleLateMutableAndImmutableEditsDuringBeforeCommit(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE parents (id INTEGER PRIMARY KEY, meta TEXT, note TEXT, extra TEXT)');
		$db->sql('CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL, meta TEXT)');

		$definitions = new Definitions();
		$parents = $definitions->collection('parents')->primaryKey('id');
		$parents->field('id', 'int');
		$parents->field('meta', 'json')->nullable(true);
		$parents->field('note', 'string')->nullable(true);
		$parents->field('extra', 'string')->nullable(true);
		$parents->hasMany('children', 'children')->innerKey('id')->outerKey('parentId');

		$children = $definitions->collection('children')->primaryKey('id');
		$children->field('id', 'int');
		$children->field('parentId', 'int')->column('parent_id');
		$children->field('meta', 'json')->nullable(true);

		$registry = $definitions->build();
		$parentsCol = $registry->getCollection('parents');
		$schema = new RepresentationSchema($parentsCol, [
			'id',
			'meta',
			'note',
			'echo' => new OwnershipMetaEchoComputed(),
			'children' => ['id', 'parentId', 'meta'],
		]);

		$cases = [
			'confirmed-scalar' => [fn (OwnershipCreatedParentDto $d, stdClass $c) => $d->meta = new stdClass(), 'meta', true],
			'discovered-child' => [fn (OwnershipCreatedParentDto $d, stdClass $c) => $c->meta = new stdClass(), 'child.meta', true],
			'unconfirmed-field' => [fn (OwnershipCreatedParentDto $d, stdClass $c) => $d->note = new DateTime(), 'note', false],
			'computed' => [fn (OwnershipCreatedParentDto $d, stdClass $c) => $d->echo = new stdClass(), 'echo', true],
			'unselected-field' => [fn (OwnershipCreatedParentDto $d, stdClass $c) => $d->extra = new stdClass(), 'extra', false],
		];

		foreach ($cases as $name => [$mutate, $expectedIssue, $expectIssue]) {
			$session = new Session($db, $registry);
			$child = new stdClass();
			$child->meta = ['c' => 1];
			$dto = new OwnershipCreatedParentDto();
			$dto->meta = ['v' => 1];
			$dto->echo = ['v' => 1];
			$dto->children = [$child];
			unset($dto->note, $dto->extra);

			$session->create($dto, $schema);
			$session->on(ReportHook::BeforeCommit, static function () use ($mutate, $dto, $child): void {
				$mutate($dto, $child);
			});

			self::assertTrue($session->flush(), "Case '{$name}' must finish reconciliation without PostCommitException.");
			if ($expectIssue) {
				$target = $expectedIssue === 'child.meta' ? $child : $dto;
				$path = $expectedIssue === 'child.meta' ? 'meta' : $expectedIssue;
				self::assertTrue(
					$session->getLastReconciliation()->hasIssueFor($target, $path, ReconciliationIssueKind::LateLocalEdit),
					"Case '{$name}' expected LateLocalEdit on '{$path}'.",
				);
			}

			try {
				$session->flush();
				self::fail("Case '{$name}' expected subsequent flush() to reject the mutable value pre-SQL.");
			} catch (ImmutableValueException) {
				// Expected pre-SQL rejection.
			}
		}

		// Valid immutable late edit on an unconfirmed field must persist on the next flush (7b).
		$session = new Session($db, $registry);
		$dto = new OwnershipCreatedParentDto();
		$dto->meta = ['v' => 1];
		$dto->echo = ['v' => 1];
		unset($dto->note, $dto->extra);
		$session->create($dto, $schema);
		$session->on(ReportHook::BeforeCommit, static function () use ($dto): void {
			$dto->note = 'late-note';
		});

		self::assertTrue($session->flush());
		self::assertSame('late-note', $dto->note);
		self::assertTrue($session->flush());
		$row = $db->fetchOne('SELECT note FROM parents WHERE id = (SELECT MAX(id) FROM parents)');
		self::assertSame(['note' => 'late-note'], $row);
	}

	public function testRelationObservationSnapshotDetachesArrayReferences(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NOT NULL, label TEXT NOT NULL)');
		$db->sql('INSERT INTO parents VALUES (1)');
		$db->sql("INSERT INTO children VALUES (10, 1, 'ok')");

		$definitions = new Definitions();
		$parents = $definitions->collection('parents')->primaryKey('id');
		$parents->field('id', 'int');
		$parents->hasMany('children', 'children')->innerKey('id')->outerKey('parentId');

		$children = $definitions->collection('children')->primaryKey('id');
		$children->field('id', 'int');
		$children->field('parentId', 'int')->column('parent_id');
		$children->field('label', 'string');

		$registry = $definitions->build();
		$parentsCol = $registry->getCollection('parents');
		$childrenCol = $registry->getCollection('children');
		$session = new Session($db, $registry);

		$schema = new RepresentationSchema($parentsCol, [
			'id',
			'children' => ['id', 'parentId', 'label'],
		]);
		$childRef = new OwnershipReadonlyChild(10, 1, 'ok');
		$parent = new stdClass();
		$parent->id = 1;
		$parent->children = [&$childRef];
		$session->adopt($parent, $schema);

		$replacement = new OwnershipReadonlyChild(10, 1, 'ok');
		$session->delete($session->identify($childrenCol, ['id' => 10]));
		$session->on(ReportHook::BeforeCommit, static function () use (&$childRef, $replacement): void {
			$childRef = $replacement;
		});

		self::assertTrue($session->flush());
		self::assertTrue($session->getLastReconciliation()->hasIssueFor($parent, 'children', ReconciliationIssueKind::LateLocalEdit));
		self::assertSame([$replacement], $parent->children);
	}

	public function testReplacementSnapshotDetachesArrayReferences(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE parents (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE children (id INTEGER PRIMARY KEY, parent_id INTEGER NULL)');
		$db->sql('INSERT INTO parents VALUES (1)');
		$db->sql('INSERT INTO children VALUES (10, 1), (20, NULL), (30, NULL)');

		$definitions = new Definitions();
		$parents = $definitions->collection('parents')->primaryKey('id');
		$parents->field('id', 'int');
		$parents->hasMany('children', 'children')->innerKey('id')->outerKey('parentId')->nullable(true);

		$children = $definitions->collection('children')->primaryKey('id');
		$children->field('id', 'int');
		$children->field('parentId', 'int')->column('parent_id')->nullable(true);

		$registry = $definitions->build();
		$parentsCol = $registry->getCollection('parents');
		$childrenCol = $registry->getCollection('children');
		$session = new Session($db, $registry);
		$query = $session->query($parentsCol)->select('id');
		$query->relation('children')->select('id', 'parentId')->load();
		$parent = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$childQuery = $session->query($childrenCol)->select('id', 'parentId')->to(stdClass::class)->writable($session);
		$c20 = $childQuery->fetchOne(20);
		$c30 = $childQuery->fetchOne(30);
		$ref = $parent->children[0];
		$parent->children = [&$ref];

		$session->relation($parent, 'children')->replace([$c20]);
		$ref = $c30;

		self::assertTrue($session->flush());
		self::assertSame([
			['id' => 10, 'parent_id' => null],
			['id' => 20, 'parent_id' => 1],
			['id' => 30, 'parent_id' => 1],
		], $db->fetchAll('SELECT id, parent_id FROM children ORDER BY id'));
	}

	private function basicRegistry(): Registry
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('code', 'string')->nullable(true);
		$items->field('payload', 'json')->nullable(true);
		$items->field('extra', 'json')->nullable(true);
		$items->field('at', 'datetime')->nullable(true);
		$items->field('price', 'money')->nullable(true);
		$items->unique('code');

		return $definitions->build();
	}

	/** @return array{Database, Registry, ConversionGateway} */
	private function sqliteMoneyFixture(): array
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE orders (id INTEGER PRIMARY KEY, placed_at TEXT, total TEXT, meta TEXT)');

		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(OwnershipMoneyFieldType::class);

		$definitions = new Definitions();
		$orders = $definitions->collection('orders')->primaryKey('id');
		$orders->field('id', 'int');
		$orders->field('placedAt', 'datetime')->column('placed_at')->nullable(true);
		$orders->field('total', 'ownership_money')->nullable(true);
		$orders->field('meta', 'json')->nullable(true);

		return [$db, $definitions->build(), $gateway];
	}
}

final readonly class OwnershipMoney
{
	public function __construct(
		public int $cents,
		public string $currency,
	) {
	}
}

final class OwnershipMoneyFieldType implements FieldTypeInterface, StorageTypeProviderInterface
{
	public static function getNames(): array
	{
		return ['ownership_money'];
	}

	public static function getStorageType(FieldInterface $field): StorageType
	{
		return StorageType::string();
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		if ($value instanceof OwnershipMoney || $value === null) {
			return $value;
		}
		[$currency, $cents] = explode(':', (string) $value, 2);

		return new OwnershipMoney((int) $cents, $currency);
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): mixed
	{
		if (! $value instanceof OwnershipMoney) {
			return $value;
		}

		return $value->currency . ':' . $value->cents;
	}
}

final class OwnershipOrderDto
{
	public int $id;
	public ?DateTimeImmutable $placedAt = null;
	public ?OwnershipMoney $total = null;
	/** @var array<string, mixed>|null */
	public ?array $meta = null;
}

final readonly class OwnershipEchoComputed extends Computed
{
	public function name(): string
	{
		return 'echo';
	}

	public function inputs(): array
	{
		return ['payload'];
	}

	public function get(array $values): mixed
	{
		return $values['payload'];
	}
}

final readonly class OwnershipMetaEchoComputed extends Computed
{
	public function name(): string
	{
		return 'echo';
	}

	public function inputs(): array
	{
		return ['meta'];
	}

	public function get(array $values): mixed
	{
		return $values['meta'];
	}
}

final readonly class OwnershipWritablePairComputed extends Computed
{
	public function name(): string
	{
		return 'pair';
	}

	public function inputs(): array
	{
		return ['meta', 'total'];
	}

	public function get(array $values): mixed
	{
		return [
			'meta' => $values['meta'],
			'total' => $values['total'],
		];
	}

	/** @return array<string, mixed> */
	public function set(mixed $value): array
	{
		return is_array($value) ? $value : [];
	}
}

final readonly class OwnershipReadonlyChild
{
	public function __construct(
		public int $id,
		public int $parentId,
		public string $label,
	) {
	}
}

final class OwnershipCreatedParentDto
{
	public int $id;
	public mixed $meta;
	public mixed $note;
	public mixed $echo;
	public mixed $extra;
	/** @var list<object> */
	public array $children = [];
}
