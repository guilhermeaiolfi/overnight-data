<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use DateTimeImmutable;
use InvalidArgumentException;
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
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\BeforeCommit;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Record\KeyTuple;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\Computed;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class ValueOwnershipTest extends TestCase
{
	public function testRecordEncapsulationAndAtomicRollback(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');
		$store = new RecordStore();

		$record = $store->ingest($items, ['id' => 1, 'code' => 'a', 'payload' => '{"step":1}']);
		$fields = $record->getFields();
		$fields['payload'] = '{"step":999}';
		self::assertSame('{"step":1}', $record->get('payload'));

		try {
			$store->atomic(static function () use ($store, $items, $record): void {
				$store->ingest($items, ['id' => 1, 'code' => 'b', 'payload' => '{"step":2}']);
				self::assertSame('{"step":2}', $store->getCurrent($record)->get('payload'));

				throw new RuntimeException('abort');
			});
			self::fail('Expected atomic operation to throw.');
		} catch (RuntimeException) {
		}

		self::assertSame('a', $record->get('code'));
		self::assertSame('{"step":1}', $record->get('payload'));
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


		$this->expectException(LogicException::class);
		new Record($collection, $collection->getKey([2, 10]), ['tenantId' => 1]);
	}

	public function testOnlyFiniteScalarsAndNullCanEnterConfirmedState(): void
	{
		$record = new Record($this->basicRegistry()->getCollection('items'));
		$record = $record->withValues(['payload' => null]);
		self::assertTrue($record->has('payload'));
		self::assertNull($record->get('payload'));
		foreach ([[], new stdClass(), INF, -INF, NAN] as $invalid) {
			try {
				$record->withValues(['id' => 1, 'payload' => $invalid]);
				self::fail('Invalid record value accepted.');
			} catch (InvalidArgumentException $error) {
				self::assertStringContainsString('payload', $error->getMessage());
			}
			self::assertFalse($record->has('id'));
			self::assertSame(['payload' => null], $record->getFields());
		}
	}

	public function testStructuralNoOpIngestPreservesRecordInstance(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');

		$record = new Record($items);
		$record = $record->withValues([
			'id' => 1,
			'at' => '2026-06-01 10:00:00',
			'payload' => '{"k":[1,2]}',
			'price' => 'BRL:500',
		]);

		$candidate = $record->withValues([
			'at' => '2026-06-01 10:00:00',
			'payload' => '{"k":[1,2]}',
			'price' => 'BRL:500',
		]);

		self::assertSame($record, $candidate);
	}

	public function testLockedStoreReattachmentUsesStrictValueComparison(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');
		$store = new RecordStore();
		$store->ingest($items, [
			'id' => 1,
			'at' => '2026-06-01 10:00:00',
			'price' => 'BRL:500',
			'payload' => '{"n":1}',
		]);

		$store->lock();

		try {
			$matched = $store->ingest($items, [
				'id' => 1,
				'at' => '2026-06-01 10:00:00',
				'price' => 'BRL:500',
				'payload' => '{"n":1}',
			]);
			self::assertSame(1, $matched->getKey()->getValue());

			try {
				$store->ingest($items, ['id' => 1, 'payload' => '{"n":"1"}']);
				self::fail('Expected type mismatch in locked ingest() to throw LogicException.');
			} catch (LogicException $error) {
				self::assertStringContainsString('locked', $error->getMessage());
			}
		} finally {
			$store->unlock();
		}
	}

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

		$order->placedAt = new DateTimeImmutable('2026-06-01 12:00:00');
		$order->total = new OwnershipMoney(1500, 'BRL');
		$changesBefore = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($changesBefore, $db->fetchOne('SELECT total_changes() AS n')['n']);

		$order->placedAt = new DateTimeImmutable('2026-07-02 09:15:00');
		$order->total = new OwnershipMoney(2750, 'USD');
		self::assertTrue($session->flush());
		self::assertGreaterThan($changesBefore, $db->fetchOne('SELECT total_changes() AS n')['n']);
		self::assertSame(
			['placed_at' => '2026-07-02 09:15:00', 'total' => 'USD:2750'],
			$db->fetchOne('SELECT placed_at, total FROM orders WHERE id = 1'),
		);

		$changesAfter = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($changesAfter, $db->fetchOne('SELECT total_changes() AS n')['n']);
	}

	public function testProjectionsAndDependentWritesShareOneTransactionAndRetryWithoutReplay(): void
	{
		[$db, $registry, $gateway] = $this->sqliteMoneyFixture();
		$db->sql("INSERT INTO orders VALUES (1, '2026-06-01 12:00:00', 'BRL:1500', NULL)");
		$db->sql("INSERT INTO shipments VALUES (7, 1, 'existing')");
		$session = new Session($db, $registry, gateway: $gateway);
		$orders = $registry->getCollection('orders');
		$shipments = $registry->getCollection('shipments');
		$order = $session->query($orders)->to(OwnershipOrderDto::class)->writable($session)->fetchOne(1);
		$other = $session->query($orders)->select('total')->to(stdClass::class)->writable($session)->fetchOne(1);
		$view = $session->representations->getRepresentation($order);
		$otherView = $session->representations->getRepresentation($other);
		$initial = $view->getRootRecord();
		$session->loadRelation($orders->getRelation('shipments'), [1]);
		$store = $session->recordStore;
		$slice = $store->query($shipments)->where('orderId', 1);
		$known = $store->findUnique($shipments, ['code' => 'existing']);
		self::assertSame([$known], $slice->getAll());
		self::assertSame(RelationCoverage::Full, $slice->getCoverage());

		$order->placedAt = new DateTimeImmutable('2026-07-02 09:15:00');
		$order->total = new OwnershipMoney(2750, 'USD');
		$session->forCollection($shipments)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			$planning->replacePrimaryCommand($change, Command::link($change->getRecord(), ['code' => 'existing'], $change->values->getAll()));
		});
		$shipment = $session->create(['orderId' => 1, 'code' => 'existing'], $shipments);
		$session->create(['id' => 8, 'shipmentId' => $shipment->ref('id')], $registry->getCollection('receipts'));
		$bulk = $session->bulk($orders);
		$bulk->where($bulk->field('id')->eq(1))->update(['meta' => ['shipped' => true]]);
		$attempts = 0;
		$session->on(ReportHook::BeforeCommit, static function (array $outcomes, BeforeCommit $tx) use ($orders, &$attempts): void {
			++$attempts;
			self::assertCount(1, array_filter($outcomes, static fn (Outcome $result) => $result->wasRecovered()));
			$row = $tx->getRecord($orders->getKey(1));
			$sql = $tx->query($orders)->to(OwnershipOrderDto::class)->fetchOne(1);
			self::assertSame('USD:2750', $row->get('total'));
			self::assertEquals(new OwnershipMoney(2750, 'USD'), $sql->total);
			self::assertSame(['shipped' => true], $sql->meta);
			self::assertSame($sql->meta, json_decode($row->get('meta'), true));
		});

		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame($view, $session->representations->getRepresentation($order));
		self::assertSame($otherView, $session->representations->getRepresentation($other));
		self::assertSame($initial, $store->find($orders->getKey(1)));
		self::assertSame($known, $store->findUnique($shipments, ['code' => 'existing']));
		self::assertSame([$known], $slice->getAll());
		self::assertSame(RelationCoverage::Full, $slice->getCoverage());
		self::assertNull($shipment->getKey());
		self::assertSame([], $db->fetchAll('SELECT * FROM receipts'));
		self::assertEquals(new OwnershipMoney(2750, 'USD'), $order->total);
		self::assertEquals(new OwnershipMoney(1500, 'BRL'), $other->total);
		self::assertTrue($session->flush());
		self::assertSame(7, $shipment->getKey()->getValue());
		self::assertSame([['shipmentId' => 7]], $db->fetchAll('SELECT shipmentId FROM receipts'));
		self::assertEquals($order->total, $other->total);
		self::assertSame(['shipped' => true], $order->meta);
		$writes = $db->fetchOne('SELECT total_changes() AS writes');
		self::assertTrue($session->flush());
		self::assertSame($writes, $db->fetchOne('SELECT total_changes() AS writes'));
		self::assertSame(2, $attempts);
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

		$session->update(['total' => new OwnershipMoney(250, 'BRL')], $orders)->identity(1);
		$session->update(['total' => new OwnershipMoney(250, 'BRL')], $orders)->identity(1);
		self::assertTrue($session->flush());
		self::assertSame(['total' => 'BRL:250'], $db->fetchOne('SELECT total FROM orders WHERE id = 1'));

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
			$cmd->requireSame('placedAt', '2026-06-01 12:00:00');
			$cmd->requireSame('total', 'BRL:100');
			$cmd->requireSame('meta', '{"n":1}');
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
			$cmd->requireSame('meta', '{"n":"1"}');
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

		$flatStar = $session->query($usersCol)->to(stdClass::class);
		$row = $flatStar->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $row);
		self::assertSame(['flags' => [1, 2], 'theme' => 'dark'], $row->preferences);
		self::assertNull($flatStar->getFetchSchema());

		$flatExplicit = $session->query($usersCol);
		$flatExplicit->select($flatExplicit->id, $flatExplicit->preferences)->to(stdClass::class);
		$iterated = iterator_to_array($flatExplicit->iterate(), false);
		self::assertCount(1, $iterated);
		self::assertInstanceOf(stdClass::class, $iterated[0]);
		self::assertSame(['flags' => [1, 2], 'theme' => 'dark'], $iterated[0]->preferences);
		self::assertNull($flatExplicit->getFetchSchema());

		$grouped = $session->query($usersCol);
		$grouped->select('id', $grouped->name->as('details.name'), $grouped->preferences->as('details.json'));
		$user = $grouped->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $user->details);
		self::assertSame('Ada', $user->details->name);
		self::assertSame(['flags' => [1, 2], 'theme' => 'dark'], $user->details->json);

		$promoted = $session->query($usersCol)->to(stdClass::class);
		$profileRef = $promoted->relation('profile')->visible(false);
		$profileRef->relation('company')->load();
		$withPromoted = $promoted->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $withPromoted);
		self::assertSame(['flags' => [1, 2], 'theme' => 'dark'], $withPromoted->preferences);
		self::assertObjectNotHasProperty('profile', $withPromoted);
		self::assertInstanceOf(stdClass::class, $withPromoted->company);
		self::assertSame(['region' => 'BR'], $withPromoted->company->config);
	}

	public function testCommandLocksAuthorizedValueHelpersAfterFreeze(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');
		$source = ChangeSet::update($items)->set('code', 'a')->all();
		$cmd = Command::fromChangeSet($source);
		$cmd->freeze();

		try {
			$cmd->captureAuthorizedValues();
			self::fail('Expected captureAuthorizedValues() to fail after freeze().');
		} catch (LogicException) {
			$this->addToAssertionCount(1);
		}

		$this->expectException(LogicException::class);
		$cmd->inheritAuthorizedValuesFrom($source);
	}

	public function testOutcomeGetRowsReturnsLogicalRows(): void
	{
		$registry = $this->basicRegistry();
		$items = $registry->getCollection('items');
		$source = ChangeSet::update($items)->set('code', 'a')->all();
		$cmd = Command::fromChangeSet($source);
		$cmd->freeze();

		$rows = [['id' => 1, 'code' => 'a']];
		$outcome = new Outcome($cmd, affectedRows: 1, rows: $rows);

		self::assertSame($rows, $outcome->getRows());
	}

	public function testKeyTupleAndStringifiedSqlitePartitionedRelationQueryCorrelateCleanly(): void
	{
		self::assertNotSame(KeyTuple::encodeValue(16), KeyTuple::encodeValue('16'));
		self::assertNotSame(KeyTuple::encode([16]), KeyTuple::encode(['16']));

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

	public function testCreatedDtoLateValidEditOnUnconfirmedFieldPersistsOnNextFlush(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE parents (id INTEGER PRIMARY KEY, meta TEXT, note TEXT)');

		$definitions = new Definitions();
		$parents = $definitions->collection('parents')->primaryKey('id');
		$parents->field('id', 'int');
		$parents->field('meta', 'json')->nullable(true);
		$parents->field('note', 'string')->nullable(true);

		$registry = $definitions->build();
		$parentsCol = $registry->getCollection('parents');
		$schema = new RepresentationSchema($parentsCol, [
			'id',
			'meta',
			'note',
			'echo' => new OwnershipMetaEchoComputed(),
		]);

		$session = new Session($db, $registry);
		$dto = new OwnershipCreatedParentDto();
		$dto->meta = ['v' => 1];
		$dto->echo = ['v' => 1];
		unset($dto->note);
		$session->create($dto, $schema);
		$session->on(ReportHook::BeforeCommit, static function () use ($dto): void {
			$dto->note = 'late-note';
		});

		self::assertTrue($session->flush());
		self::assertSame('late-note', $dto->note);
		self::assertTrue($session->flush());
		self::assertSame(
			['note' => 'late-note'],
			$db->fetchOne('SELECT note FROM parents WHERE id = (SELECT MAX(id) FROM parents)'),
		);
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

	private function basicRegistry(): Registry
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('code', 'string')->nullable(true);
		$items->field('payload', 'json')->nullable(true);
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
		$orders->hasMany('shipments', 'shipments')->innerKey('id')->outerKey('orderId');
		$db->sql('CREATE TABLE shipments (id INTEGER PRIMARY KEY, orderId INTEGER, code TEXT UNIQUE)');
		$db->sql('CREATE TABLE receipts (id INTEGER PRIMARY KEY, shipmentId INTEGER REFERENCES shipments(id))');
		$shipments = $definitions->collection('shipments')->primaryKey('id');
		$shipments->field('id', 'int')->autoIncrement(true);
		$shipments->field('orderId', 'int');
		$shipments->field('code', 'string');
		$shipments->unique('code');
		$receipts = $definitions->collection('receipts')->primaryKey('id');
		$receipts->field('id', 'int');
		$receipts->field('shipmentId', 'int');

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
}
