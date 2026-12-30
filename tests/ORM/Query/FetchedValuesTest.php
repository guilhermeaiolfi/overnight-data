<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Query;

use Closure;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\Exception\MappingException;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\ObjectSelection;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class FetchedValuesTest extends TestCase
{
	public function testSharedCustomerKeepsDistinctMappedObjectsAndOneConfirmedIdentity(): void
	{
		[$query, $session, $db] = $this->fixture();
		$db->exec('UPDATE orders SET customer_id = 10 WHERE id = 2');
		$query->select('id')->orderBy($query->id->asc());
		$query->customer->select('code', 'details');
		[$first, $second, $third] = $query->to(stdClass::class)->writable($session)->fetchAll();

		self::assertNull($third->customer);
		self::assertNotSame($first->customer, $second->customer);
		$record = $session->representations->getRecord($first->customer);
		self::assertSame($record, $session->representations->getRecord($second->customer));
		self::assertSame('{"info":{}}', $record->get('details'));
		$firstView = $session->representations->getRepresentation($first->customer);
		$secondView = $session->representations->getRepresentation($second->customer);
		$info = $firstView->get('details')['info'];
		self::assertInstanceOf(stdClass::class, $info);
		self::assertSame($info, $firstView->get('details')['info']);
		self::assertNotSame($info, $secondView->get('details')['info']);
		self::assertSame('009', $session->representations->getRepresentation($first->customer)->get('code'));
		self::assertSame('009', $session->representations->getRepresentation($second->customer)->get('code'));

		$first->customer->code = '010';
		self::assertTrue($session->flush());
		self::assertSame('010', $second->customer->code);
		self::assertSame(['code' => '010'], $db->fetchRow('SELECT code FROM customers WHERE id = 10'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testDisplayGetterPreservesWritableCode(bool $explicit): void
	{
		[$query, $session, $db] = $this->fixture();
		$query->select(...($explicit ? ['id', 'code'] : ['code']));
		$order = $query->to(OrderLabel::class)->writable($session)->fetchOne(1);
		$tracked = $session->representations->getRepresentation($order);
		self::assertSame('007', $tracked->getRootRecord()->get('code'));
		self::assertSame(['id' => 1], $tracked->getRootRecord()->getKey()?->getValues());
		self::assertSame('REF-007', $order->getCode());
		self::assertSame('007', $tracked->getValues()['code']);
		if (! $explicit) {
			self::assertArrayNotHasKey('id', $tracked->getValues());
		}

		self::assertTrue($session->flush());
		self::assertSame([], $db->sql->fetchAll('SELECT * FROM updates'));
		self::assertSame('007', $tracked->getRootRecord()->get('code'));
		$order->code = '009';
		self::assertTrue($session->flush());
		self::assertTrue($session->flush());
		self::assertSame([['id' => 1, 'code' => '009']], $db->sql->fetchAll('SELECT * FROM updates'));
	}

	#[TestWith([NumericOrder::class])]
	#[TestWith([PrefixedOrder::class])]
	public function testLossyMappingCannotBecomeAWritableObservation(string $class): void
	{
		[$query, $session, $db] = $this->fixture();

		try {
			$query->select('code')->to($class)->writable($session)->fetchOne(1);
			self::fail('A lossy mapping must be rejected.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('reversible', $error->getMessage());
		}

		self::assertSame([], $session->recordStore->query($query->getCollection())->getAll());
		self::assertTrue($session->flush());
		self::assertSame([], $db->sql->fetchAll('SELECT * FROM updates'));
	}

	public function testDirectAliasesKeepFetchedIdentity(): void
	{
		[$query, $session, $db] = $this->fixture();
		$query->select($query->id->as('number'), $query->code->as('label'));
		[$order] = $query->orderBy($query->id->asc())->to(OrderSummary::class)->writable($session)->fetchAll();
		$tracked = $session->representations->getRepresentation($order);
		self::assertTrue($tracked->has('number'));
		self::assertSame(1, $tracked->get('number'));
		self::assertTrue($tracked->has('label'));
		self::assertSame('007', $tracked->get('label'));
		self::assertSame(['number' => 1, 'label' => '007'], $tracked->getValues());
		self::assertSame(['id' => 1, 'code' => '007'], $tracked->getRootRecord()->getFields());
		self::assertNull($session->recordStore->find($query->getCollection()->getKey(101)));

		$order->label = 'replacement';
		self::assertTrue($session->flush());
		self::assertSame([['id' => 1, 'code' => 'replacement']], $db->sql->fetchAll('SELECT * FROM updates'));
	}

	public function testGroupedFlatSourceDistinguishesNullableFieldFromMissingOwner(): void
	{
		[$query, $session, $db] = $this->fixture();
		$query->select(new ObjectSelection('info', number: 'id', label: 'customer.code'));
		[$one, $two, $three] = $query->orderBy($query->id->asc())->to(GroupedOrder::class)->writable($session)->fetchAll();

		$first = $session->representations->getRepresentation($one);
		self::assertSame(['id' => 1], $first->getRootRecord()->getKey()?->getValues());
		self::assertSame(['info.number' => 1, 'info.label' => '009'], $first->getValues());
		self::assertSame('009', $first->getSource('customer')->get('code'));
		$second = $session->representations->getRepresentation($two);
		self::assertNull($second->getValues()['info.label']);
		self::assertArrayHasKey('code', $second->getSource('customer')->getFields());
		self::assertNull($second->getSource('customer')->get('code'));
		self::assertNull($three->info->label);
		self::assertTrue($first->has('info.label'));
		self::assertSame('009', $first->get('info.label'));
		self::assertTrue($second->has('info.label'));
		self::assertNull($second->get('info.label'));
		self::assertTrue($session->representations->getRepresentation($three)->has('info.label'));
		self::assertNull($session->representations->getRepresentation($three)->get('info.label'));
		self::assertNull($session->representations->getRepresentation($three)->getSource('customer'));

		self::assertTrue($session->flush());
		$two->info->label = 'new';
		self::assertTrue($session->flush());
		self::assertSame([['code' => '009'], ['code' => 'new']], $db->sql->fetchAll('SELECT code FROM customers ORDER BY id'));
		self::assertSame([], $db->sql->fetchAll('SELECT * FROM updates'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testNestedAndFlatBindingsShareTheUnmodifiedCustomer(bool $separate): void
	{
		[$query, $session, $db] = $this->fixture();
		$customer = $query->customer;
		$query->select($customer->code->as('customerCode'));
		$customer->select($customer->id->as('number'), $customer->code->as('label'));
		$separate ? $customer->separate() : $customer->join();

		$order = $query->to(OrderWithCustomer::class)->writable($session)->fetchOne(1);
		$parent = $session->representations->getRepresentation($order);
		$child = $session->representations->getRepresentation($order->customer);
		self::assertSame($parent->getSource('customer'), $child->getRootRecord());
		self::assertSame(['id' => 10], $child->getRootRecord()->getKey()?->getValues());
		self::assertSame('009', $child->getRootRecord()->get('code'));
		self::assertSame('009', $parent->getValues()['customerCode']);
		self::assertSame(['number' => 10, 'label' => '009'], $child->getValues());
		$order->customer->label = '010';
		self::assertTrue($session->flush());
		self::assertSame(['code' => '010'], $db->fetchRow('SELECT code FROM customers WHERE id = 10'));
		self::assertSame('010', $order->customerCode);
	}

	public function testFailedMappingDoesNotPublishAnySourceOrChangeAnEarlierBaseline(): void
	{
		[$query, $session, $db] = $this->fixture();
		$query->select('code')->to(OrderLabel::class)->writable($session);
		$order = $query->fetchOne(1);
		$tracked = $session->representations->getRepresentation($order);
		$order->code = 'pending';
		$db->exec("UPDATE orders SET external_code = 'fresh' WHERE id = 1");
		$db->exec("UPDATE orders SET external_code = 'reject' WHERE id = 3");

		$duringMapping = [];
		OrderLabel::$observe = static function () use (&$duringMapping, $tracked): void {
			$duringMapping[] = $tracked->getRootRecord()->get('code');
		};

		try {
			$query->orderBy($query->id->asc())->fetchAll();
			self::fail('The last DTO should reject its code.');
		} catch (MappingException $error) {
			self::assertSame('Rejected code', $error->getPrevious()?->getMessage());
		} finally {
			OrderLabel::$observe = null;
		}
		self::assertSame(['007', '007', '007'], $duringMapping);
		self::assertSame([$tracked->getRootRecord()], $session->recordStore->query($query->getCollection())->getAll());
		self::assertSame('007', $tracked->getRootRecord()->get('code'));
		self::assertSame(['code' => '007'], $tracked->getValues());
		self::assertSame('pending', $order->code);
	}

	/** @return array{SelectQuery, Session, SqliteMemoryHarness} */
	private function fixture(): array
	{
		$definitions = new Definitions();
		$orders = $definitions->collection('orders')->primaryKey('id');
		$orders->field('id', 'int');
		$orders->field('code', 'string')->column('external_code');
		$orders->field('customerId', 'int')->column('customer_id');
		$orders->belongsTo('customer', 'customers')->innerKey('customerId')->outerKey('id');
		$customers = $definitions->collection('customers')->primaryKey('id');
		$customers->field('id', 'int');
		$customers->field('code', 'string');
		$customers->field('details', 'json');
		$registry = $definitions->build();

		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, external_code TEXT, customer_id INTEGER)');
		$db->exec('CREATE TABLE customers (id INTEGER PRIMARY KEY, code TEXT, details TEXT)');
		$db->exec('CREATE TABLE updates (id INTEGER, code TEXT)');
		$db->exec('CREATE TRIGGER audit AFTER UPDATE ON orders BEGIN INSERT INTO updates VALUES (NEW.id, NEW.external_code); END');
		$db->exec("INSERT INTO orders VALUES (1, '007', 10), (2, '008', 11), (3, '009', NULL)");
		$db->exec("INSERT INTO customers VALUES (10, '009', '{\"info\":{}}'), (11, NULL, '{}')");
		$session = $db->database->session($registry);

		return [$session->query($registry->getCollection('orders')), $session, $db];
	}
}

final class OrderLabel
{
	public static ?Closure $observe = null;
	public string $code;

	public function __construct(string $code)
	{
		if (self::$observe !== null) {
			(self::$observe)();
		}
		if ($code === 'reject') {
			throw new RuntimeException('Rejected code');
		}
		$this->code = $code;
	}

	public function getCode(): string
	{
		return 'REF-' . $this->code;
	}
}

final class PrefixedOrder
{
	public function __construct(public string $code)
	{
		$this->code = 'REF-' . $code;
	}
}

final class NumericOrder
{
	public int $code;
}

final class OrderSummary
{
	public ?string $label;
	public int $number;
}

final class GroupedOrder
{
	public OrderSummary $info;
}

final class OrderWithCustomer
{
	public string $customerCode;
	public OrderSummary $customer;
}
