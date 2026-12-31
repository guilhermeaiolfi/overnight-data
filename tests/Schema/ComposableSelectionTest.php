<?php

declare(strict_types=1);

namespace Tests\ON\Data\Schema;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\Computed;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\ExpressionNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\SelectionContext;
use ON\Data\Schema\SelectionInterface;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class ComposableSelectionTest extends TestCase
{
	public function testValueNodeContractHasNoDoubleDependenciesOnContainers(): void
	{
		$registry = $this->makeUsersRegistry();
		$users = $registry->getCollection('users');

		$schema = new RepresentationSchema($users, [
			'id',
			'card' => new ContactCard(),
		]);

		$id = $schema->getField('id');
		self::assertTrue($id->isPublic());
		self::assertSame([$id], iterator_to_array($id->getInputFields(), false));

		$card = $schema->getNodes()['card'];
		self::assertInstanceOf(ObjectNode::class, $card);
		self::assertTrue($card->isPublic());
		self::assertSame([], iterator_to_array($card->getInputFields(), false));

		$display = $schema->get('card.display');
		self::assertInstanceOf(ComputedNode::class, $display);
		self::assertSame('card.display', $display->getPath());
		self::assertTrue($display->isPublic());
		self::assertFalse($display->isWritable());
		self::assertCount(2, iterator_to_array($display->getInputFields(), false));
		foreach ($display->getInputFields() as $input) {
			self::assertFalse($input->isPublic());
			self::assertFalse($input->isWritable());
		}

		$contact = $card->children['contact'];
		self::assertInstanceOf(ObjectNode::class, $contact);
		self::assertSame([], iterator_to_array($contact->getInputFields(), false));

		$expr = new ExpressionNode('calc', new stdClass());
		self::assertTrue($expr->isPublic());
		self::assertSame([], iterator_to_array($expr->getInputFields(), false));

		$implicit = new FieldNode('id', $users, 'id', writable: false, public: false);
		self::assertFalse($implicit->isPublic());
		self::assertSame([$implicit], iterator_to_array($implicit->getInputFields(), false));
	}

	public function testComposableSelectionsCompileAndExecuteAcrossSchemaAndQuery(): void
	{
		[$db, $registry] = $this->makeUsersDatabase();
		$users = $registry->getCollection('users');
		$runtime = DataRuntime::fromDatabase($db);

		$schema = new RepresentationSchema($users, [
			'id',
			new FieldAlias('givenName', 'firstName'),
			new FullName(),
			'card' => new ContactCard(),
			new AuditFields(),
			new OptionalPhone(false),
		]);

		self::assertSame(['id', 'givenName', 'fullName', 'card', 'createdAt', 'updatedAt'], array_keys($schema->getNodes()));
		self::assertSame('card.display', $schema->get('card.display')->getPath());
		self::assertSame('firstName', $schema->getField('givenName')->getFieldName());
		self::assertTrue($schema->getField('givenName')->isWritable());
		self::assertFalse($schema->hasPath('phone'));
		self::assertFalse($schema->hasPath('lastName'));

		$expected = [
			'id' => 1,
			'givenName' => 'Ada',
			'fullName' => 'Ada Lovelace',
			'card' => [
				'display' => 'Ada Lovelace',
				'contact' => [
					'email' => 'ada@example.com',
					'phone' => null,
				],
			],
			'createdAt' => '2026-01-10',
			'updatedAt' => '2026-02-15',
		];

		self::assertSame($expected, $runtime->query($schema)->fetchOne(1));

		$fluent = $runtime->query($users)->select(
			'id',
			new FieldAlias('givenName', 'firstName'),
			new FullName(),
			new AuditFields(),
			new OptionalPhone(false),
		);
		self::assertSame([
			'id' => 1,
			'givenName' => 'Ada',
			'fullName' => 'Ada Lovelace',
			'createdAt' => '2026-01-10',
			'updatedAt' => '2026-02-15',
		], $fluent->fetchOne(1));
	}

	public function testLineTotalEvaluatesPerOccurrenceWithPrivateExposedAndDestinationInputs(): void
	{
		[$db, $registry] = $this->makeOrderProductsDatabase();
		$ordersCol = $registry->getCollection('orders');
		$runtime = DataRuntime::fromDatabase($db);

		$orders = $runtime->query($ordersCol);
		$orders->select('id');
		$orders->products->select('name', new LineTotal());

		$schema = $orders->getRepresentationSchema();
		$itemSchema = $schema->getRelation('products')->getRelatedSchema();
		self::assertSame(['name', 'lineTotal'], array_keys($itemSchema->getNodes()));
		self::assertFalse($itemSchema->hasField('quantity'));
		self::assertFalse($itemSchema->hasField('price'));
		self::assertArrayNotHasKey('quantity', $itemSchema->getFields(public: true));
		self::assertArrayNotHasKey('price', $itemSchema->getFields(public: true));

		$lineTotal = $itemSchema->get('lineTotal');
		self::assertInstanceOf(ComputedNode::class, $lineTotal);
		self::assertSame(['units', 'price'], array_keys($lineTotal->getInputs()));
		self::assertSame('order_items', $lineTotal->getInputs()['units']->getCollectionName());
		self::assertSame([], $lineTotal->getInputs()['units']->getSourcePath());
		self::assertNull($lineTotal->getInputs()['units']->getSelectionPath());
		self::assertSame('products', $lineTotal->getInputs()['price']->getCollectionName());
		self::assertSame(['product'], $lineTotal->getInputs()['price']->getSourcePath());
		self::assertSame([], $lineTotal->getInputs()['price']->getSelectionPath());

		// Detached read
		self::assertSame([
			'id' => 1,
			'products' => [
				['name' => 'Keyboard', 'lineTotal' => 3000],
				['name' => 'Keyboard', 'lineTotal' => 7500],
			],
		], $orders->fetchOne(1));

		// Managed read + context-aware Record::has/get
		$session = $runtime->session();
		$order = $orders->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertCount(2, $order->products);
		self::assertSame(3000, $order->products[0]->lineTotal);
		self::assertSame(7500, $order->products[1]->lineTotal);

		[$first, $second] = $order->products;
		$productRecord = $session->representations->getRecord($first);
		self::assertSame($productRecord, $session->representations->getRecord($second));
		$firstOccurrence = $session->representations->getRepresentation($first)->getOccurrence();
		$secondOccurrence = $session->representations->getRepresentation($second)->getOccurrence();
		self::assertNotSame($firstOccurrence, $secondOccurrence);
		$firstRep = $session->representations->getRepresentation($first);
		$secondRep = $session->representations->getRepresentation($second);
		self::assertTrue($firstRep->has('lineTotal'));
		self::assertTrue($secondRep->has('lineTotal'));
		self::assertSame(3000, $firstRep->get('lineTotal'));
		self::assertSame(7500, $secondRep->get('lineTotal'));
		self::assertFalse($firstRep->has('quantity'));
		self::assertFalse($firstRep->has('price'));
	}

	public function testWritableComputationTracksItsPrivateFlatSourceAcrossReopening(): void
	{
		[$db, $registry] = $this->makePostsDatabase();
		$runtime = DataRuntime::fromDatabase($db);
		$session = $runtime->session();
		$schema = $runtime->query($registry->getCollection('posts'))->select(new AuthorLabel())->getRepresentationSchema();
		$post = $runtime->query($schema)->to(stdClass::class)->writable($session)->fetchOne(10);
		self::assertSame(['label' => 'Ada'], (array) $post);
		$post->label = 'Grace';
		self::assertTrue($session->flush());
		self::assertSame(['name' => 'Grace'], $db->fetchOne('SELECT name FROM users WHERE id = 1'));
		self::assertSame(['label' => 'Grace'], (array) $post);

		$author = $runtime->query($registry->getCollection('users'))->select('name')
			->to(stdClass::class)->writable($session)->fetchOne(1);
		$author->name = 'Jane';
		self::assertTrue($session->flush());
		self::assertSame(['label' => 'Jane'], (array) $post);
	}

	public function testComputedFlatInputIsIndependentOfTheNestedAuthorFilter(): void
	{
		[$db, $registry] = $this->makePostsDatabase();
		$query = DataRuntime::fromDatabase($db)->query($registry->getCollection('posts'));
		$query->select('id', new Byline());
		$query->author->select('id')->where($query->author->id->eq(999));

		self::assertSame(['id' => 10, 'byline' => 'Hello by Ada', 'author' => null], $query->fetchOne(10));
	}

	public function testComputedFlatToOneDependencyDistinguishesNullAndRequiresReadPermission(): void
	{
		[$db, $registry] = $this->makePostsDatabase();
		$posts = $registry->getCollection('posts');

		$query = DataRuntime::fromDatabase($db)->query($posts);
		$query->select('id', new Byline())->orderBy($query->id->asc());

		self::assertSame([
			['id' => 10, 'byline' => 'Hello by Ada'],
			['id' => 11, 'byline' => 'Orphan by Anonymous'],
		], $query->fetchAll());

		// Allow author.name -> succeeds
		$allowed = DataRuntime::fromDatabase($db)->forUser((object) ['allowAuthorName' => true])->query($posts);
		$allowed->select('id', new Byline())->orderBy($allowed->id->asc());
		self::assertSame([
			['id' => 10, 'byline' => 'Hello by Ada'],
			['id' => 11, 'byline' => 'Orphan by Anonymous'],
		], $allowed->fetchAll());

		// Deny author.name before evaluation ever runs
		$calls = (object) ['count' => 0];
		$restricted = DataRuntime::fromDatabase($db)->forUser((object) ['allowAuthorName' => false])->query($posts);
		$restricted->select('id', new CountingByline($calls));

		try {
			$restricted->fetchAll();
			self::fail('Expected AccessDeniedException when flat computed input is denied.');
		} catch (AccessDeniedException) {
			self::assertSame(0, $calls->count);
		}
	}

	public function testComputedExposedAndDestinationInputsDenyBeforeEvaluation(): void
	{
		[$db, $registry] = $this->makeOrderProductsDatabase(withPolicies: true);
		$ordersCol = $registry->getCollection('orders');

		// Allowing both quantity and price succeeds
		$allowed = DataRuntime::fromDatabase($db)->forUser((object) ['deny' => null])->query($ordersCol);
		$allowed->select('id');
		$allowed->products->select('name', new LineTotal());
		self::assertSame([
			['name' => 'Keyboard', 'lineTotal' => 3000],
			['name' => 'Keyboard', 'lineTotal' => 7500],
		], $allowed->fetchOne(1)['products']);

		foreach (['quantity', 'price'] as $denied) {
			$calls = (object) ['count' => 0];
			$user = (object) ['deny' => $denied];
			$query = DataRuntime::fromDatabase($db)->forUser($user)->query($ordersCol);
			$query->select('id');
			$query->products->select('name', new CountingLineTotal($calls));

			try {
				$query->fetchOne(1);
				self::fail("Expected AccessDeniedException when '{$denied}' is denied.");
			} catch (AccessDeniedException) {
				self::assertSame(0, $calls->count);
			}
		}
	}

	public function testSparseRowDistinguishesAbsentFromNullWithoutRecordReuseLeakage(): void
	{
		$registry = $this->makeUsersRegistry();
		$users = $registry->getCollection('users');

		// Row 0 populates shared Record #1 with lastName = 'Lovelace'.
		// Row 1 explicitly supplies lastName = null -> valid, evaluates with null.
		// Row 2 omits lastName -> must fail with missing input, NOT leak 'Lovelace' from Row 0.
		$nullRowExecutor = new class () implements QueryExecutorInterface {
			public function fetchAll(SelectQuery $query): array
			{
				return [
					['c0' => 1, 'c1' => 'Ada', 'c2' => 'Lovelace'],
					['c0' => 1, 'c1' => 'Ada', 'c2' => null],
				];
			}

			public function fetchOne(SelectQuery $query): ?array
			{
				return null;
			}

			public function iterate(SelectQuery $query): iterable
			{
				return $this->fetchAll($query);
			}
		};

		$query = (new SelectQuery($users, $nullRowExecutor))->select('id', new NullableFullName());
		$runtime = new LoadRuntime($query->copy(), $nullRowExecutor, $query->getRepresentationSchema(), managed: true);
		$rows = iterator_to_array($runtime->fetchRows(false), false);
		self::assertSame([
			['id' => 1, 'fullName' => 'Ada Lovelace'],
			['id' => 1, 'fullName' => 'Ada'],
		], $rows);
		$runtime->releaseSelections();
		self::assertSame($rows, $query->fetchAll());
		self::assertSame($rows, iterator_to_array($query->iterate(), false));

		$absentRowExecutor = new class () implements QueryExecutorInterface {
			public function fetchAll(SelectQuery $query): array
			{
				return [
					['c0' => 1, 'c1' => 'Ada', 'c2' => 'Lovelace'],
					['c0' => 1, 'c1' => 'Ada'],
				];
			}

			public function fetchOne(SelectQuery $query): ?array
			{
				return null;
			}

			public function iterate(SelectQuery $query): iterable
			{
				return $this->fetchAll($query);
			}
		};

		$query2 = (new SelectQuery($users, $absentRowExecutor))->select('id', new NullableFullName());

		try {
			iterator_to_array($query2->iterate(), false);
			self::fail('A later row cannot borrow a missing input.');
		} catch (LoadRuntimeException $error) {
			self::assertStringContainsString('lastName', $error->getMessage());
		}
		$runtime2 = new LoadRuntime($query2->copy(), $absentRowExecutor, $query2->getRepresentationSchema(), managed: true);
		$this->expectException(LoadRuntimeException::class);
		iterator_to_array($runtime2->fetchRows(false), false);
	}

	public function testHiddenPrimaryKeyStillSupportsManagedComputedProjection(): void
	{
		$defs = new Definitions();
		$users = $defs->collection('users')->primaryKey('id');
		$users->field('id', 'int')->hidden(true);
		$users->field('firstName', 'string')->column('first_name');
		$users->field('lastName', 'string')->column('last_name');
		$registry = $defs->build();

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT)');
		$db->sql("INSERT INTO users VALUES (1, 'Ada', 'Lovelace')");

		$runtime = DataRuntime::fromDatabase($db);
		$session = $runtime->session();
		$query = $runtime->query($registry->getCollection('users'))->select(new FullName());

		$schema = $query->getRepresentationSchema();
		self::assertSame(['fullName'], array_keys($schema->getNodes()));
		self::assertSame(['id'], array_keys($schema->getFields(public: false)));

		$row = $query->fetchOne(1);
		self::assertSame(['fullName' => 'Ada Lovelace'], $row);

		$dto = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertSame(['fullName' => 'Ada Lovelace'], get_object_vars($dto));
		self::assertSame(1, $session->representations->getRecord($dto)->get('id'));
	}

	public function testReusableRelationSelectionCompilesInsideRepresentationSchema(): void
	{
		[$db, $registry] = $this->makePostsDatabase();
		$posts = $registry->getCollection('posts');

		$schema = new RepresentationSchema($posts, [
			'title',
			new AuthorSummary(),
		]);

		self::assertSame(['title', 'author'], array_keys($schema->getNodes()));
		$authorSchema = $schema->getRelation('author')->getRelatedSchema();
		self::assertSame(['id', 'display'], array_keys($authorSchema->getNodes()));
		self::assertSame('display', $authorSchema->get('display')->getPath());

		self::assertSame([
			'title' => 'Hello',
			'author' => ['id' => 1, 'display' => 'Ada Lovelace'],
		], DataRuntime::fromDatabase($db)->query($schema)->fetchOne(10));
	}

	public function testExtensionBoundaryRejectsInvalidShapesForgedNodesAndBadSetters(): void
	{
		$registry = $this->makeUsersRegistry();
		$users = $registry->getCollection('users');
		$otherRegistry = $this->makeUsersRegistry();
		$otherUsers = $otherRegistry->getCollection('users');

		// Keyed multi-output selection rejected
		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($users, ['audit' => new AuditFields()]));

		// Keyed zero-output selection rejected
		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($users, ['phone' => new OptionalPhone(false)]));

		// Relation inside group rejected
		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($users, [
			new ObjectSelection('profile', new class () implements SelectionInterface {
				public function compile(SelectionContext $context): array
				{
					return [$context->relation('posts', ['id'])];
				}
			}),
		]));

		// Forged writable flag on read-only exposed relation field rejected
		[, $ordersRegistry] = $this->makeOrderProductsDatabase(writableQuantity: false);
		$ordersCol = $ordersRegistry->getCollection('orders');
		$itemsCol = $ordersRegistry->getCollection('order_items');
		$productsRel = $ordersCol->getRelation('products');
		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($ordersCol, [
			'products' => [
				new class ($itemsCol, $productsRel) implements SelectionInterface {
					public function __construct(
						private readonly CollectionInterface $items,
						private readonly RelationInterface $origin,
					) {
					}

					public function compile(SelectionContext $context): array
					{
						return [new FieldNode('quantity', $this->items, 'quantity', writable: true, origin: $this->origin)];
					}
				},
			],
		]));

		// Forged implicit field rejected
		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($users, [
			new class () implements SelectionInterface {
				public function compile(SelectionContext $context): array
				{
					return [new FieldNode('id', $context->getCollection(), 'id', writable: false, public: false)];
				}
			},
		]));

		// Forged foreign-collection field rejected
		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($users, [
			new class ($otherUsers) implements SelectionInterface {
				public function __construct(private readonly CollectionInterface $foreign)
				{
				}

				public function compile(SelectionContext $context): array
				{
					return [new FieldNode('email', $this->foreign, 'email')];
				}
			},
		]));

		// Forged ExpressionNode from SelectionInterface rejected
		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($users, [
			new class () implements SelectionInterface {
				public function compile(SelectionContext $context): array
				{
					return [new ExpressionNode('calc', new stdClass())];
				}
			},
		]));

		// Non-list return from compile() rejected
		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($users, [
			new class () implements SelectionInterface {
				public function compile(SelectionContext $context): array
				{
					return ['email' => $context->field('email')];
				}
			},
		]));

		// Forged writable flag on read-only ComputedNode rejected
		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($users, [
			new class () implements SelectionInterface {
				public function compile(SelectionContext $context): array
				{
					return [new ComputedNode(
						'fullName',
						new FullName(),
						['firstName' => $context->field('firstName')],
						['firstName' => $context->field('firstName')],
						writable: true,
					)];
				}
			},
		]));

		// Invalid Computed setter signatures rejected at compilation
		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($users, [
			new readonly class () extends Computed {
				public function name(): string
				{
					return 'bad';
				}

				public function inputs(): array
				{
					return ['firstName'];
				}

				public function get(array $values): mixed
				{
					return $values['firstName'];
				}

				private function set(string $v): array
				{
					return ['firstName' => $v];
				}
			},
		]));

		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($users, [
			new readonly class () extends Computed {
				public function name(): string
				{
					return 'bad';
				}

				public function inputs(): array
				{
					return ['firstName'];
				}

				public function get(array $values): mixed
				{
					return $values['firstName'];
				}

				public function set(string $v): void
				{
				}
			},
		]));

		$this->assertSchemaInvalid(static fn () => new RepresentationSchema($users, [
			new readonly class () extends Computed {
				public function name(): string
				{
					return 'bad';
				}

				public function inputs(): array
				{
					return ['firstName'];
				}

				public function get(array $values): mixed
				{
					return $values['firstName'];
				}

				public function set(): array
				{
					return [];
				}
			},
		]));
	}

	private function assertSchemaInvalid(callable $fn): void
	{
		try {
			$fn();
			self::fail('Expected InvalidSchemaException.');
		} catch (InvalidSchemaException) {
			$this->addToAssertionCount(1);
		}
	}

	private function makeUsersRegistry(): Registry
	{
		$defs = new Definitions();
		$users = $defs->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('firstName', 'string')->column('first_name');
		$users->field('lastName', 'string')->column('last_name')->nullable(true);
		$users->field('email', 'string');
		$users->field('phone', 'string')->nullable(true);
		$users->field('createdAt', 'string')->column('created_at');
		$users->field('updatedAt', 'string')->column('updated_at');

		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('userId', 'int')->column('user_id');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId');

		return $defs->build();
	}

	/** @return array{Database, Registry} */
	private function makeUsersDatabase(): array
	{
		$registry = $this->makeUsersRegistry();
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, email TEXT, phone TEXT, created_at TEXT, updated_at TEXT)');
		$db->sql("INSERT INTO users VALUES (1, 'Ada', 'Lovelace', 'ada@example.com', NULL, '2026-01-10', '2026-02-15')");

		return [$db, $registry];
	}

	/** @return array{Database, Registry} */
	private function makePostsDatabase(): array
	{
		$defs = new Definitions();
		$users = $defs->collection('users')->primaryKey('id')->policy(AuthorNamePolicy::class);
		$users->field('id', 'int');
		$users->field('firstName', 'string')->column('first_name');
		$users->field('lastName', 'string')->column('last_name');
		$users->field('name', 'string');

		$posts = $defs->collection('posts')->primaryKey('id')->policy(AllowAllPolicy::class);
		$posts->field('id', 'int');
		$posts->field('userId', 'int')->column('user_id')->nullable(true);
		$posts->field('title', 'string');
		$posts->belongsTo('author', 'users')->innerKey('userId')->outerKey('id');
		$registry = $defs->build();

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, name TEXT)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
		$db->sql("INSERT INTO users VALUES (1, 'Ada', 'Lovelace', 'Ada')");
		$db->sql("INSERT INTO posts VALUES (10, 1, 'Hello'), (11, NULL, 'Orphan')");

		return [$db, $registry];
	}

	/** @return array{Database, Registry} */
	private function makeOrderProductsDatabase(bool $withPolicies = false, bool $writableQuantity = true): array
	{
		$defs = new Definitions();
		$orders = $defs->collection('orders')->primaryKey('id');
		$orders->field('id', 'int');
		$products = $defs->collection('products')->primaryKey('id');
		$products->field('id', 'int');
		$products->field('name', 'string');
		$products->field('price', 'int');
		$items = $defs->collection('order_items')->primaryKey('orderId', 'productId', 'slot');
		$items->field('orderId', 'int')->column('order_id');
		$items->field('productId', 'int')->column('product_id');
		$items->field('slot', 'int');
		$items->field('quantity', 'int')->column('qty');
		$items->belongsTo('product', 'products')->innerKey('productId')->outerKey('id');

		if ($withPolicies) {
			$orders->policy(AllowAllPolicy::class);
			$products->policy(DenyFieldPolicy::class);
			$items->policy(DenyFieldPolicy::class);
		}

		$orders->manyToMany('products', 'products')
			->innerKey('id')->outerKey('id')
			->through('order_items')->innerKey('orderId')->outerKey('productId')
			->expose('quantity', writable: $writableQuantity);

		$registry = $defs->build();
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE products (id INTEGER PRIMARY KEY, name TEXT, price INTEGER)');
		$db->sql('CREATE TABLE order_items (order_id INTEGER, product_id INTEGER, slot INTEGER, qty INTEGER, PRIMARY KEY (order_id, product_id, slot))');
		$db->sql('INSERT INTO orders VALUES (1)');
		$db->sql("INSERT INTO products VALUES (10, 'Keyboard', 1500)");
		$db->sql('INSERT INTO order_items VALUES (1, 10, 1, 2), (1, 10, 2, 5)');

		return [$db, $registry];
	}
}

