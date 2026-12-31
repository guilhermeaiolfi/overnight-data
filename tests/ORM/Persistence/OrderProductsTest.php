<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\Attribute\MapCollection;
use ON\Data\Mapper\Attribute\MapFrom;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\Computed;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class OrderProductsTest extends TestCase
{
	#[TestWith([true])]
	#[TestWith([false])]
	public function testConstructorCanReorderRepeatedProductsWithoutMovingTheirSources(bool $single): void
	{
		[$orders, $session, $db] = $this->fixture(writable: true);
		$orders->select('id')->to(SortedOrder::class)->writable($session);
		$orders->products->select('name', 'quantity');
		$order = $single ? $orders->fetchOne(1) : $orders->fetchAll()[0];
		self::assertSame([5, 2], array_column($order->products, 'quantity'));
		[$first, $second] = $order->products;
		$product = $session->representations->getRecord($first);
		self::assertSame($product, $session->representations->getRecord($second));
		$firstRep = $session->representations->getRepresentation($first);
		$secondRep = $session->representations->getRepresentation($second);
		self::assertFalse($product->has('quantity'));
		self::assertTrue($firstRep->has('quantity'));
		self::assertTrue($secondRep->has('quantity'));
		self::assertSame(5, $firstRep->get('quantity'));
		self::assertSame(2, $secondRep->get('quantity'));
		$order->products[0]->quantity = 99;
		self::assertTrue($session->flush());
		self::assertSame(5, $firstRep->get('quantity'));
		self::assertSame(99, $session->representations->getRepresentation($first)->get('quantity'));
		self::assertSame(2, $secondRep->get('quantity'));
		self::assertSame([2, 99], array_column($db->fetchAll('SELECT qty FROM order_items WHERE order_id=1 ORDER BY slot'), 'qty'));
	}

	public function testParentConstructorCannotChangeAMappedChildBeforeAttachment(): void
	{
		[$orders, $session] = $this->fixture(writable: true);
		$orders->products->select('name', 'quantity');

		try {
			$orders->to(EditingOrder::class)->writable($session)->fetchOne(1);
			self::fail('The final child value must still match the fetched quantity.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString("Writable field 'quantity' changed during mapping", $error->getMessage());
		}
		self::assertSame([], $session->recordStore->query($orders->getCollection())->getAll());
		self::assertSame([], $session->recordStore->query($orders->products->getCollection())->getAll());
	}

	#[TestWith([CopyingOrder::class])]
	#[TestWith([FilteringOrder::class])]
	#[TestWith([DuplicatingOrder::class])]
	public function testConstructorMustKeepEveryMappedItemExactlyOnce(string $class): void
	{
		[$orders, $session] = $this->fixture(writable: true);
		$orders->products->select('name', 'quantity');

		try {
			$orders->to($class)->writable($session)->fetchOne(1);
			self::fail('Changing the mapped set must fail tracking.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('products', $error->getMessage());
		}
		self::assertSame([], $session->recordStore->query($orders->getCollection())->getAll());
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testPromotedChildrenAreReadOnlyBeforeExecution(bool $empty): void
	{
		[$orders, $session, , $pdo] = $this->fixture();
		$maker = $orders->products->hidden()->manufacturer;
		$maker->select('name');
		if ($empty) {
			$maker->where($maker->id->eq(-1));
		}
		$schema = $orders->getRepresentationSchema();
		self::assertTrue($schema->hasRelation('products'));
		$before = $pdo->prepared;
		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('Read-only');

		try {
			$orders->to(stdClass::class)->writable($session)->fetchOne(1);
		} finally {
			self::assertSame($before, $pdo->prepared);
		}
	}

	public function testInvalidEmptyCollectionFailsWhileTracking(): void
	{
		[$orders, $session] = $this->fixture();
		$orders->products->select('name')->offset(4)->limit(1);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('array or null');

		try {
			$orders->to(InvalidEmptyOrder::class)->writable($session)->fetchOne(1);
		} finally {
			self::assertSame([], $session->recordStore->query($orders->getCollection())->getAll());
		}
	}

	#[TestWith([false, false])]
	#[TestWith([true, false])]
	#[TestWith([false, true])]
	#[TestWith([true, true])]
	public function testWindowInputsRespectItemBoundaries(bool $partition, bool $aggregate): void
	{
		[$orders] = $this->fixture();
		$products = $orders->products;
		$input = $aggregate ? $products->quantity->sum() : $products->quantity;
		$rank = x()->fn()->rowNumber()->over(
			partitionBy: $partition ? $input : null,
			orderBy: $partition ? null : $input->desc(),
		);
		($aggregate ? $products : $orders)->select('id', $rank->as('r'));
		$this->expectException(UnsupportedQueryException::class);
		$orders->fetchAll();
	}

	public function testAnExposedPredicateCannotMatchAnOutOfScopeProduct(): void
	{
		[$orders, , $db] = $this->fixture();
		$source = $orders->getCollection();
		$products = $source->getRegistry()->getCollection('products');
		$scope = new Scope('hidden', static fn ($product) => $product->field('id')->gt(10));
		$query = DataRuntime::fromDatabase($db)->withScopes(ScopeSet::empty()->with($products, $scope))->query($source);
		$query->select('id')->where($query->products->quantity->eq(5));
		self::assertSame([], $query->fetchAll());
	}

	public function testNestedAggregateCannotCollapseTwoItemsIntoOneExpression(): void
	{
		[$orders] = $this->fixture();
		$products = $orders->products;
		$products->select('name', x()->add($products->quantity->sum(), 1)->as('total'));
		$this->expectException(UnsupportedQueryException::class);
		$orders->fetchOne(1);
	}

	public function testLoadCannotTrackAnAliasedProjectionOrPublishItsFields(): void
	{
		[$orders, $session] = $this->fixture();
		$orders->relation('products', 'few')->select('name');
		$this->expectException(InvalidSchemaException::class);

		try {
			$session->load($orders->getCollection(), ['id' => 1], (object) ['id' => 1], $orders->getRepresentationSchema());
		} finally {
			self::assertSame([], $session->recordStore->query($orders->getCollection())->getAll());
		}
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testItemFieldsCannotBeFlattenedOntoAnOrder(bool $expression): void
	{
		[$orders] = $this->fixture();
		$quantity = $orders->products->quantity;
		$orders->select('id', ($expression ? x()->add($quantity, 1) : $quantity)->as('amount'));
		$this->expectException(UnsupportedQueryException::class);
		$orders->fetchAll();
	}

	public function testUnkeyedRelationCannotCollapseItemsWithAnAggregate(): void
	{
		[$orders] = $this->fixture(keyed: false);
		$orders->products->select('name', $orders->products->id->count()->as('total'));
		$this->expectException(UnsupportedQueryException::class);
		$orders->fetchAll();
	}

	public function testRelationAliasCannotHideAnExposedField(): void
	{
		[$orders] = $this->fixture();
		$this->expectException(RelationSelectionException::class);
		$orders->products->relation('manufacturer', as: 'quantity');
	}

	#[TestWith(['product'])]
	#[TestWith(['sku'])]
	#[TestWith([null])]
	public function testExposedFieldsInConditionsSortsAndExpressions(?string $link): void
	{
		[$orders, $session] = $this->fixture($link);
		$products = $orders->products;
		$products->select('name', x()->add($products->quantity, 1)->as('next.qty'));
		$products->orderBy($products->quantity->desc());
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertSame([6, 3], array_column(array_column($order->products, 'next'), 'qty'));
		self::assertSame(['name', 'next'], array_keys(get_object_vars($order->products[0])));
		self::assertTrue($session->flush());
		$products->limit(1);
		self::assertSame([6], array_column(array_column($orders->fetchOne(1)->products, 'next'), 'qty'));
		$products->where($products->quantity->lt(5));
		self::assertSame([3], array_column(array_column($orders->fetchOne(1)->products, 'next'), 'qty'));
	}

	public function testExposedFieldsUseIndependentSourcesOnRootAndRelationAliases(): void
	{
		[$orders] = $this->fixture();
		$a = $orders->relation('products', 'few');
		$b = $orders->relation('products', 'many');
		$a->select('quantity')->where($a->quantity->lt(4));
		$b->select('quantity')->where($b->quantity->gt(4));
		$orders->where($orders->products->quantity->eq(5));
		self::assertSame([['id' => 1, 'few' => [['quantity' => 2]], 'many' => [['quantity' => 5]]]], $orders->fetchAll());
	}

	public function testSharedDestinationKeepsSeparateItemObjectsAndFlatValues(): void
	{
		[$orders, $session] = $this->fixture(writable: true);
		$products = $orders->products;
		$products->select('name', 'quantity', $products->manufacturer->name->as('maker'));
		$orders->to(stdClass::class)->writable($session);
		[$first, $second] = $orders->fetchAll();
		[$a, $b] = $first->products;
		$c = $second->products[0];
		self::assertNotSame($a, $b);
		self::assertSame([2, 5, 8], array_column([$a, $b, $c], 'quantity'));
		self::assertSame(['Acme', 'Acme', 'Acme'], array_column([$a, $b, $c], 'maker'));
		$tracker = $session->representations;
		self::assertSame($tracker->getRecord($a), $tracker->getRecord($c));
		self::assertNotSame($tracker->getRepresentation($a)->getOccurrence(), $tracker->getRepresentation($b)->getOccurrence());
		$registry = $orders->getCollection()->getRegistry();
		foreach (['orders' => 2, 'products' => 1, 'manufacturers' => 1, 'order_items' => 3] as $name => $count) {
			self::assertCount($count, $session->recordStore->query($registry->getCollection($name))->getAll());
		}
	}

	public function testNameOnlyCountsItemsAndPagesPerOrder(): void
	{
		[$orders] = $this->fixture();
		$orders->products->select('name');
		$item = $orders->getRepresentationSchema()->getRelation('products')->getRelatedSchema();
		self::assertSame(['name' => $item->getField('name')], $item->getNodes());
		self::assertSame(['orderId', 'productId', 'slot'], $item->getSource([])->getCollection()->getPrimaryKey());
		self::assertSame([], $item->getSource([])->getFields());
		self::assertFalse($item->getSource([])->isRepresented());
		self::assertTrue($item->getSource(['product'])->isRepresented());
		self::assertSame(['id'], array_keys($item->getFields(public: false)));
		self::assertFalse($item->hasPath('slot'));
		$product = ['name' => 'Keyboard'];
		self::assertSame([[$product, $product], [$product]], array_column($orders->fetchAll(), 'products'));
		$orders->products->offset(1)->limit(1);
		self::assertSame([[$product], []], array_column($orders->fetchAll(), 'products'));
	}

	#[TestWith([['slot' => 7]])]
	#[TestWith([['slot' => 7, 'orderId' => 1, 'productId' => 10]])]
	public function testAdoptionDoesNotInferAnItemFromUnselectedProperties(array $extra): void
	{
		[$orders, $session] = $this->fixture();
		$orders->select('id');
		$orders->products->select('id', 'name');
		$schema = $orders->getRepresentationSchema();
		$product = (object) (['id' => 10, 'name' => 'Keyboard'] + $extra);
		$order = (object) ['id' => 1, 'products' => [$product]];
		$session->adopt($order, $schema);

		$items = $schema->getRelation('products')->getOccurrenceSource()->getCollection();
		self::assertSame([], $session->recordStore->query($items)->getAll());
		self::assertSame('products', $session->representations->getRecord($product)->collection->getName());
	}

	public function testUnselectedProductFieldCanShareANameWithAnItemKey(): void
	{
		[$orders, $session, $db] = $this->fixture();
		$orders->products->select('name');
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		$product = (object) ['name' => 'Mouse', 'slot' => 42];
		$order->products[] = $product;
		self::assertTrue($session->flush());
		self::assertSame(['slot' => 42], $db->fetchOne("SELECT slot FROM products WHERE name='Mouse'"));
		$product->slot = 43;
		self::assertTrue($session->flush());
		self::assertSame(['slot' => 43], $db->fetchOne("SELECT slot FROM products WHERE name='Mouse'"));
		self::assertSame(['slot' => 3], $db->fetchOne('SELECT slot FROM order_items WHERE product_id <> 10'));
	}

	public function testAttachCanReuseAStandaloneProductWhenNoItemIdentityIsNeeded(): void
	{
		[$orders, $session, $db] = $this->fixture(keyed: false, unique: true);
		$db->sql('DELETE FROM order_items WHERE order_id = 1');
		$orders->products->select('name');
		$products = $orders->getRepresentationSchema()->getRelation('products')->getRelatedSchema()->getCollection();
		$product = $session->query($products)->select('name')->to(stdClass::class)->writable($session)->fetchOne(10);
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		$session->relation($order, 'products')->attach(10);
		self::assertTrue($session->flush());
		self::assertSame([$product], $order->products);
		self::assertTrue($session->flush());
		self::assertSame([['product_id' => 10]], $db->fetchAll('SELECT product_id FROM order_items WHERE order_id=1'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testAttachingAnObservedUniqueEndpointPreservesItsKeylessRow(bool $filtered): void
	{
		[$orders, $session, $db] = $this->fixture(keyed: false, unique: true);
		$orders->products->select('name');
		if ($filtered) {
			$orders->products->where($orders->products->id->eq(10));
		}
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		$product = $order->products[0];
		$changes = $db->fetchOne('SELECT total_changes() AS n');
		$session->relation($order, 'products')->attach(10);
		self::assertTrue($session->flush());
		self::assertSame([$product], $order->products);
		self::assertTrue($session->flush());
		self::assertSame($changes, $db->fetchOne('SELECT total_changes() AS n'));
		self::assertSame([['slot' => 1, 'qty' => 2]], $db->fetchAll('SELECT slot, qty FROM order_items WHERE order_id = 1'));
	}

	#[TestWith(['adopt'])]
	#[TestWith(['identify'])]
	#[TestWith(['filtered'])]
	public function testExplicitAttachUsesDatabaseMembershipAcrossFlushes(string $entry): void
	{
		[$orders, $session, $db] = $this->fixture(keyed: false, unique: true);
		$orders->select('id');
		$orders->products->select('id', 'name');
		if ($entry === 'filtered') {
			$orders->products->where($orders->products->id->eq(10));
			$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
			$items = $session->bulk($session->getRegistry()->getCollection('order_items'));
			$items->where($items->field('orderId')->eq(1))->delete();
			self::assertTrue($session->flush());
		} else {
			$db->sql('DELETE FROM order_items WHERE order_id = 1');
			if ($entry === 'adopt') {
				$order = (object) ['id' => 1, 'products' => [(object) ['id' => 10, 'name' => 'Keyboard']]];
				$session->adopt($order, $orders->getRepresentationSchema());
			} else {
				$order = $session->identify($orders->getCollection(), 1);
			}
		}

		for ($i = 0; $i < 2; ++$i) {
			$session->relation($order, 'products')->attach(10);
			self::assertTrue($session->flush());
			self::assertSame([['product_id' => 10]], $db->fetchAll('SELECT product_id FROM order_items WHERE order_id = 1'));
		}
	}

	public function testKeylessMembershipIsReadInsideTheTransactionOnceForAffectedOwners(): void
	{
		[$orders, $session, $db, $pdo] = $this->fixture(keyed: false, unique: true);
		$db->sql('INSERT INTO orders VALUES (3)');
		$db->sql('DELETE FROM order_items WHERE order_id = 1');
		$orders->products->select('name');
		$products = $orders->getRepresentationSchema()->getRelation('products')->getRelatedSchema()->getCollection();
		$product = $session->query($products)->select('name')->to(stdClass::class)->writable($session)->fetchOne(10);
		$orders->to(stdClass::class)->writable($session);
		$first = $orders->fetchOne(1);
		$sibling = $orders->fetchOne(1);
		$filtered = $orders->copy();
		$filtered->products->where($filtered->products->id->eq(99));
		$partial = $filtered->fetchOne(1);
		$unrelated = $orders->fetchOne(2);
		$third = $orders->fetchOne(3);
		$original = $unrelated->products;
		$session->relation($first, 'products')->attach(10);
		$session->relation($third, 'products')->attach(10);
		$session->on(ReportHook::BeforeReconciliation, static function () use ($pdo): void {
			// Another writer changes the table immediately after our transaction.
			$pdo->exec('DELETE FROM order_items WHERE order_id = 1');
		});
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([], $first->products);
		self::assertSame([], $sibling->products);
		self::assertSame([], $third->products);

		$pdo->statements = [];
		$pdo->outsideTransaction = [];
		self::assertTrue($session->flush());
		self::assertSame([], $pdo->outsideTransaction);
		$reads = array_values(array_filter($pdo->statements, static fn ($sql) => str_starts_with($sql, 'SELECT') && str_contains($sql, 'order_items')));
		self::assertCount(1, $reads);
		self::assertSame(2, preg_match_all('/\?|:\w+/', $reads[0]));
		foreach ([$first, $sibling, $third] as $order) {
			self::assertSame([$product], $order->products);
		}
		self::assertSame($original, $unrelated->products);
		self::assertSame([], $partial->products);
		self::assertSame(RelationCoverage::Partial, $session->representations->getRepresentation($partial)->getRelation('products')->getCoverage());
		$pdo->statements = [];
		self::assertTrue($session->flush());
		self::assertSame([], $pdo->statements);
		self::assertSame([['order_id' => 2], ['order_id' => 3]], $db->fetchAll('SELECT order_id FROM order_items ORDER BY order_id'));
	}

	public function testUncorrelatedKeylessWriteWithdrawsCompletenessWithoutReplayingEdits(): void
	{
		[$orders, $session, , $pdo] = $this->fixture(keyed: false, unique: true);
		$orders->products->select('name');
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		$observed = $session->representations->getRepresentation($order);
		self::assertSame(RelationCoverage::Full, $observed->getRelation('products')->getCoverage());
		$items = $session->bulk($session->getRegistry()->getCollection('order_items'));
		$items->where($items->field('orderId')->eq(1))->delete();
		self::assertTrue($session->flush());
		$current = $session->representations->getRepresentation($order);
		self::assertSame(RelationCoverage::Unknown, $current->getRelation('products')->getCoverage());
		self::assertSame(RelationCoverage::Full, $observed->getRelation('products')->getCoverage());
		$pdo->statements = [];
		self::assertTrue($session->flush());
		self::assertSame([], $pdo->statements);
	}

	public function testNameOnlyDetachFromPageSurvivesRollbackAndPreservesSharedEdits(): void
	{
		[$orders, $session, $db] = $this->fixture();
		$orders->products->select('name');
		$orders->to(stdClass::class)->writable($session);
		$full = $orders->fetchOne(1);
		$orders->products->offset(1)->limit(1);
		$page = $orders->fetchOne(1);
		self::assertCount(1, $page->products);
		$first = $session->representations->getRepresentation($full->products[0]);
		$second = $session->representations->getRepresentation($page->products[0]);
		self::assertSame($first->getRootRecord(), $second->getRootRecord());
		self::assertSame('products', $first->getRootRecord()->collection->getName());
		self::assertSame(1, $first->getOccurrence()->get('slot'));
		self::assertSame(2, $second->getOccurrence()->get('slot'));
		$full->products[0]->name = 'Edited';
		$session->relation($page, 'products')->detach($page->products[0]);
		self::assertFalse($session->flush(forceRollback: true));
		self::assertCount(2, $full->products);
		self::assertSame('Edited', $full->products[0]->name);
		self::assertCount(2, $db->fetchAll('SELECT * FROM order_items WHERE order_id=1'));
		self::assertTrue($session->flush());
		self::assertSame([], $page->products);
		self::assertSame(['Edited'], array_column($full->products, 'name'));
		self::assertSame([['slot' => 1]], $db->fetchAll('SELECT slot FROM order_items WHERE order_id=1'));
		self::assertSame(['name' => 'Edited'], $db->fetchOne('SELECT name FROM products'));
		self::assertTrue($session->flush());
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testPageRemovalOnlyUnlinksTheObservedItemAcrossProjections(bool $replace): void
	{
		[$orders, $session, $db] = $this->fixture(writable: true);
		$orders->products->select('name');
		$orders->to(stdClass::class)->writable($session);
		$full = $orders->fetchOne(1);
		$other = $orders->fetchOne(2);
		$filtered = $orders->copy();
		$filtered->products->where($filtered->products->id->eq(99));
		$empty = $filtered->fetchOne(1);
		$matching = $orders->copy();
		$matching->products->where($matching->products->id->eq(10));
		$visible = $matching->fetchOne(1);
		$orders->products->select('name', 'quantity');
		$all = $orders->fetchOne(1);
		$orders->products->offset(1)->limit(1);
		$page = $orders->fetchOne(1);
		$emptyPage = $orders->fetchOne(2);
		$baseline = static fn ($dto) => $session->representations->getRepresentation($dto)->getRelationBaselines()['products'];
		self::assertSame(RelationCoverage::Full, $baseline($full)['coverage']);
		foreach ([$empty, $visible, $page, $emptyPage] as $projection) {
			self::assertSame(RelationCoverage::Partial, $baseline($projection)['coverage']);
		}
		self::assertSame([5], array_column($page->products, 'quantity'));
		$first = $full->products[0];
		$second = $full->products[1];
		if ($replace) {
			$session->relation($full, 'products')->replace([10]);
		}
		$page->products = [];
		$first->name = 'Edited';
		$all->products[0]->quantity = 7;
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([$first, $second], $full->products);
		self::assertCount(1, $baseline($page)['occurrences']);
		self::assertSame([2, 5], array_column($db->fetchAll('SELECT qty FROM order_items WHERE order_id=1 ORDER BY slot'), 'qty'));
		$all->products[0]->quantity = 8;
		self::assertTrue($session->flush());
		self::assertSame([$first], $full->products);
		self::assertSame(['Edited'], array_column($visible->products, 'name'));
		self::assertSame([8], array_column($all->products, 'quantity'));
		self::assertSame(['Edited'], array_column($other->products, 'name'));
		foreach ([$empty, $page, $emptyPage] as $projection) {
			self::assertSame([], $projection->products);
			self::assertSame(RelationCoverage::Partial, $baseline($projection)['coverage']);
			self::assertSame([], $baseline($projection)['members']);
		}
		self::assertTrue($session->flush());
		self::assertSame([['slot' => 1, 'qty' => 8]], $db->fetchAll('SELECT slot, qty FROM order_items WHERE order_id=1'));
		$visible->products = [];
		self::assertTrue($session->flush());
		self::assertSame([], $full->products);
		self::assertSame([], $all->products);
		self::assertSame([['order_id' => 2]], $db->fetchAll('SELECT order_id FROM order_items'));
	}

	#[TestWith([true, 'id'])]
	#[TestWith([true, 'mixed'])]
	#[TestWith([true, 'swap'])]
	#[TestWith([false, 'id'])]
	#[TestWith([false, 'detach'])]
	#[TestWith([false, 'remove'])]
	#[TestWith([false, 'replace'])]
	public function testAmbiguousRemovalFailsBeforeSql(bool $keyed, string $edit): void
	{
		[$orders, $session, $db, $pdo] = $this->fixture(keyed: $keyed);
		$orders->products->select('name')->limit(1);
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		$item = $order->products[0];
		$products = $session->relation($order, 'products');
		$pdo->prepared = 0;
		match ($edit) {
			'id' => $products->detach(10),
			'mixed' => $products->detach($item, 10),
			'detach' => $products->detach($item),
			'remove' => $order->products = [],
			'replace' => $products->replace([10]),
			'swap' => $order->products = [$session->identify($orders->products->getCollection(), 10)],
		};

		try {
			$session->flush();
			self::fail('A product alone cannot identify one order item.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('Ambiguous', $exception->getMessage());
		}
		self::assertSame(0, $pdo->prepared);
		self::assertCount(2, $db->fetchAll('SELECT slot FROM order_items WHERE order_id=1'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testReplacingFromAPageCannotConfirmUnobservedItems(bool $observed): void
	{
		[$orders, $session, $db] = $this->fixture();
		$orders->products->select('name')->offset(1)->limit(1);
		$page = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		$owner = $session->representations->getRecord($page);
		$relation = $owner->collection->getRelation('products');
		if ($observed) {
			$session->relation($page, 'products')->replace([10]);
			$page->products = [];
		} else {
			$session->ignore($page);
			$session->relation($owner, 'products')->replace([10]);
		}
		self::assertTrue($session->flush());
		$nav = $session->navigate($relation, $owner);
		if ($observed) {
			self::assertSame([['slot' => 1]], $db->fetchAll('SELECT slot FROM order_items WHERE order_id=1'));
			self::assertSame(RelationCoverage::Full, $nav['coverage']);
			self::assertSame([10], array_map(static fn ($record) => $record->get('id'), $nav['members']));
			self::assertSame(RelationCoverage::Partial, $session->representations->getRepresentation($page)->getRelation('products')->getCoverage());
			self::assertSame([], $page->products);
		} else {
			self::assertSame([['slot' => 1], ['slot' => 2]], $db->fetchAll('SELECT slot FROM order_items WHERE order_id=1 ORDER BY slot'));
			self::assertSame(RelationCoverage::Partial, $nav['coverage']);
		}
	}

	public function testReplacementRestoresARepeatedItemRemovedBeforeSubmission(): void
	{
		[$orders, $session, $db] = $this->fixture();
		$orders->products->select('name');
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		$original = $order->products;
		array_shift($order->products);
		$session->relation($order, 'products')->replace([10]);
		self::assertTrue($session->flush());
		self::assertSame($original, $order->products);
		self::assertTrue($session->flush());
		self::assertCount(2, $db->fetchAll('SELECT slot FROM order_items WHERE order_id=1'));
	}

	public function testMissingItemObjectIsNotReplacedByItsSiblingOrDeletedOnNextFlush(): void
	{
		[$orders, $session, $db] = $this->fixture();
		$orders->products->select('name');
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		array_shift($order->products);
		$remaining = $order->products;
		$session->relation($order, 'products')->replace([10]);
		self::assertTrue($session->flush());
		self::assertSame($remaining, $order->products);
		self::assertTrue($session->getLastReconciliation()->hasIssueFor($order, 'products', ReconciliationIssueKind::UnrepresentableMember));
		self::assertSame(RelationCoverage::Partial, $session->representations->getRepresentation($order)->getRelation('products')->getCoverage());
		self::assertTrue($session->flush());
		self::assertCount(2, $db->fetchAll('SELECT slot FROM order_items WHERE order_id=1'));
	}

	#[TestWith(['detach'])]
	#[TestWith(['swap'])]
	#[TestWith(['empty'])]
	public function testSharedProductDoesNotAuthorizeAnotherOrdersItem(string $operation): void
	{
		[$orders, $session, , $pdo] = $this->fixture();
		$orders->products->select('name');
		$orders->to(stdClass::class)->writable($session);
		$other = $orders->fetchOne(2);
		if ($operation === 'empty') {
			$orders->products->where($orders->products->id->eq(99));
		}
		$order = $orders->fetchOne(1);
		$pdo->prepared = 0;
		if ($operation === 'detach') {
			$session->relation($order, 'products')->detach($other->products[0]);
		} else {
			$order->products[0] = $other->products[0];
		}

		try {
			$session->flush();
			self::fail('The item belongs to another order.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('Membership does not match', $error->getMessage());
		}
		self::assertSame(0, $pdo->prepared);
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testUniqueEndpointsAllowUnkeyedRemoval(bool $explicit): void
	{
		[$orders, $session, $db] = $this->fixture(keyed: false, unique: true);
		$orders->products->select('name');
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		if ($explicit) {
			for ($i = 0; $i < 2; ++$i) {
				$session->relation($order, 'products')->replace([10]);
				self::assertTrue($session->flush());
				self::assertCount(1, $order->products);
			}
			$session->relation($order, 'products')->detach(10);
		} else {
			$order->products = [];
		}
		self::assertTrue($session->flush());
		self::assertSame([], $order->products);
		self::assertTrue($session->flush());
		self::assertSame([['order_id' => 2]], $db->fetchAll('SELECT order_id FROM order_items'));
	}

	#[TestWith(['product'])]
	#[TestWith(['sku'])]
	#[TestWith([null])]
	public function testSelectionFollowsActualLinksAndReopens(?string $link): void
	{
		[$orders, $session, $db] = $this->fixture($link);
		$products = $orders->products;
		$products->select('name', $products->quantity->as('line.qty'), $products->manufacturer->name->as('manufacturerName'));
		$products->manufacturer->select('name');
		$schema = $orders->getRepresentationSchema();
		$item = $schema->getRelation('products')->getRelatedSchema();
		$step = $link ?? 'products';
		self::assertSame([$step], $item->getField('name')->getSourcePath());
		self::assertSame([], $item->getField('line.qty')->getSourcePath());
		self::assertFalse($item->getField('line.qty')->isWritable());
		self::assertSame([$step, 'manufacturer'], $item->getField('manufacturerName')->getSourcePath());
		self::assertSame([$step, 'manufacturer'], $item->getRelation('manufacturer')->getSourcePath());
		$expected = array_map(static fn ($n) => ['name' => 'Keyboard', 'line' => ['qty' => $n], 'manufacturerName' => 'Acme', 'manufacturer' => ['name' => 'Acme']], [2, 5]);
		$query = DataRuntime::fromDatabase($db)->query($schema);
		self::assertSame($expected, $query->fetchOne(1)['products']);
		$order = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$order->products[0]->line->qty = 99;
		$order->products[0]->manufacturerName = 'New';
		self::assertTrue($session->flush());
		self::assertSame('New', $order->products[1]->manufacturer->name);
		self::assertSame(['qty' => 2], $db->fetchOne('SELECT qty FROM order_items WHERE order_id=1 AND slot=1'));
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testDtoNamedAndFluentSelectionsBindTheSameItemFields(bool $writable): void
	{
		[$orders] = $this->fixture('sku', writable: $writable);
		$named = new RepresentationSchema($orders->getCollection(), [
			'id', 'products' => ['name', 'quantity', 'maker' => 'manufacturer.name'],
		]);
		$fluent = $orders->copy()->select('id');
		$fluent->products->select('name', 'quantity', $fluent->products->manufacturer->name->as('maker'));
		$dto = $orders->to(OrderDto::class)->getRepresentationSchema();
		$expected = $named->getRelation('products')->getRelatedSchema();
		self::assertSame($writable, $expected->getField('quantity')->isWritable());
		foreach ([$dto, $fluent->getRepresentationSchema()] as $schema) {
			$actual = $schema->getRelation('products')->getRelatedSchema();
			self::assertSame($expected->getOrigin(), $actual->getOrigin());
			self::assertEquals($expected->getNodes(flatten: true, includeImplicit: true), $actual->getNodes(flatten: true, includeImplicit: true));
		}
		self::assertSame([2, 5], array_column($orders->fetchOne(1)->products, 'quantity'));
		self::assertSame($dto, $orders->getFetchSchema());
	}

	public function testDtoAndReusableGroupsShareTheSameSources(): void
	{
		[$orders, $session, $db] = $this->fixture(writable: true);
		$schema = new RepresentationSchema($orders->getCollection(), [
			'id', 'products' => [new ObjectSelection('line', units: 'quantity', maker: 'manufacturer.name')],
		]);
		$query = DataRuntime::fromDatabase($db)->query($schema);
		self::assertSame([['line' => ['units' => 2, 'maker' => 'Acme']], ['line' => ['units' => 5, 'maker' => 'Acme']]], $query->fetchOne(1)['products']);
		$order = $orders->to(OrderDto::class)->writable($session)->fetchOne(1);
		self::assertSame([2, 5], array_column($order->products, 'quantity'));
		self::assertSame('Acme', $order->products[0]->maker);
		$order->products[1]->quantity = 7;
		$order->products[0]->name = 'New';
		self::assertTrue($session->flush());
		self::assertSame('New', $order->products[1]->name);
		self::assertSame([2, 7], array_column($db->fetchAll('SELECT qty FROM order_items WHERE order_id=1 ORDER BY slot'), 'qty'));
	}

	public function testFlatEditTargetsTheFetchedCountryWithoutLoadingTheManufacturer(): void
	{
		[, $session, $db, $pdo] = $this->fixture();
		$registry = $session->getRegistry();
		$query = $session->query($registry->getCollection('products'));
		$query->select('name', $query->manufacturer->country->name->as('origin'))->to(stdClass::class)->writable($session);
		$product = $query->fetchOne(10);
		$view = $session->representations->getRepresentation($product);
		self::assertSame('Brazil', $product->origin);
		self::assertSame(30, $view->getSourceFor('origin')->get('id'));
		self::assertSame([], $session->recordStore->query($registry->getCollection('manufacturers'))->getAll());

		$db->sql("INSERT INTO countries VALUES (31, 'Other')");
		$db->sql('UPDATE manufacturers SET country_id = 31 WHERE id = 20');
		$product->origin = 'Brasil';
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame('Brazil', $db->fetchOne('SELECT name FROM countries WHERE id = 30')['name']);
		self::assertTrue($session->flush());
		self::assertSame(['Brasil', 'Other'], array_column($db->fetchAll('SELECT name FROM countries ORDER BY id'), 'name'));
		$before = $pdo->prepared;
		self::assertTrue($session->flush());
		self::assertSame($before, $pdo->prepared);

		$db->sql('UPDATE manufacturers SET country_id = NULL WHERE id = 20');
		$unlinked = $query->fetchOne(10);
		self::assertNull($unlinked->origin);
		self::assertNull($session->representations->getRepresentation($unlinked)->getSourceFor('origin'));
	}

	#[TestWith(['sku'])]
	#[TestWith([null])]
	public function testOrdinaryLinksCanReadEachItemFromTheStore(?string $link): void
	{
		[$orders, $session] = $this->fixture($link);
		$products = $orders->products;
		$products->select('name', 'quantity', $products->manufacturer->name->as('maker'));
		$products->manufacturer->select('name');
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		$state = $session->representations->getRepresentation($order);
		$relation = $state->getSchema()->getRelation('products');
		$store = $session->recordStore;
		$items = $store->follow($state->getRootRecord(), $relation->getSourceLinks()[0]->resolveSchema())['members'];
		self::assertCount(2, $items);
		$rows = [];
		foreach ($items as $item) {
			$row = [];
			foreach ($relation->getRelatedSchema()->getFields(public: true) as $field) {
				$record = $item;
				foreach ($field->getSourceLinks() as $step) {
					$next = $store->follow($record, $step->resolveSchema())['members'];
					self::assertCount(1, $next, $step->getName());
					$record = $next[0];
				}
				$row[$field->getPath()] = $record->get($field->getFieldName());
			}
			$rows[] = $row;
		}
		self::assertSame(array_map(static fn ($product) => [
			'name' => $product->name,
			'quantity' => $product->quantity,
			'maker' => $product->manufacturer->name,
		], $order->products), $rows);
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testKnownKeyPublishesOnlyConfirmedTargetsAndIdentifiableLinks(bool $keyed): void
	{
		[$query, $session] = $this->fixture(keyed: $keyed);
		$orders = $query->getCollection();
		$items = $orders->getRegistry()->getCollection('order_items');
		$members = $session->loadRelation($orders->getRelation('products'), [1]);
		self::assertCount(1, $members);
		self::assertSame('Keyboard', $members[0]->get('name'));
		self::assertSame([], $session->recordStore->query($orders)->getAll());
		self::assertCount($keyed ? 2 : 0, $session->recordStore->query($items)->getAll());
		self::assertSame(
			$keyed ? RelationCoverage::Full : RelationCoverage::Unknown,
			$session->recordStore->query(new RecordSlice($items, ['orderId'], [1]))->getCoverage(),
		);

		$query->products->select('name');
		$order = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertSame($members[0], $session->representations->getRecord($order->products[0]));
		self::assertCount($keyed ? 2 : 1, $order->products);
	}

	public function testUnkeyedItemsHaveOnlyDistinctDestinationIdentity(): void
	{
		[$orders, $session] = $this->fixture(keyed: false);
		$orders->products->select('name');
		self::assertSame([['name' => 'Keyboard']], $orders->fetchOne(1)['products']);
		$page = $orders->copy();
		$page->products->offset(1)->limit(1);
		self::assertSame([], $page->fetchOne(1)['products']);
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertNull($session->representations->getRepresentation($order->products[0])->getOccurrence());
	}

	public function testNestedSelectionWithoutProductScalarsStillBindsBothIdentities(): void
	{
		[$orders, $session] = $this->fixture();
		$orders->products->manufacturer->select('name');
		$rows = $orders->fetchOne(1)['products'];
		self::assertSame(array_fill(0, 2, ['manufacturer' => ['name' => 'Acme']]), $rows);
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		$state = $session->representations->getRepresentation($order->products[1]);
		self::assertSame(2, $state->getOccurrence()->get('slot'));
		self::assertSame(10, $state->getRootRecord()->get('id'));
	}

	#[TestWith([null, false])]
	#[TestWith(['sku', true])]
	public function testSharedInputPreservesSlotsAndOnlyFetchesDistinctReferences(?string $link, bool $separate): void
	{
		[$orders, , $db, $pdo] = $this->fixture($link);
		$db->sql('INSERT INTO orders VALUES (3)');
		$orders->select('id')->orderBy($orders->id->asc());
		$products = $orders->products;
		$products->select('name')->orderBy($products->prices->amount->asc());
		self::assertSame([2, 1, 0], array_map('count', array_column($orders->fetchAll(), 'products')));

		$products->select('name', 'quantity', $products->manufacturer->name->as('made.by'));
		$maker = $products->manufacturer->select('name');
		if ($separate) {
			$maker->separate();
		}
		$maker->country->select('name');
		$products->prices->select('amount')->separate();
		$pdo->statements = [];
		$lists = array_column($orders->fetchAll(), 'products');
		self::assertSame([[2, 5], [8], []], array_map(static fn ($items) => array_column($items, 'quantity'), $lists));
		foreach ([...$lists[0], ...$lists[1]] as $row) {
			self::assertSame('Acme', $row['made']['by']);
			self::assertSame(['name' => 'Acme', 'country' => ['name' => 'Brazil']], $row['manufacturer']);
			self::assertSame([100, 140], array_column($row['prices'], 'amount'));
		}
		self::assertCount($separate ? 4 : 3, $pdo->statements);
		self::assertStringContainsString('order_items', $pdo->statements[1]);
		self::assertStringContainsString('prices', $pdo->statements[1]);
		self::assertStringContainsString('countries', $pdo->statements[$separate ? 2 : 1]);
		$price = array_values(array_filter(array_slice($pdo->statements, 2), static fn ($sql) => str_contains($sql, 'prices')));
		self::assertCount(1, $price);
		self::assertSame(1, preg_match_all('/\?|:\w+/', $price[0]));

		$products->offset(1)->limit(1);
		$lists = array_column($orders->fetchAll(), 'products');
		self::assertSame([[5], [], []], array_map(static fn ($items) => array_column($items, 'quantity'), $lists));
		$products->offset(2);
		$pdo->statements = [];
		self::assertSame([[], [], []], array_column($orders->fetchAll(), 'products'));
		self::assertCount(2, $pdo->statements);
	}

	public function testReadOnlySlotsKeepIndependentArraysAndEvaluateComputationsPerAppearance(): void
	{
		[$orders] = $this->fixture();
		$orders->products->select('quantity')->prices->select('amount');
		$counter = (object) ['calls' => 0];
		$orders->products->manufacturer->select(new readonly class ($counter) extends Computed {
			public function __construct(private stdClass $counter)
			{
			}

			public function name(): string
			{
				return 'appearance';
			}

			public function inputs(): array
			{
				return [];
			}

			public function get(array $values): int
			{
				return ++$this->counter->calls;
			}
		});

		$products = $orders->fetchOne(1)['products'];
		self::assertSame([1, 2], array_column(array_column($products, 'manufacturer'), 'appearance'));
		$products[0]['prices'][0]['amount'] = -1;
		self::assertSame(100, $products[1]['prices'][0]['amount']);
	}

	public function testWritableSharedRowsReconcileProductAndSlotAcrossBatches(): void
	{
		[$orders, $session, $db] = $this->fixture(link: null, writable: true);
		$db->sql('WITH RECURSIVE ids(i) AS (VALUES(3) UNION ALL SELECT i+1 FROM ids WHERE i<101) INSERT INTO orders SELECT i FROM ids');
		$db->sql('INSERT INTO order_items VALUES (101,10,1,11)');
		$orders->select('id')->orderBy($orders->id->asc());
		$orders->products->select('name', 'quantity')->manufacturer->select('name');
		$orders->products->prices->select('amount')->separate();
		$all = $orders->to(stdClass::class)->writable($session)->fetchAll();
		$first = $all[0]->products[0];
		$second = $all[0]->products[1];
		$last = $all[100]->products[0];
		self::assertSame($session->representations->getRecord($second), $session->representations->getRecord($last));
		self::assertSame([100, 140], array_column($last->prices, 'amount'));
		$second->quantity = 9;
		$last->name = 'Revised';
		$read = static fn () => array_column($db->fetchAll('SELECT qty FROM order_items ORDER BY order_id, slot'), 'qty');
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([2, 5, 8, 11], $read());
		self::assertTrue($session->flush());
		self::assertSame([2, 9, 8, 11], $read());
		self::assertSame('Revised', $first->name);
		self::assertSame('Revised', $second->name);
		self::assertSame(11, $last->quantity);
		$session->relation($all[0], 'products')->detach($second);
		self::assertTrue($session->flush());
		self::assertSame([2, 8, 11], $read());
		self::assertSame([$first], $all[0]->products);
	}

	public function testConflictingExpressionsForTheSameSlotCannotPublish(): void
	{
		[$orders, $session] = $this->fixture();
		$items = $orders->products;
		$items->select('quantity', x()->add($items->quantity, $items->prices->amount)->as('total'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('disagree');
		$orders->to(stdClass::class)->writable($session)->fetchAll();
	}

	public function testJoiningSeveralPricesDoesNotDuplicateAnItemOrConsumeItsPage(): void
	{
		[$orders] = $this->fixture();
		$products = $orders->products;
		$products->select('name')->orderBy($products->prices->amount->asc());
		self::assertCount(2, $orders->fetchOne(1)['products']);
		$products->reselect('quantity')->offset(1)->limit(1);
		self::assertSame([['quantity' => 5]], $orders->fetchOne(1)['products']);
		$products->reselect('name')->offset(2);
		self::assertSame([], $orders->fetchOne(1)['products']);
	}

	public function testSelfRelationAliasesUseIndependentItemsAndTargetLinks(): void
	{
		$defs = new Definitions();
		$products = $defs->collection('products')->primaryKey('id');
		$products->field('id', 'int');
		$products->field('name', 'string');
		$parts = $defs->collection('parts')->primaryKey('assembly', 'component', 'slot');
		foreach (['assembly', 'component', 'slot', 'quantity'] as $field) {
			$parts->field($field, 'int');
		}
		$parts->belongsTo('parent', 'products')->innerKey('assembly')->outerKey('id');
		$parts->belongsTo('part', 'products')->innerKey('component')->outerKey('id');
		$products->manyToMany('components', 'products')->innerKey('id')->outerKey('id')
			->through('parts')->innerKey('assembly')->outerKey('component')->expose('quantity');
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql('CREATE TABLE parts (assembly INTEGER, component INTEGER, slot INTEGER, quantity INTEGER)');
		$db->sql("INSERT INTO products VALUES (10,'Keyboard'), (11,'Key')");
		$db->sql('INSERT INTO parts VALUES (10,11,1,2), (10,11,2,5)');
		$query = DataRuntime::fromDatabase($db)->query($defs->build()->getCollection('products'));
		$first = $query->relation('components', 'first');
		$last = $query->relation('components', 'last');
		$first->select('name', 'quantity')->limit(1);
		$last->select('name', $last->quantity->as('line.qty'))->offset(1)->limit(1);
		$row = $query->copy()->fetchOne(10);
		self::assertSame([['name' => 'Key', 'quantity' => 2]], $row['first']);
		self::assertSame([['name' => 'Key', 'line' => ['qty' => 5]]], $row['last']);
	}

	public function testDefaultsAndReopeningLeaveOriginalItemPolicyIntact(): void
	{
		[$orders, , $db] = $this->fixture();
		$orders->products->load();
		$schema = $orders->getRepresentationSchema();
		$item = $schema->getRelation('products')->getRelatedSchema();
		self::assertSame(['product'], $item->getRepresentedPath());
		self::assertSame(['id', 'name', 'slot', 'manufacturerId'], array_keys($item->getNodes()));
		self::assertFalse($item->hasField('quantity'));
		self::assertSame('order_items', $item->getSource([])->getCollection()->getName());
		self::assertSame([10, 10], array_column($orders->fetchOne(1)['products'], 'id'));
		$reopened = DataRuntime::fromDatabase($db)->query($schema);
		$reopened->products->select('quantity');
		self::assertFalse($reopened->getRepresentationSchema()->getRelation('products')->getRelatedSchema()->getField('quantity')->isWritable());
		self::assertSame([2, 5], array_column($reopened->fetchOne(1)['products'], 'quantity'));
		self::assertFalse($item->hasField('quantity'));
	}

	public function testExplicitFlatProductProjectionReopensWithoutExposingTheItem(): void
	{
		[$orders, , $db] = $this->fixture('sku');
		$orders->select($orders->id, $orders->products->name->as('productName'));
		$schema = $orders->getRepresentationSchema();
		self::assertSame(['products', 'sku'], $schema->getField('productName')->getSourcePath());
		$query = DataRuntime::fromDatabase($db)->query($schema);
		self::assertSame($orders->fetchAll(), $query->fetchAll());
	}

	private function fixture(?string $link = 'product', bool $writable = false, bool $keyed = true, bool $unique = false): array
	{
		$defs = new Definitions();
		$orders = $defs->collection('orders')->primaryKey('id');
		$orders->field('id', 'int');
		$products = $defs->collection('products')->primaryKey('id');
		$products->field('id', 'int');
		$products->field('name', 'string');
		$products->field('slot', 'int');
		$products->field('manufacturerId', 'int')->column('maker_id');
		$products->belongsTo('manufacturer', 'manufacturers')->innerKey('manufacturerId')->outerKey('id');
		$prices = $defs->collection('prices')->primaryKey('id');
		$prices->field('id', 'int');
		$prices->field('productId', 'int')->column('product_id');
		$prices->field('amount', 'int');
		$products->hasMany('prices', 'prices')->innerKey('id')->outerKey('productId');
		$makers = $defs->collection('manufacturers')->primaryKey('id');
		$makers->field('id', 'int');
		$makers->field('name', 'string');
		$makers->field('countryId', 'int')->column('country_id');
		$makers->belongsTo('country', 'countries')->innerKey('countryId')->outerKey('id');
		$countries = $defs->collection('countries')->primaryKey('id');
		$countries->field('id', 'int');
		$countries->field('name', 'string');
		$items = $defs->collection('order_items');
		$items->field('orderId', 'int')->column('order_id');
		$items->field('productId', 'int')->column('product_id');
		$items->field('slot', 'int');
		$items->field('quantity', 'int')->column('qty');
		if ($link !== null) {
			$items->belongsTo($link, 'products')->innerKey('productId')->outerKey('id');
		}
		$through = $orders->manyToMany('products', 'products')->innerKey('id')->outerKey('id')
			->through('order_items')->innerKey('orderId')->outerKey('productId');
		if ($keyed) {
			$items->primaryKey('orderId', 'productId', 'slot');
			$through->expose('quantity', writable: $writable);
		}
		if ($unique) {
			$items->unique(['orderId', 'productId']);
		}
		$registry = $defs->build();
		$pdo = new class ('sqlite::memory:') extends PDO {
			public int $prepared = 0;
			public array $statements = [];
			public array $outsideTransaction = [];

			public function prepare(string $query, array $options = []): PDOStatement|false
			{
				++$this->prepared;
				$this->statements[] = $query;
				if (! $this->inTransaction()) {
					$this->outsideTransaction[] = $query;
				}

				return parent::prepare($query, $options);
			}
		};
		$db = Database::fromPdo($pdo);
		$db->sql('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, maker_id INTEGER, slot INTEGER)');
		$db->sql('CREATE TABLE manufacturers (id INTEGER PRIMARY KEY, name TEXT, country_id INTEGER)');
		$db->sql('CREATE TABLE countries (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql("INSERT INTO countries VALUES (30,'Brazil')");
		$db->sql('CREATE TABLE order_items (order_id INTEGER, product_id INTEGER, slot INTEGER DEFAULT 3, qty INTEGER' . ($keyed ? ', PRIMARY KEY(order_id,product_id,slot)' : '') . ')');
		$db->sql('CREATE TABLE prices (id INTEGER PRIMARY KEY, product_id INTEGER, amount INTEGER)');
		$db->sql('INSERT INTO prices VALUES (1,10,100), (2,10,140)');
		$db->sql('INSERT INTO orders VALUES (1), (2)');
		$db->sql("INSERT INTO products VALUES (10,'Keyboard',20,7)");
		$db->sql("INSERT INTO manufacturers VALUES (20,'Acme',30)");
		$db->sql('INSERT INTO order_items VALUES (1,10,1,2), (1,10,2,5), (2,10,1,8)');
		if ($unique) {
			$db->sql('DELETE FROM order_items WHERE slot=2');
			$db->sql('CREATE UNIQUE INDEX endpoints ON order_items(order_id,product_id)');
		}
		$session = new Session($db, $registry);

		return [$session->query($registry->getCollection('orders')), $session, $db, $pdo];
	}
}

final class OrderDto
{
	public int $id;
	#[MapCollection(ProductDto::class)]
	public array $products;
}

final class ProductDto
{
	public string $name;
	public int $quantity;
	#[MapFrom('manufacturer.name')]
	public string $maker;
}

final class SortedOrder
{
	#[MapCollection(ProductDto::class)]
	public array $products;

	public function __construct(public int $id, #[MapCollection(ProductDto::class)] array $products)
	{
		$this->products = array_reverse($products);
	}
}

final class InvalidEmptyOrder
{
	public mixed $products;

	public function __construct(#[MapCollection(ProductDto::class)] array $products)
	{
		$this->products = $products === [] ? 'invalid' : $products;
	}
}

final class EditingOrder
{
	public function __construct(#[MapCollection(ProductDto::class)] public array $products)
	{
		$this->products[0]->quantity = 77;
	}
}

final class CopyingOrder
{
	public function __construct(#[MapCollection(ProductDto::class)] public array $products)
	{
		$this->products[0] = clone $products[0];
	}
}

final class FilteringOrder
{
	public function __construct(#[MapCollection(ProductDto::class)] public array $products)
	{
		array_pop($this->products);
	}
}

final class DuplicatingOrder
{
	public function __construct(#[MapCollection(ProductDto::class)] public array $products)
	{
		$this->products[1] = $products[0];
	}
}
