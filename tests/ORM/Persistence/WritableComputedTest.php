<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Hook\SyncHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Schema\Computed;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\Exception\ValueSnapshotException;
use ON\Database\Database;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use SplObjectStorage;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class WritableComputedTest extends TestCase
{
	public function testTimezoneOnlyEditOnManagedComputationIsPersisted(): void
	{
		[$db, $registry] = $this->makeInvoicesDatabase();
		$db->sql("UPDATE invoices SET currency = 'UTC'");
		$zone = new readonly class () extends Computed {
			public function name(): string
			{
				return 'zoned';
			}

			public function inputs(): array
			{
				return ['currency'];
			}

			public function get(array $values): DateTimeImmutable
			{
				return (new DateTimeImmutable('@0'))->setTimezone(new DateTimeZone($values['currency']));
			}

			public function set(DateTimeImmutable $value): array
			{
				return ['currency' => $value->getTimezone()->getName()];
			}
		};
		$session = new Session($db, $registry);
		$dto = $session->query($registry->getCollection('invoices'))->select('id', $zone)
			->to(stdClass::class)->writable($session)->fetchOne(1);
		$dto->zoned = $dto->zoned->setTimezone(new DateTimeZone('America/Sao_Paulo'));
		self::assertTrue($session->flush());
		self::assertSame(['currency' => 'America/Sao_Paulo'], $db->fetchOne('SELECT currency FROM invoices'));
	}

	public function testUnsupportedManagedValuesFailWithPathAndNoWrite(): void
	{
		[$db, $registry, $pdo] = $this->makeInvoicesDatabase();
		$session = new Session($db, $registry);
		$schema = new RepresentationSchema($registry->getCollection('invoices'), ['id', new ObjectSelection('card', new Total())]);
		$cycle = new stdClass();
		$cycle->self = $cycle;
		$recursive = [];
		$recursive[] = &$recursive;
		$pdo->statements = [];
		foreach ([new SplObjectStorage(), new class () extends SplObjectStorage {}, $cycle, $recursive] as $invalid) {
			$dto = (object) ['id' => 1, 'card' => ['total' => $invalid]];

			try {
				$session->adopt($dto, $schema);
				self::fail('Expected an unsupported baseline.');
			} catch (ValueSnapshotException $failure) {
				self::assertStringContainsString('card.total', $failure->getMessage());
				self::assertInstanceOf(ValueSnapshotException::class, $failure->getPrevious());
			}
			self::assertNull($session->representations->getRecord($dto));
		}
		$dto = (object) ['id' => 1, 'card' => ['total' => new Money(1500, 'USD')]];
		$session->adopt($dto, $schema);
		$dto->card['total'] = new SplObjectStorage();

		try {
			$session->flush();
			self::fail('Expected invalid value to fail before SQL.');
		} catch (ValueSnapshotException $failure) {
			self::assertStringContainsString('card.total', $failure->getMessage());
			self::assertInstanceOf(ValueSnapshotException::class, $failure->getPrevious());
		}
		self::assertSame([], $pdo->statements);
	}

	public function testReadonlyInputWithImmutableDateSucceedsWhileMutableDateFailsWithPath(): void
	{
		$defs = new Definitions();
		$events = $defs->collection('events')->table('events')->primaryKey('id');
		$events->field('id', 'int');
		$events->field('schedule', 'passthrough');
		$registry = $defs->build();

		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE events (id INTEGER PRIMARY KEY, schedule TEXT)');
		$pdo->exec("INSERT INTO events (id, schedule) VALUES (1, 'placeholder')");
		$db = Database::fromPdo($pdo);

		$formatted = new readonly class () extends Computed {
			public function name(): string
			{
				return 'formatted';
			}

			public function inputs(): array
			{
				return ['schedule'];
			}

			public function get(array $values): string
			{
				return $values['schedule']->at->format('Y-m-d');
			}
		};

		$session = new Session($db, $registry);
		$event = $registry->getCollection('events');
		$schema = new RepresentationSchema($event, ['id', $formatted]);
		$immutable = new readonly class (new DateTimeImmutable('2026-05-01T00:00:00+00:00')) {
			public function __construct(public DateTimeImmutable $at)
			{
			}
		};
		$dto = (object) ['id' => 1];
		$session->load($event, ['id' => 1, 'schedule' => $immutable], $dto, $schema);
		$record = $session->representations->getRecord($dto);
		self::assertSame('2026-05-01', $record->get('formatted', $dto));
		self::assertSame('2026-05-01', $record->get('formatted', $dto));

		$mutable = new readonly class (new DateTime('2026-05-01T00:00:00+00:00')) {
			public function __construct(public DateTime $at)
			{
			}
		};
		$other = (object) ['id' => 2];

		try {
			$session->load($event, ['id' => 2, 'schedule' => $mutable], $other, $schema);
			self::fail('Expected mutable DateTime inside readonly input to fail.');
		} catch (ValueSnapshotException $failure) {
			self::assertStringContainsString('formatted', $failure->getMessage());
			self::assertInstanceOf(ValueSnapshotException::class, $failure->getPrevious());
		}
	}

	public function testAdoptionKeepsIndependentBaselineForNestedMutableValues(): void
	{
		[$db, $registry, $pdo] = $this->makeInvoicesDatabase();
		$session = new Session($db, $registry);
		$schema = new RepresentationSchema($registry->getCollection('invoices'), ['id', new BoxedTotal()]);
		$dto = (object) ['id' => 1, 'total' => new MoneyBox(new MutableMoney(1500, 'USD'))];
		$session->adopt($dto, $schema);
		$dto->total->money->amount = 3100;
		$pdo->statements = [];
		self::assertTrue($session->flush());
		$updates = array_values(array_filter($pdo->statements, static fn (string $sql): bool => str_contains($sql, 'UPDATE')));
		self::assertCount(1, $updates);
		self::assertStringNotContainsString('currency', $updates[0]);
		self::assertSame(['amount' => 3100], $db->fetchOne('SELECT amount FROM invoices WHERE id = 1'));
	}

	public function testWritableQuerySupportsEqualReplacementInPlaceMutationAndChangedOnlyAssignments(): void
	{
		[$db, $registry, $pdo] = $this->makeInvoicesDatabase();
		$invoicesCol = $registry->getCollection('invoices');
		$runtime = DataRuntime::fromDatabase($db);
		$session = $runtime->session();

		$setCalls = (object) ['count' => 0];
		$query = $runtime->query($invoicesCol)->select('id', new Total($setCalls));
		$invoice = $query->to(InvoiceDto::class)->writable($session)->fetchOne(1);

		self::assertInstanceOf(InvoiceDto::class, $invoice);
		self::assertEquals(new Money(1500, 'USD'), $invoice->total);

		// Equal replacement -> no setter call, no SQL
		$pdo->statements = [];
		$invoice->total = new Money(1500, 'USD');
		self::assertTrue($session->flush());
		self::assertSame(0, $setCalls->count);
		self::assertSame([], $pdo->statements);

		// Changing only amount -> UPDATE touches only amount (not currency)
		$pdo->statements = [];
		$invoice->total = new Money(2500, 'USD');
		self::assertTrue($session->flush());
		self::assertSame(1, $setCalls->count);
		$updates = array_values(array_filter($pdo->statements, static fn (string $sql): bool => str_contains($sql, 'UPDATE')));
		self::assertCount(1, $updates);
		self::assertStringContainsString('amount', $updates[0]);
		self::assertStringNotContainsString('currency', $updates[0]);
		self::assertSame(['amount' => 2500, 'currency' => 'USD'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));

		// Context-aware record lookup reflects confirmed computed value
		$record = $session->representations->getRecord($invoice);
		self::assertEquals(new Money(2500, 'USD'), $record->get('total', $invoice));

		// Subsequent flush is a no-op
		$pdo->statements = [];
		self::assertTrue($session->flush());
		self::assertSame(1, $setCalls->count);
		self::assertSame([], $pdo->statements);

		// In-place mutation of mutable value object detected via structural baseline
		$session2 = $runtime->session();
		$mutableQuery = $runtime->query($invoicesCol)->select('id', new MutableTotal());
		$mutableInvoice = $mutableQuery->to(MutableInvoiceDto::class)->writable($session2)->fetchOne(1);
		self::assertSame(2500, $mutableInvoice->total->amount);

		// Mutate and revert before flush -> no SQL
		$confirmed = $session2->representations->getRecord($mutableInvoice);
		$mutableInvoice->total->amount = 9999;
		self::assertSame(2500, $confirmed->get('total', $mutableInvoice)->amount);
		$confirmed->get('total', $mutableInvoice)->amount = 8888;
		self::assertSame(2500, $confirmed->get('total', $mutableInvoice)->amount);
		$mutableInvoice->total->amount = 2500;
		$pdo->statements = [];
		self::assertTrue($session2->flush());
		self::assertSame([], $pdo->statements);

		// Mutate in-place -> detected and persisted changed-only
		$mutableInvoice->total->amount = 4000;
		$pdo->statements = [];
		self::assertTrue($session2->flush());
		$updates = array_values(array_filter($pdo->statements, static fn (string $sql): bool => str_contains($sql, 'UPDATE')));
		self::assertCount(1, $updates);
		self::assertStringContainsString('amount', $updates[0]);
		self::assertStringNotContainsString('currency', $updates[0]);
		$confirmed->get('total', $mutableInvoice)->amount = 7777;
		self::assertSame(4000, $mutableInvoice->total->amount);
		self::assertSame(4000, $confirmed->get('total', $mutableInvoice)->amount);
		self::assertSame(['amount' => 4000, 'currency' => 'USD'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));
		self::assertTrue($session2->flush());
	}

	public function testAdoptionAttachmentPathSupportsStructuralBaselinesAndChangedOnlyWrites(): void
	{
		[$db, $registry, $pdo] = $this->makeInvoicesDatabase();
		$invoicesCol = $registry->getCollection('invoices');
		$schema = new RepresentationSchema($invoicesCol, ['id', new MutableTotal()]);
		$session = new Session($db, $registry);

		$dto = new MutableInvoiceDto();
		$dto->id = 1;
		$dto->total = new MutableMoney(1500, 'USD');
		$session->adopt($dto, $schema);

		// Equal replacement on adopted DTO -> no SQL
		$dto->total = new MutableMoney(1500, 'USD');
		$pdo->statements = [];
		self::assertTrue($session->flush());
		self::assertSame([], $pdo->statements);

		// In-place mutation on adopted DTO -> only amount updated
		$dto->total->amount = 3100;
		$pdo->statements = [];
		self::assertTrue($session->flush());
		$updates = array_values(array_filter($pdo->statements, static fn (string $sql): bool => str_contains($sql, 'UPDATE')));
		self::assertCount(1, $updates);
		self::assertStringContainsString('amount', $updates[0]);
		self::assertStringNotContainsString('currency', $updates[0]);
		self::assertSame(['amount' => 3100, 'currency' => 'USD'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));

		// Immediate second flush does not re-update
		$pdo->statements = [];
		self::assertTrue($session->flush());
		self::assertSame([], $pdo->statements);

		// Subsequent currency change updates only currency
		$dto->total->currency = 'EUR';
		$pdo->statements = [];
		self::assertTrue($session->flush());
		$updates = array_values(array_filter($pdo->statements, static fn (string $sql): bool => str_contains($sql, 'UPDATE')));
		self::assertCount(1, $updates);
		self::assertStringContainsString('currency', $updates[0]);
		self::assertStringNotContainsString('amount', $updates[0]);
		self::assertSame(['amount' => 3100, 'currency' => 'EUR'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));
	}

	public function testIncompleteManualLoadCannotAcceptAnEditAsConfirmedOrBorrowAnEarlierInput(): void
	{
		[$db, $registry, $pdo] = $this->makeInvoicesDatabase();
		$collection = $registry->getCollection('invoices');
		$session = new Session($db, $registry);
		$schema = new RepresentationSchema($collection, ['id', new Total()]);
		$dto = (object) ['id' => 1, 'total' => new Money(2800, 'USD')];
		$pdo->statements = [];
		foreach ([false, true] as $warm) {
			$record = $warm ? $session->load($collection, ['id' => 1, 'currency' => 'USD']) : null;

			try {
				$session->load($collection, ['id' => 1, 'amount' => 1500], $dto, $schema);
				self::fail('An incomplete baseline must not consume the supplied edit.');
			} catch (InvalidArgumentException $error) {
				self::assertStringContainsString('total', $error->getMessage());
				self::assertStringContainsString('currency', $error->getMessage());
			}
			self::assertSame((int) $warm, $session->recordStore->getRecords($collection)->count());
			self::assertFalse($record?->has('amount') ?? false);
			self::assertTrue($session->flush());
			self::assertSame([], $pdo->statements);
		}

		$session->load($collection, ['id' => 1, 'amount' => 1500, 'currency' => 'USD'], $dto, $schema);
		self::assertTrue($session->flush());
		self::assertSame(['amount' => 2800], $db->fetchOne('SELECT amount FROM invoices WHERE id = 1'));
	}

	public function testGroupedComputedIdentityIsUsedForUpdateAndConflictDetection(): void
	{
		[$db, $registry] = $this->makeInvoicesDatabase();
		$session = new Session($db, $registry);
		$number = new readonly class () extends Computed {
			public function name(): string
			{
				return 'number';
			}

			public function inputs(): array
			{
				return ['id'];
			}

			public function get(array $values): int
			{
				return $values['id'];
			}

			public function set(int $value): array
			{
				return ['id' => $value];
			}
		};
		$schema = new RepresentationSchema($registry->getCollection('invoices'), ['amount', new ObjectSelection('card', $number)]);
		$dto = (object) ['amount' => 2700, 'card' => ['number' => 1]];
		$session->update($dto, $schema);
		self::assertTrue($session->flush());
		self::assertSame(['amount' => 2700], $db->fetchOne('SELECT amount FROM invoices WHERE id = 1'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Conflicting identity');
		$session->update($dto, $schema)->identity(2);
	}

	public function testManualLoadAttachmentPathUsesConfirmedRowBaseline(): void
	{
		[$db, $registry, $pdo] = $this->makeInvoicesDatabase();
		$invoicesCol = $registry->getCollection('invoices');
		$schema = new RepresentationSchema($invoicesCol, ['id', new Total()]);
		$session = new Session($db, $registry);

		// Pre-edited DTO compared against confirmed row
		$edited = new InvoiceDto();
		$edited->id = 1;
		$edited->total = new Money(2800, 'USD');
		$session->load($invoicesCol, ['id' => 1, 'amount' => 1500, 'currency' => 'USD'], $edited, $schema);

		$pdo->statements = [];
		self::assertTrue($session->flush());
		$updates = array_values(array_filter($pdo->statements, static fn (string $sql): bool => str_contains($sql, 'UPDATE')));
		self::assertCount(1, $updates);
		self::assertStringContainsString('amount', $updates[0]);
		self::assertStringNotContainsString('currency', $updates[0]);
		self::assertSame(['amount' => 2800, 'currency' => 'USD'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));

		// Matching DTO on manual load -> no-op flush
		$session2 = new Session($db, $registry);
		$matching = new InvoiceDto();
		$matching->id = 1;
		$matching->total = new Money(2800, 'USD');
		$session2->load($invoicesCol, ['id' => 1, 'amount' => 2800, 'currency' => 'USD'], $matching, $schema);
		$pdo->statements = [];
		self::assertTrue($session2->flush());
		self::assertSame([], $pdo->statements);
	}

	public function testCreatedObjectsAttachAfterCommitAndSupportSubsequentComputedEdits(): void
	{
		[$db, $registry, $pdo] = $this->makeInvoicesDatabase();
		$invoicesCol = $registry->getCollection('invoices');
		$schema = new RepresentationSchema($invoicesCol, ['id', new Total()]);
		$session = new Session($db, $registry);

		$created = new InvoiceDto();
		$created->total = new Money(1900, 'BRL');
		$session->create($created, $schema);
		self::assertTrue($session->flush());

		self::assertGreaterThan(1, $created->id);
		self::assertEquals(new Money(1900, 'BRL'), $created->total);
		self::assertSame(['amount' => 1900, 'currency' => 'BRL'], $db->fetchOne("SELECT amount, currency FROM invoices WHERE id = {$created->id}"));

		// Immediate flush after create is a no-op
		$pdo->statements = [];
		self::assertTrue($session->flush());
		self::assertSame([], $pdo->statements);

		// Subsequent edit on post-commit attached object persists changed-only
		$created->total = new Money(2400, 'BRL');
		$pdo->statements = [];
		self::assertTrue($session->flush());
		$updates = array_values(array_filter($pdo->statements, static fn (string $sql): bool => str_contains($sql, 'UPDATE')));
		self::assertCount(1, $updates);
		self::assertStringContainsString('amount', $updates[0]);
		self::assertStringNotContainsString('currency', $updates[0]);
		self::assertSame(['amount' => 2400, 'currency' => 'BRL'], $db->fetchOne("SELECT amount, currency FROM invoices WHERE id = {$created->id}"));
	}

	public function testStaleComputedDoesNotClobberSiblingEditsAndConflictingEditsFailBeforeSql(): void
	{
		[$db, $registry, $pdo] = $this->makeInvoicesDatabase();
		$invoicesCol = $registry->getCollection('invoices');
		$runtime = DataRuntime::fromDatabase($db);
		$session = $runtime->session();

		$setCalls = (object) ['count' => 0];
		$query = $runtime->query($invoicesCol)->select('id', 'amount', 'currency', new Total($setCalls));
		$invoice = $query->to(FullInvoiceDto::class)->writable($session)->fetchOne(1);

		// Edit sibling field only: stale total (1500) must NOT clobber amount (3000), and post-commit refreshes total!
		$invoice->amount = 3000;
		self::assertTrue($session->flush());
		self::assertSame(0, $setCalls->count);
		self::assertSame(['amount' => 3000, 'currency' => 'USD'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));
		self::assertEquals(new Money(3000, 'USD'), $invoice->total);

		// Conflicting edit: amount=4000 vs total=Money(2500, 'USD') fails BEFORE SQL
		$pdo->statements = [];
		$invoice->amount = 4000;
		$invoice->total = new Money(2500, 'USD');

		try {
			$session->flush();
			self::fail('Expected sync conflict on amount.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('Sync conflict', $error->getMessage());
			self::assertSame([], $pdo->statements);
		}

		// Conflicting edit on unchanged computed component: currency='EUR' vs edited total=Money(2500, 'USD')
		$invoice->amount = 3000;
		$invoice->currency = 'EUR';
		$invoice->total = new Money(2500, 'USD');
		$pdo->statements = [];

		try {
			$session->flush();
			self::fail('Expected sync conflict on currency.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('Sync conflict', $error->getMessage());
			self::assertSame([], $pdo->statements);
		}

		// Agreeing edits succeed cleanly
		$invoice->amount = 2500;
		$invoice->currency = 'EUR';
		$invoice->total = new Money(2500, 'EUR');
		self::assertTrue($session->flush());
		self::assertSame(['amount' => 2500, 'currency' => 'EUR'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));
	}

	public function testDeclaredOutputsPermissionsAndReadOnlyFieldsAreValidatedBeforeSql(): void
	{
		[$db, $registry, $pdo] = $this->makeInvoicesDatabase(withPolicies: true);
		$invoicesCol = $registry->getCollection('invoices');

		// Undeclared output rejected before SQL
		$session = new Session($db, $registry);
		$dto = (object) ['id' => 1, 'total' => new Money(1500, 'USD')];
		$badSchema = new RepresentationSchema($invoicesCol, ['id', new UndeclaredOutputTotal()]);
		$pdo->statements = [];

		try {
			$session->adopt($dto, $badSchema);
			self::fail('Adoption must validate the unconfirmed setter baseline.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString('undeclared output', $error->getMessage());
			self::assertSame([], $pdo->statements);
		}

		// A confirmed row supplies its own baseline. The edited setter is checked at sync.
		$session->load($invoicesCol, ['id' => 1, 'amount' => 1500, 'currency' => 'USD'], $dto, $badSchema);
		$dto->total = new Money(2000, 'USD');
		$pdo->statements = [];

		try {
			$session->flush();
			self::fail('Expected InvalidSchemaException for undeclared output.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString('undeclared output', $error->getMessage());
			self::assertSame([], $pdo->statements);
		}

		// Write permission policy: only amount is writable (currency denied)
		$runtime = DataRuntime::fromDatabase($db)->forUser((object) ['writable' => ['amount']]);
		$authSession = $runtime->session();
		$invoice = $runtime->query($invoicesCol)
			->select('id', new Total())
			->to(InvoiceDto::class)
			->writable($authSession)
			->fetchOne(1);

		// Changing ONLY amount succeeds because changed-only never submits currency
		$invoice->total = new Money(2200, 'USD');
		self::assertTrue($authSession->flush());
		self::assertSame(['amount' => 2200, 'currency' => 'USD'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));

		// Changing currency fails write authorization BEFORE SQL
		$invoice->total = new Money(2200, 'EUR');
		$pdo->statements = [];

		try {
			$authSession->flush();
			self::fail('Expected AccessDeniedException when currency write is denied.');
		} catch (AccessDeniedException) {
			self::assertSame([], $pdo->statements);
		}

		// Read-only exposed relation field in writable Computed fails BEFORE SQL
		$defs = new Definitions();
		$orders = $defs->collection('orders')->primaryKey('id');
		$orders->field('id', 'int');
		$products = $defs->collection('products')->primaryKey('id');
		$products->field('id', 'int');
		$products->field('name', 'string');
		$items = $defs->collection('order_items')->primaryKey('orderId', 'productId', 'slot');
		$items->field('orderId', 'int')->column('order_id');
		$items->field('productId', 'int')->column('product_id');
		$items->field('slot', 'int');
		$items->field('quantity', 'int')->column('qty');
		$orders->manyToMany('products', 'products')
			->innerKey('id')->outerKey('id')
			->through('order_items')->innerKey('orderId')->outerKey('productId')
			->expose('quantity', writable: false);
		$roRegistry = $defs->build();

		$db->sql('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql('CREATE TABLE order_items (order_id INTEGER, product_id INTEGER, slot INTEGER, qty INTEGER, PRIMARY KEY (order_id, product_id, slot))');
		$db->sql('INSERT INTO orders VALUES (1)');
		$db->sql("INSERT INTO products VALUES (10, 'Keyboard')");
		$db->sql('INSERT INTO order_items VALUES (1, 10, 1, 2)');

		$roRuntime = DataRuntime::fromDatabase($db);
		$roSession = $roRuntime->session();
		$ordersQuery = $roRuntime->query($roRegistry->getCollection('orders'))->select('id');
		$ordersQuery->products->select('name', new WritableQuantity());
		$order = $ordersQuery->to(stdClass::class)->writable($roSession)->fetchOne(1);
		$order->products[0]->qtyBox = 9;
		$pdo->statements = [];

		try {
			$roSession->flush();
			self::fail('Expected RuntimeException for read-only computed output.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('read-only field', $error->getMessage());
			self::assertSame([], $pdo->statements);
		}
	}

	public function testRollbackAndLateLocalEditsPreservePendingChangesAndConfirmedPublication(): void
	{
		[$db, $registry] = $this->makeInvoicesDatabase();
		$invoicesCol = $registry->getCollection('invoices');
		$runtime = DataRuntime::fromDatabase($db);
		$session = $runtime->session();

		$invoice = $runtime->query($invoicesCol)
			->select('id', new Total())
			->to(InvoiceDto::class)
			->writable($session)
			->fetchOne(1);

		// Rollback preserves pending edit and baseline for retry
		$invoice->total = new Money(2600, 'USD');
		self::assertFalse($session->flush(forceRollback: true));
		self::assertEquals(new Money(2600, 'USD'), $invoice->total);
		self::assertSame(['amount' => 1500, 'currency' => 'USD'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));

		// Late local edit made after sync capture is preserved on commit and persisted on next flush
		$didLateEdit = false;
		$session->on(SyncHook::After, static function () use ($invoice, &$didLateEdit): void {
			if (! $didLateEdit) {
				$didLateEdit = true;
				$invoice->total = new Money(9999, 'USD');
			}
		});

		self::assertTrue($session->flush());
		self::assertSame(['amount' => 2600, 'currency' => 'USD'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));
		self::assertEquals(new Money(9999, 'USD'), $invoice->total);
		self::assertTrue($session->getLastReconciliation()->hasIssueFor($invoice, 'total', ReconciliationIssueKind::LateLocalEdit));

		// Next flush persists the preserved late edit
		self::assertTrue($session->flush());
		self::assertSame(['amount' => 9999, 'currency' => 'USD'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));
	}

	public function testGroupedWritableComputedPersistsAndReconciles(): void
	{
		[$db, $registry] = $this->makeInvoicesDatabase();
		$invoicesCol = $registry->getCollection('invoices');
		$runtime = DataRuntime::fromDatabase($db);
		$session = $runtime->session();

		$invoice = $runtime->query($invoicesCol)
			->select('id', new ObjectSelection('billing', new Total()))
			->to(stdClass::class)
			->writable($session)
			->fetchOne(1);

		self::assertEquals(new Money(1500, 'USD'), $invoice->billing->total);
		$invoice->billing->total = new Money(3300, 'USD');
		self::assertTrue($session->flush());
		self::assertSame(['amount' => 3300, 'currency' => 'USD'], $db->fetchOne('SELECT amount, currency FROM invoices WHERE id = 1'));
		self::assertTrue($session->flush());
	}

	/** @return array{Database, Registry, PDO} */
	private function makeInvoicesDatabase(bool $withPolicies = false): array
	{
		$defs = new Definitions();
		$invoices = $defs->collection('invoices')->primaryKey('id');
		$invoices->field('id', 'int');
		$invoices->field('amount', 'int');
		$invoices->field('currency', 'string');
		if ($withPolicies) {
			$invoices->policy(InvoiceWritePolicy::class);
		}
		$registry = $defs->build();

		$pdo = new class ('sqlite::memory:') extends PDO {
			/** @var list<string> */
			public array $statements = [];

			public function prepare(string $query, array $options = []): PDOStatement|false
			{
				$this->statements[] = $query;

				return parent::prepare($query, $options);
			}
		};
		$db = Database::fromPdo($pdo);
		$db->sql('CREATE TABLE invoices (id INTEGER PRIMARY KEY AUTOINCREMENT, amount INTEGER NOT NULL, currency TEXT NOT NULL)');
		$db->sql("INSERT INTO invoices (id, amount, currency) VALUES (1, 1500, 'USD')");

		return [$db, $registry, $pdo];
	}
}

final readonly class Money
{
	public function __construct(
		public int $amount,
		public string $currency,
	) {
	}
}

final class MutableMoney
{
	public function __construct(
		public int $amount,
		public string $currency,
	) {
	}
}

final readonly class MoneyBox
{
	public function __construct(public MutableMoney $money)
	{
	}
}

final readonly class BoxedTotal extends Computed
{
	public function name(): string
	{
		return 'total';
	}

	public function inputs(): array
	{
		return ['amount', 'currency'];
	}

	public function get(array $values): MoneyBox
	{
		return new MoneyBox(new MutableMoney($values['amount'], $values['currency']));
	}

	/** @return array<string, mixed> */
	public function set(MoneyBox $box): array
	{
		return ['amount' => $box->money->amount, 'currency' => $box->money->currency];
	}
}

final class InvoiceDto
{
	public int $id;
	public Money $total;
}

final class MutableInvoiceDto
{
	public int $id;
	public MutableMoney $total;
}

final class FullInvoiceDto
{
	public int $id;
	public int $amount;
	public string $currency;
	public Money $total;
}

final readonly class Total extends Computed
{
	public function __construct(private ?stdClass $setCalls = null)
	{
	}

	public function name(): string
	{
		return 'total';
	}

	public function inputs(): array
	{
		return ['amount', 'currency'];
	}

	public function get(array $values): Money
	{
		return new Money($values['amount'], $values['currency']);
	}

	/** @return array<string, mixed> */
	public function set(Money $money): array
	{
		if ($this->setCalls !== null) {
			++$this->setCalls->count;
		}

		return [
			'amount' => $money->amount,
			'currency' => $money->currency,
		];
	}
}

final readonly class MutableTotal extends Computed
{
	public function name(): string
	{
		return 'total';
	}

	public function inputs(): array
	{
		return ['amount', 'currency'];
	}

	public function get(array $values): MutableMoney
	{
		return new MutableMoney($values['amount'], $values['currency']);
	}

	/** @return array<string, mixed> */
	public function set(MutableMoney $money): array
	{
		return [
			'amount' => $money->amount,
			'currency' => $money->currency,
		];
	}
}

final readonly class UndeclaredOutputTotal extends Computed
{
	public function name(): string
	{
		return 'total';
	}

	public function inputs(): array
	{
		return ['amount', 'currency'];
	}

	public function outputs(): array
	{
		return ['amount'];
	}

	public function get(array $values): Money
	{
		return new Money($values['amount'], $values['currency']);
	}

	/** @return array<string, mixed> */
	public function set(Money $money): array
	{
		return [
			'amount' => $money->amount,
			'currency' => $money->currency,
		];
	}
}

final class InvoiceWritePolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return true;
	}

	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function update(OperationContext $context): bool
	{
		return true;
	}

	public function writableFields(OperationContext $context): array
	{
		return is_object($context->user) && isset($context->user->writable) ? $context->user->writable : ['*'];
	}
}

final readonly class WritableQuantity extends Computed
{
	public function name(): string
	{
		return 'qtyBox';
	}

	public function inputs(): array
	{
		return ['quantity'];
	}

	public function get(array $values): int
	{
		return $values['quantity'];
	}

	/** @return array<string, mixed> */
	public function set(int $value): array
	{
		return ['quantity' => $value];
	}
}