final readonly class FullName extends Computed
{
	public function __construct(private string $separator = ' ')
	{
	}

	public function name(): string
	{
		return 'fullName';
	}

	public function inputs(): array
	{
		return ['firstName', 'lastName'];
	}

	public function get(array $values): string
	{
		return trim($values['firstName'] . $this->separator . $values['lastName']);
	}
}

final readonly class NullableFullName extends Computed
{
	public function name(): string
	{
		return 'fullName';
	}

	public function inputs(): array
	{
		return ['firstName', 'lastName'];
	}

	public function get(array $values): string
	{
		return trim(($values['firstName'] ?? '') . ' ' . ($values['lastName'] ?? ''));
	}
}

final readonly class LineTotal extends Computed
{
	public function name(): string
	{
		return 'lineTotal';
	}

	public function inputs(): array
	{
		return ['units' => 'quantity', 'price' => 'price'];
	}

	public function get(array $values): int
	{
		return $values['units'] * $values['price'];
	}
}

final readonly class CountingLineTotal extends Computed
{
	public function __construct(private stdClass $counter)
	{
	}

	public function name(): string
	{
		return 'lineTotal';
	}

	public function inputs(): array
	{
		return ['units' => 'quantity', 'price' => 'price'];
	}

	public function get(array $values): int
	{
		++$this->counter->count;

		return $values['units'] * $values['price'];
	}
}

