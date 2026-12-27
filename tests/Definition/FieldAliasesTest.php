<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use DateTimeImmutable;
use InvalidArgumentException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Policy\PolicyGate;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class FieldAliasesTest extends TestCase
{
	public function testCanonicalRepresentativePrefersPrimaryKeyRegardlessOfDeclarationOrder(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items');
		$items->field('legacyId', 'int')->column('item_id');
		$items->field('id', 'int')->column('item_id');
		$items->field('title', 'string')->column('caption');
		$items->field('internalTitle', 'string')->column('caption');
		$items->field('notes', 'string');

		// Before primaryKey() is set on the mutable collection, declaration order governs.
		self::assertSame('legacyId', $items->fieldAliases()->canonical('id'));

		$items->primaryKey('id');
		$built = $definitions->build();

		foreach ([$built, Registry::fromArray($built->toArray())] as $registry) {
			$collection = $registry->getCollection('items');
			self::assertNotNull($collection);
			$aliases = $collection->fieldAliases();

			self::assertFalse($aliases->isEmpty());
			self::assertSame('id', $aliases->canonical('id'));
			self::assertSame('id', $aliases->canonical('legacyId'));
			self::assertSame(['id', 'legacyId'], $aliases->group('legacyId'));
			self::assertSame(['id', 'legacyId'], $aliases->group('id'));

			self::assertSame('title', $aliases->canonical('title'));
			self::assertSame('title', $aliases->canonical('internalTitle'));
			self::assertSame(['title', 'internalTitle'], $aliases->group('internalTitle'));

			self::assertSame('notes', $aliases->canonical('notes'));
			self::assertSame(['notes'], $aliases->group('notes'));
			self::assertSame(['id', 'title', 'notes'], $aliases->canonicalTuple(['legacyId', 'internalTitle', 'notes']));
			self::assertSame(
				['id', 'legacyId', 'notes', 'title', 'internalTitle'],
				$aliases->expandNames(['legacyId', 'notes', 'internalTitle', 'id']),
			);
		}
	}

	public function testOverlappingFieldAndPhysicalColumnNamesStayIsolated(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int')->column('item_id');
		// Swapped logical/physical names must never be treated as aliases.
		$items->field('a', 'string')->column('b');
		$items->field('b', 'string')->column('a');
		// Logical field 'shared' maps to 'other', while 'first' and 'second' share physical column 'shared'.
		$items->field('first', 'string')->column('shared');
		$items->field('second', 'string')->column('shared');
		$items->field('shared', 'string')->column('other');
		$collection = $definitions->build()->getCollection('items');
		self::assertNotNull($collection);

		$aliases = $collection->fieldAliases();
		self::assertSame(['a'], $aliases->group('a'));
		self::assertSame(['b'], $aliases->group('b'));
		self::assertSame(['shared'], $aliases->group('shared'));
		self::assertSame(['first', 'second'], $aliases->group('first'));
		self::assertSame(['first', 'second'], $aliases->group('second'));

		$expanded = $aliases->expandValues(['a' => 'alpha', 'b' => 'beta', 'first' => 'one', 'shared' => 'two']);
		self::assertSame(
			['a' => 'alpha', 'b' => 'beta', 'first' => 'one', 'shared' => 'two', 'second' => 'one'],
			$expanded,
		);

		self::assertSame(
			['id' => 1, 'b' => 'from-col-a', 'a' => 'from-col-b', 'first' => 'from-shared', 'second' => 'from-shared', 'shared' => 'from-other'],
			$collection->mapRowFromColumns([
				'item_id' => 1,
				'a' => 'from-col-a',
				'b' => 'from-col-b',
				'shared' => 'from-shared',
				'other' => 'from-other',
			]),
		);
	}

	public function testExpandValuesEnforcesCanonicalPhpEqualityAndRejectsConflicts(): void
	{
		$definitions = new Definitions();
		$events = $definitions->collection('events')->primaryKey('id');
		$events->field('id', 'int');
		$events->field('occurredAt', 'datetime')->column('occurred_at');
		$events->field('happenedAt', 'datetime')->column('occurred_at');
		$events->field('count', 'int')->column('total_count');
		$events->field('total', 'int')->column('total_count');
		$collection = $definitions->build()->getCollection('events');
		self::assertNotNull($collection);

		$aliases = $collection->fieldAliases();
		$t1 = new DateTimeImmutable('2026-01-01T12:00:00+00:00');
		$t2 = new DateTimeImmutable('2026-01-01T12:00:00+00:00');
		$t3 = new DateTimeImmutable('2026-01-02T12:00:00+00:00');

		$expanded = $aliases->expandValues(['occurredAt' => $t1, 'happenedAt' => $t2, 'count' => null]);
		self::assertSame($t1, $expanded['occurredAt']);
		self::assertNull($expanded['total']);

		try {
			$aliases->expandValues(['count' => 1, 'total' => '1']);
			self::fail('Strict scalar mismatch between aliases must fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("Conflicting aliases 'count' and 'total' on 'events'.", $error->getMessage());
		}

		try {
			$aliases->expandValues(['count' => null, 'total' => 0]);
			self::fail('Explicit null vs scalar alias conflict must fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting aliases', $error->getMessage());
		}

		$this->expectException(InvalidArgumentException::class);
		$aliases->expandValues(['occurredAt' => $t1, 'happenedAt' => $t3]);
	}

	public function testRecordKeyExtractionResolvesOnlyLogicalAliasesOfPrimaryFields(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('tenant', 'id');
		$items->field('tenant', 'int');
		$items->field('legacyId', 'int')->column('item_id');
		$items->field('id', 'int')->column('item_id');
		$collection = $definitions->build()->getCollection('items');
		self::assertNotNull($collection);

		$row = ['legacyId' => 12, 'tenant' => 2, 'item_id' => 99];
		$expected = ['tenant' => 2, 'id' => 12];
		self::assertSame($expected, $collection->getKeyFromRecord($row)->getValues());
		self::assertSame($expected, $collection->getKeyFromRecord($row + ['id' => 12])->getValues());

		$this->expectException(InvalidPrimaryKeyException::class);
		$this->expectExceptionMessage('Conflicting aliases');
		$collection->getKeyFromRecord($row + ['id' => 10]);
	}

	public function testIndexesPrimaryKeysAndKeyConflictsRespectConsolidatedAliases(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')
			->primaryKey('id')
			->unique(['tenant', 'code'])
			->index(['codeAlias']);
		$items->field('legacyId', 'int')->column('item_id');
		$items->field('id', 'int')->column('item_id');
		$items->field('tenant', 'int');
		$items->field('code', 'string')->column('item_code');
		$items->field('codeAlias', 'string')->column('item_code');
		$collection = $definitions->build()->getCollection('items');
		self::assertNotNull($collection);

		$store = new RecordStore();
		$record = $store->ingest($collection, ['legacyId' => 10, 'tenant' => 2, 'codeAlias' => 'sku-1']);

		self::assertTrue($record->hasKey());
		self::assertSame(['id' => 10], $record->primaryKeyMap());
		self::assertSame($record, $store->find($collection->getKey(10)));
		self::assertSame($record, $store->findUnique($collection, ['legacyId'], [10]));
		self::assertSame($record, $store->findUnique($collection, ['tenant', 'code'], [2, 'sku-1']));
		self::assertSame($record, $store->findUnique($collection, ['tenant', 'codeAlias'], [2, 'sku-1']));
		self::assertSame([$record], $store->findBy($collection, ['code'], ['sku-1']));
		self::assertSame([$record], $store->findBy($collection, ['codeAlias'], ['sku-1']));

		// Forgetting a PK alias must not drop the primary key.
		$record->forgetFields(['legacyId', 'codeAlias']);
		self::assertTrue($record->has('id'));
		self::assertTrue($record->has('legacyId'));
		self::assertFalse($record->has('code'));
		self::assertFalse($record->has('codeAlias'));

		// Key::conflictingIdentityField checks PK aliases as well as the declared PK name.
		$key = $collection->getKey(10);
		self::assertNull($key->conflictingIdentityField(['legacyId' => 10]));
		self::assertNull($key->conflictingIdentityField(['legacyId' => null]));
		self::assertSame('id', $key->conflictingIdentityField(['legacyId' => 99]));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testPolicyAuthorizationAndOrmAdoptPreserveSharedAliasesAndOverlappingNames(): void
	{
		$definitions = new Definitions();
		$articles = $definitions->collection('articles')
			->policy(AliasBoundaryPolicy::class)
			->primaryKey('id');
		$articles->field('legacyId', 'int')->column('article_id');
		$articles->field('id', 'int')->column('article_id');
		$articles->field('title', 'string')->column('caption');
		$articles->field('internalTitle', 'string')->column('caption');
		// Logical field named 'caption' on a distinct physical column must not inherit 'title'/'internalTitle' restrictions.
		$articles->field('caption', 'string')->column('subtitle');
		$collection = $definitions->build()->getCollection('articles');
		self::assertNotNull($collection);

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE articles (article_id INTEGER PRIMARY KEY, caption TEXT, subtitle TEXT)');
		$db->sql("INSERT INTO articles VALUES (1, 'Secret', 'Public subtitle')");

		$runtime = DataRuntime::fromDatabase($db);
		$editor = ['role' => 'editor'];
		$admin = ['role' => 'admin'];

		// Editor can read 'id', 'legacyId', and independent 'caption', but neither 'title' nor 'internalTitle'.
		self::assertSame(
			[['legacyId' => 1, 'id' => 1, 'caption' => 'Public subtitle']],
			$runtime->forUser($editor)->query($collection)->fetchAll(),
		);
		self::assertTrue((new PolicyGate())->can(new OperationContext($collection, Action::Update, $editor, data: ['caption' => 'Updated'])));
		self::assertFalse((new PolicyGate())->can(new OperationContext($collection, Action::Update, $editor, data: ['title' => 'Blocked'])));

		try {
			$runtime->forUser($editor)->query($collection)->select('title')->fetchAll();
			self::fail('Reading a shared-column alias with a restricted sibling must be denied.');
		} catch (AccessDeniedException) {
		}

		// Admin can read and write shared aliases, and conflicting values fail before SQL.
		self::assertSame(
			[['id' => 1, 'title' => 'Secret', 'internalTitle' => 'Secret', 'caption' => 'Public subtitle']],
			$runtime->forUser($admin)->query($collection)->select('id', 'title', 'internalTitle', 'caption')->fetchAll(),
		);

		$session = $runtime->forUser($admin)->session();
		$session->update(['title' => 'A', 'internalTitle' => 'B'], $collection)->identity(1);

		try {
			$session->flush();
			self::fail('Conflicting alias values in write payload must fail.');
		} catch (InvalidArgumentException|RuntimeException $error) {
			self::assertStringContainsString('Conflicting aliases', $error->getMessage());
		}

		// Adopting a DTO whose PK alias disagrees with the explicit key must fail immediately.
		$schema = new RepresentationSchema($collection, ['legacyId', 'caption']);
		$dto = new stdClass();
		$dto->legacyId = 999;
		$dto->caption = 'Mismatch';

		$adoptSession = $runtime->session();
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Conflicting identity on adopt('articles'): DTO path 'legacyId' disagrees with explicit key field 'id'.");
		$adoptSession->adopt($dto, $schema, 1);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testDiscoveredNestedChildIgnoresNullPrimaryKeyAliasAndRejectsAssignedPrimaryKeyAlias(): void
	{
		$definitions = new Definitions();
		$authors = $definitions->collection('authors')->primaryKey('id');
		$authors->field('id', 'int')->autoIncrement(true);
		$authors->field('name', 'string');
		$authors->hasMany('books', 'books')->innerKey('id')->outerKey('authorId');

		$books = $definitions->collection('books')->primaryKey('id');
		$books->field('legacyId', 'int')->column('book_id')->nullable(true);
		$books->field('id', 'int')->column('book_id')->autoIncrement(true);
		$books->field('authorId', 'int')->column('author_id');
		$books->field('title', 'string');

		$registry = $definitions->build();
		$authorsCollection = $registry->getCollection('authors');
		self::assertNotNull($authorsCollection);

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE authors (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$db->sql('CREATE TABLE books (book_id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER NOT NULL, title TEXT NOT NULL)');

		$runtime = DataRuntime::fromDatabase($db);
		$schema = new RepresentationSchema($authorsCollection, ['id', 'name', 'books' => ['id', 'title']]);

		$author = new stdClass();
		$author->name = 'Ada';
		$child = new stdClass();
		$child->legacyId = null;
		$child->title = 'Analytical Engine';
		$author->books = [$child];

		$session = $runtime->session();
		$session->create($author, $schema);
		self::assertTrue($session->flush());
		self::assertSame([['title' => 'Analytical Engine']], $db->fetchAll('SELECT title FROM books'));

		$ambiguousAuthor = new stdClass();
		$ambiguousAuthor->name = 'Grace';
		$ambiguousChild = new stdClass();
		$ambiguousChild->legacyId = 55;
		$ambiguousChild->title = 'Compilers';
		$ambiguousAuthor->books = [$ambiguousChild];

		$secondSession = $runtime->session();
		$secondSession->create($ambiguousAuthor, $schema);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage("Ambiguous identity on 'books'");
		$secondSession->flush();
	}
}

final class AliasBoundaryPolicy extends AbstractPolicy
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

	public function readableFields(OperationContext $context): array
	{
		return ($context->user['role'] ?? null) === 'admin'
			? ['*']
			: ['id', 'legacyId', 'title', 'caption'];
	}

	public function writableFields(OperationContext $context): array
	{
		return ($context->user['role'] ?? null) === 'admin'
			? ['*']
			: ['title', 'caption'];
	}
}