final readonly class AuthorLabel extends Computed
{
	public function name(): string
	{
		return 'label';
	}

	public function inputs(): array
	{
		return ['name' => 'author.name'];
	}

	public function get(array $values): ?string
	{
		return $values['name'];
	}

	/** @return array<string, mixed> */
	public function set(?string $value): array
	{
		return ['author.name' => $value];
	}
}

final readonly class Byline extends Computed
{
	public function name(): string
	{
		return 'byline';
	}

	public function inputs(): array
	{
		return ['title' => 'title', 'authorName' => 'author.name'];
	}

	public function get(array $values): string
	{
		return $values['title'] . ' by ' . ($values['authorName'] ?? 'Anonymous');
	}
}

final readonly class CountingByline extends Computed
{
	public function __construct(private stdClass $counter)
	{
	}

	public function name(): string
	{
		return 'byline';
	}

	public function inputs(): array
	{
		return ['title' => 'title', 'authorName' => 'author.name'];
	}

	public function get(array $values): string
	{
		++$this->counter->count;

		return $values['title'] . ' by ' . ($values['authorName'] ?? 'Anonymous');
	}
}

final readonly class FieldAlias implements SelectionInterface
{
	public function __construct(private string $name, private string $source)
	{
	}

	public function compile(SelectionContext $context): array
	{
		return [$context->field($this->source, as: $this->name)];
	}
}

final readonly class AuditFields implements SelectionInterface
{
	public function compile(SelectionContext $context): array
	{
		return [
			$context->field('createdAt'),
			$context->field('updatedAt'),
		];
	}
}

final readonly class OptionalPhone implements SelectionInterface
{
	public function __construct(private bool $include)
	{
	}

	public function compile(SelectionContext $context): array
	{
		return $this->include ? [$context->field('phone')] : [];
	}
}

final readonly class ContactCard implements SelectionInterface
{
	public function compile(SelectionContext $context): array
	{
		return [
			$context->object('profile', [
				'display' => new FullName(),
				new ObjectSelection('contact', 'email', new OptionalPhone(true)),
			]),
		];
	}
}

final readonly class AuthorSummary implements SelectionInterface
{
	public function compile(SelectionContext $context): array
	{
		return [
			$context->relation('author', [
				'id',
				'display' => new FullName(),
			]),
		];
	}
}

final class AuthorNamePolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return true;
	}

	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function readableFields(OperationContext $context): array
	{
		$allow = is_object($context->user) && ($context->user->allowAuthorName ?? true);

		return $allow ? ['id', 'firstName', 'lastName', 'name'] : ['id', 'firstName', 'lastName'];
	}
}

final class DenyFieldPolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return true;
	}

	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function readableFields(OperationContext $context): array
	{
		$denied = is_object($context->user) ? ($context->user->deny ?? null) : null;

		return array_values(array_filter(
			array_map(static fn ($f) => $f->getName(), iterator_to_array($context->collection->getFields())),
			static fn (string $name): bool => $name !== $denied,
		));
	}
}
