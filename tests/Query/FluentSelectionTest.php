<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use InvalidArgumentException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\Query\SelectTranslator;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Selection\SelectionItem;
use ON\Data\Schema\Computed;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RelationSelection;
use ON\Data\Schema\SelectionContext;
use ON\Data\Schema\SelectionInterface;
use ON\Database\Database;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Throwable;

#[RequiresPhpExtension('pdo_sqlite')]
final class FluentSelectionTest extends TestCase
{
	public function testFluentSelectionWrapperSupportsAliasesTagsMetaAndCopyRemovalOnRootAndRelation(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$runtime = DataRuntime::fromDatabase($db);
		$users = $runtime->query($registry->getCollection('users'));

		$users->select(
			'id',
			new FluentFullName(),
			$users->selection(new FluentFullName(' - '))->as('display')->tag('profile')->meta(['slot' => 'header']),
			$users->selection('email', 'phone')->tag('contact'),
			$users->selection(new FluentAuditFields())->tag('audit'),
		)->orderBy($users->id->asc());

		$users->posts
			->select('id')
			->select($users->posts->selection('title')->tag('summary'))
			->orderBy($users->posts->id->asc());

		self::assertSame([
			'id' => 1,
			'fullName' => 'Ada Lovelace',
			'display' => 'Ada - Lovelace',
			'email' => 'ada@example.com',
			'phone' => null,
			'createdAt' => '2026-01-10',
			'updatedAt' => '2026-02-15',
			'posts' => [
				['id' => 10, 'title' => 'Hello'],
				['id' => 11, 'title' => 'World'],
			],
		], $users->fetchOne(1));

		self::assertTrue($users->hasSelectionTag('profile'));
		self::assertTrue($users->hasSelectionTag('audit'));
		self::assertSame(['slot' => 'header'], $users->getSelections()->getByTag('profile')[0]->getMeta());

		$compact = $users->copy()->withoutSelectionTag('audit', 'contact');
		$compact->posts->withoutSelectionTag('summary');

		self::assertSame([
			'id' => 1,
			'fullName' => 'Ada Lovelace',
			'display' => 'Ada - Lovelace',
			'posts' => [
				['id' => 10],
				['id' => 11],
			],
		], $compact->fetchOne(1));

		// Original query remains untouched
		self::assertTrue($users->hasSelectionTag('audit'));
		self::assertTrue($users->posts->hasSelectionTag('summary'));
	}

	public function testRepeatedAliasesMergeInOneRequestAndAcrossRequestsOnBothLevels(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$users = DataRuntime::fromDatabase($db)->query($registry->getCollection('users'));

		foreach ([$users, $users->posts] as $level) {
			$level->select(
				$level->selection($level->id->as('key'), $level->id->as('key'))->tag('first', ['a' => 1]),
				$level->selection('id')->as('key')->tag('second', ['b' => 2]),
			);
			$level->select($level->selection('id')->as('key')->tag('third'));
			$items = $level->getSelections()->getAll();
			self::assertCount(1, $items);
			self::assertSame(['first', 'second', 'third'], $items[0]->getTags());
			self::assertSame(['a' => 1, 'b' => 2], $items[0]->getMeta());
		}

		$copy = $users->copy()->withoutSelectionTag('first', 'third');
		$copy->posts->withoutSelectionTag('second');
		$copy->posts->orderBy($copy->posts->id->asc());
		self::assertSame(['key' => 1, 'posts' => [['key' => 10], ['key' => 11]]], $copy->fetchOne(1));
		self::assertTrue($users->hasSelectionTag('first'));
		self::assertTrue($users->posts->hasSelectionTag('second'));
	}

	public function testRoutedDottedAliasesMergeWithTheSameChildSelectionInEitherOrder(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		foreach ([true, false] as $childFirst) {
			$posts = DataRuntime::fromDatabase($db)->query($registry->getCollection('posts'));
			$author = $posts->author;
			$local = $author->selection($author->firstName)->as('meta.name')->tag('child');
			if ($childFirst) {
				$author->select($local);
			}
			$posts->select($posts->selection($author->firstName)->as('author.meta.name')->tag('parent'));
			if (! $childFirst) {
				$author->select($local);
			}

			$expected = ['author' => ['meta' => ['name' => 'Ada']]];
			self::assertSame($expected, $posts->fetchOne(10));
			self::assertSame($expected, $posts->copy()->withoutSelectionTag('parent')->fetchOne(10));
			$copy = $posts->copy();
			$copy->author->withoutSelectionTag('child');
			self::assertSame($expected, $copy->fetchOne(10));
		}
	}

	public function testDottedAliasContinuesIntoARelationContributedOnTheChild(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$users = DataRuntime::fromDatabase($db)->query($registry->getCollection('users'));
		$users->select($users->posts->userId->as('posts.writer.code'));
		$users->posts->select(new RelationSelection('author', ['firstName'], as: 'writer'));

		self::assertSame(['writer' => ['firstName' => 'Ada', 'code' => 1]], $users->fetchOne(1)['posts'][0]);
	}

	public function testCopiedStarsShareFieldNodesAcrossDifferentProjections(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$users = DataRuntime::fromDatabase($db)->query($registry->getCollection('users'));
		$users->select($users->all(), $users->posts);
		$copy = $users->copy();
		$copy->select($copy->firstName->as('label'));

		$extended = $copy->getRepresentationSchema();
		$original = $users->getRepresentationSchema();
		self::assertSame($original->getField('firstName'), $extended->getField('firstName'));
		self::assertSame(
			$original->getRelation('posts')->getRelatedSchema()->getField('title'),
			$extended->getRelation('posts')->getRelatedSchema()->getField('title'),
		);
		self::assertNull($original->find('label'));
		self::assertSame('firstName', $extended->getField('label')->getFieldName());
	}

	public function testStarAndExplicitFieldsKeepOrderAndIndependentTags(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$users = DataRuntime::fromDatabase($db)->query($registry->getCollection('users'));
		$expected = $users->fetchOne(1);
		$users->select($users->selection($users->all())->tag('all'), $users->selection('email')->tag('contact'));

		self::assertSame($expected, $users->fetchOne(1));
		self::assertSame($expected, $users->copy()->withoutSelectionTag('contact')->fetchOne(1));
		self::assertSame(['email' => 'ada@example.com'], $users->copy()->withoutSelectionTag('all')->fetchOne(1));
		self::assertCount(2, $users->getSelections());
	}

	public function testStarPermissionsAreEvaluatedOnEachReadAndNeverHideExplicitDenials(): void
	{
		[$db, $registry] = $this->makeBlogDatabase(withPolicies: true);
		$actor = (object) ['denyLastName' => true];
		$runtime = DataRuntime::fromDatabase($db)->forUser($actor);
		$users = $runtime->query($registry->getCollection('users'));
		$explicit = $users->copy();
		$explicit->select($explicit->selection($explicit->all())->tag('api'), 'email');
		foreach ([$users, $explicit] as $query) {
			$actor->denyLastName = true;
			self::assertSame(['id', 'firstName', 'email', 'phone', 'createdAt', 'updatedAt'], array_keys($query->fetchOne(1)));
			$actor->denyLastName = false;
			self::assertSame('Lovelace', $query->fetchOne(1)['lastName']);
		}

		$actor->denyLastName = true;
		$explicit->select('lastName');
		$this->expectException(AccessDeniedException::class);
		$explicit->fetchOne(1);
	}

	public function testApplicationSelectionCanShareOneOfItsOutputsWithAFluentExpression(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$users = DataRuntime::fromDatabase($db)->query($registry->getCollection('users'));
		$summary = new class () implements SelectionInterface {
			public function resolve(SelectionContext $context): array
			{
				return [$context->field('id', 'key'), $context->field('email', 'contact')];
			}
		};
		$users->select(
			$users->selection($summary)->tag('summary', ['source' => 'summary']),
			$users->selection('id')->as('key')->tag('identity', ['source' => 'explicit']),
		);

		self::assertSame(['key' => 1, 'contact' => 'ada@example.com'], $users->fetchOne(1));
		self::assertSame(['source' => 'explicit'], $users->getSelections()->getByTag('identity')[0]->getMeta());
		self::assertSame(['key' => 1], $users->copy()->withoutSelectionTag('summary')->fetchOne(1));
	}

	public function testAliasConflictsLeaveDefaultsAndPreviousSelectionsIntact(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$users = DataRuntime::fromDatabase($db)->query($registry->getCollection('users'));

		foreach ([$users, $users->posts] as $level) {
			$first = $level->id->as('key');
			$second = ($level === $users ? $users->email : $users->posts->title)->as('key');
			$this->assertThrows(InvalidArgumentException::class, static fn () => $level->select($first, $second));
			self::assertTrue($level->getSelections()->hasDefault());

			$level->select($first);
			$list = $level->getSelections();
			$previous = $list->getAll();
			$this->assertThrows(InvalidArgumentException::class, static fn () => $level->reselect($first, $second));
			$this->assertThrows(InvalidArgumentException::class, static fn () => $list->replace(new SelectionItem($first), new SelectionItem($second)));
			$other = clone $list;
			$other->replace(new SelectionItem($level->id->as('extra')), new SelectionItem($second));
			$this->assertThrows(InvalidArgumentException::class, static fn () => $list->merge($other));

			self::assertSame($previous, $list->getAll());
			self::assertSame($level->id, $list->getNamedExpression('key'));
			self::assertFalse($list->hasNamedExpression('extra'));
		}
	}

	public function testDirectSqlTranslationRejectsUnpreparedItemsWithAndWithoutJoinInspection(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$runtime = DataRuntime::fromDatabase($db);
		$translator = new SelectTranslator($db, $runtime->getGateway());
		$users = $runtime->query($registry->getCollection('users'))->select(new FluentFullName());
		$posts = $runtime->query($registry->getCollection('posts'))->select(new FluentAuthorSummary());

		foreach ([$users, $posts] as $query) {
			$original = $query->getSelections()->getAll();
			$this->assertThrows(UnsupportedQueryException::class, static fn () => $translator->translate($query));
			$query->relation($query === $users ? 'posts' : 'author');
			$this->assertThrows(UnsupportedQueryException::class, static fn () => $translator->translate($query));
			self::assertSame($original, $query->getSelections()->getAll());
		}
		self::assertSame(['fullName' => 'Ada Lovelace'], $users->fetchOne(1));
	}

	public function testTaggedComputationsUseAuthoredIdentityEvenInsideGroups(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$runtime = DataRuntime::fromDatabase($db);
		foreach ([false, true] as $grouped) {
			$wrap = static fn (Computed $value) => $grouped ? new ObjectSelection('card', $value) : $value;
			$expected = static fn (array $value) => $grouped ? ['card' => $value] : $value;
			$first = new FluentFullName('01');
			$users = $runtime->query($registry->getCollection('users'));
			$users->select(
				$users->selection($wrap($first))->tag('a'),
				$users->selection($wrap(new FluentFullName('1')))->tag('b'),
			);
			self::assertSame($expected(['fullName' => 'Ada1Lovelace']), $users->copy()->withoutSelectionTag('a')->fetchOne(1));
			self::assertSame($expected(['fullName' => 'Ada01Lovelace']), $users->copy()->withoutSelectionTag('b')->fetchOne(1));
			$this->assertThrows(InvalidSchemaException::class, static fn () => $users->getRepresentationSchema());

			$users->reselect($users->selection($wrap($first))->tag('a'));
			self::assertSame($expected(['fullName' => 'Ada01Lovelace']), $users->fetchOne(1));
			$users->select($users->selection($wrap($first))->tag('b'));
			self::assertSame($expected(['fullName' => 'Ada01Lovelace']), $users->fetchOne(1));
			self::assertSame($expected(['fullName' => 'Ada01Lovelace']), $users->withoutSelectionTag('a')->fetchOne(1));
		}
	}

	public function testNestedGroupsBindEachComputationOnceAndRejectForeignBindings(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$users = DataRuntime::fromDatabase($db)->query($registry->getCollection('users'));
		$count = (object) ['inputs' => 0];
		$value = new readonly class ($count) extends Computed {
			public function __construct(private stdClass $count)
			{
			}

			public function name(): string
			{
				return 'label';
			}

			public function inputs(): array
			{
				++$this->count->inputs;

				return ['firstName'];
			}

			public function get(array $values): string
			{
				return $values['firstName'];
			}
		};
		$users->select(new ObjectSelection('card', new ObjectSelection('header', $value)));
		self::assertSame(['card' => ['header' => ['label' => 'Ada']]], $users->fetchOne(1));
		self::assertSame(1, $count->inputs);

		$this->expectException(InvalidSchemaException::class);
		$users->select(new class () implements SelectionInterface {
			public function resolve(SelectionContext $context): array
			{
				return [(new SelectionContext($context->getCollection()))->field('id')];
			}
		});
	}

	public function testSelectionWrapperValidationAndNoNamedVariadicOverrides(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$runtime = DataRuntime::fromDatabase($db);
		$users = $runtime->query($registry->getCollection('users'));
		$other = $runtime->query($registry->getCollection('users'));

		// Named variadic overrides rejected on both select() and selection()
		$this->assertThrows(InvalidArgumentException::class, static fn () => $users->select(display: new FluentFullName()));
		$this->assertThrows(InvalidArgumentException::class, static fn () => $users->selection(display: 'firstName'));
		$this->assertThrows(InvalidArgumentException::class, static fn () => $users->posts->select(headline: 'title'));
		$this->assertThrows(InvalidArgumentException::class, static fn () => $users->posts->selection(headline: 'title'));

		// Aliasing a multi-item wrapper rejected
		$this->assertThrows(InvalidArgumentException::class, static fn () => $users->selection('email', 'phone')->as('contact'));

		// Foreign query wrapper rejected
		$this->assertThrows(InvalidArgumentException::class, static fn () => $users->select($other->selection('id')));

		// Atomic failure: invalid aliased multi-output leaves existing selections unchanged
		$users->select('id');
		$this->assertThrows(
			InvalidSchemaException::class,
			static fn () => $users->select('email', $users->selection(new FluentAuditFields())->as('audit')),
		);
		self::assertSame(['id'], array_keys($users->getRepresentationSchema()->getNodes()));

		// Aliasing zero-output selection rejected atomically
		$this->assertThrows(
			InvalidSchemaException::class,
			static fn () => $users->select('email', $users->selection(new FluentOptionalPhone(false))->as('phone')),
		);
		self::assertSame(['id'], array_keys($users->getRepresentationSchema()->getNodes()));
	}

	public function testReselectReplacesSelectionsWhilePreservingConstraintsOnRootAndRelation(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$runtime = DataRuntime::fromDatabase($db);
		$users = $runtime->query($registry->getCollection('users'));

		$users->where($users->id->eq(1))->select('id', 'firstName');
		$users->posts
			->where($users->posts->published->eq(true))
			->orderBy($users->posts->id->desc())
			->limit(1)
			->select('id')
			->select('title');

		self::assertSame([
			[
				'id' => 1,
				'firstName' => 'Ada',
				'posts' => [['id' => 10, 'title' => 'Hello']],
			],
		], $users->fetchAll());

		$users->reselect('email');
		$users->posts->reselect('title');

		self::assertSame([
			[
				'email' => 'ada@example.com',
				'posts' => [['title' => 'Hello']],
			],
		], $users->fetchAll());
		self::assertCount(1, $users->getConditions());
		self::assertCount(1, $users->posts->getConditions());
		self::assertSame(1, $users->posts->getLimit());
	}

	public function testBareRelationRefRetainsDefaultStarWhileSoloRelationSelectionSelectsOnlyThatRelation(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$runtime = DataRuntime::fromDatabase($db);
		$postsCol = $registry->getCollection('posts');

		$bare = $runtime->query($postsCol);
		$bare->select($bare->author);
		$bareRow = $bare->fetchOne(10);
		self::assertArrayHasKey('id', $bareRow);
		self::assertArrayHasKey('title', $bareRow);
		self::assertArrayHasKey('author', $bareRow);
		self::assertSame('Ada', $bareRow['author']['firstName']);

		$solo = $runtime->query($postsCol);
		$solo->select(new FluentAuthorSummary());
		self::assertSame([
			'author' => ['id' => 1, 'display' => 'Ada Lovelace'],
		], $solo->fetchOne(10));
	}

	public function testZeroOutputProjectionsPreserveRowCardinalityWithoutWideningStar(): void
	{
		$pdo = new class ('sqlite::memory:') extends PDO {
			/** @var list<string> */
			public array $statements = [];

			public function prepare(string $query, array $options = []): PDOStatement|false
			{
				$this->statements[] = $query;

				return parent::prepare($query, $options);
			}
		};
		[$db, $registry] = $this->makeBlogDatabase($pdo);
		$runtime = DataRuntime::fromDatabase($db);
		$usersCol = $registry->getCollection('users');

		// Detached zero-output root query
		$query = $runtime->query($usersCol)->select(new FluentOptionalPhone(false));
		$pdo->statements = [];
		self::assertSame([[], []], $query->fetchAll());
		self::assertSame([], $query->fetchOne(1));
		self::assertSame([[], []], iterator_to_array($query->iterate(), false));
		foreach ($pdo->statements as $sql) {
			self::assertStringNotContainsString('*', $sql);
			self::assertStringContainsString('__empty', $sql);
		}

		// Reopening resolved empty projection
		$emptySchema = $query->getRepresentationSchema();
		self::assertSame([], array_keys($emptySchema->getNodes()));
		self::assertSame([[], []], $runtime->query($emptySchema)->fetchAll());

		// Removing the last tagged selection never widens to *
		$tagged = $runtime->query($usersCol);
		$tagged->select($tagged->selection('email')->tag('only'));
		$tagged->withoutSelectionTag('only');
		$pdo->statements = [];
		self::assertSame([[], []], $tagged->fetchAll());
		foreach ($pdo->statements as $sql) {
			self::assertStringNotContainsString('*', $sql);
		}

		// Writable zero-output read fetches private PK identity and attaches empty objects
		$session = $runtime->session();
		$pdo->statements = [];
		$writable = $runtime->query($usersCol);
		$writable->select(new FluentOptionalPhone(false))->orderBy($writable->id->asc());
		$list = $writable->to(stdClass::class)->writable($session)->fetchAll();
		self::assertCount(2, $list);
		self::assertSame([], get_object_vars($list[0]));
		self::assertSame(1, $session->representations->getRecord($list[0])->get('id'));
		self::assertSame(2, $session->representations->getRecord($list[1])->get('id'));
		foreach ($pdo->statements as $sql) {
			self::assertStringNotContainsString('*', $sql);
		}

		// Zero-output on relation preserves matching child rows as empty arrays
		$withEmptyPosts = $runtime->query($usersCol)->select('id');
		$withEmptyPosts->posts->select(new FluentOptionalPhone(false));
		self::assertSame(['id' => 1, 'posts' => [[], []]], $withEmptyPosts->fetchOne(1));

		// Keyless collection with empty ObjectSelection preserves rows without PK
		$defs = new Definitions();
		$logs = $defs->collection('logs');
		$logs->field('message', 'string');
		$logRegistry = $defs->build();
		$db->sql('CREATE TABLE logs (message TEXT)');
		$db->sql("INSERT INTO logs VALUES ('a'), ('b')");
		$logRows = $runtime->query($logRegistry->getCollection('logs'))
			->select(new ObjectSelection('meta'))
			->fetchAll();
		self::assertSame([['meta' => []], ['meta' => []]], $logRows);
	}

	public function testRelationContributionsPreserveConstraintsCombineCompatiblyAndSupportTagRemovalAndPolicies(): void
	{
		[$db, $registry] = $this->makeBlogDatabase(withPolicies: true);
		$postsCol = $registry->getCollection('posts');

		$posts = DataRuntime::fromDatabase($db)->forUser((object) ['denyLastName' => false])->query($postsCol);
		$posts->author->select('email')->where($posts->author->id->eq(1));
		$posts->select(
			'title',
			$posts->selection(new FluentAuthorSummary())->tag('card'),
			$posts->selection(new FluentAuthorEmail())->tag('contact'),
		);

		// Authored query's author ref was NOT mutated with AuthorSummary's id/display
		self::assertSame(['email'], array_map(
			static fn ($item) => $item->getSelectionKey(),
			$posts->author->getSelections()->getAll(),
		));

		// Combined result includes existing email + contributed id, display (and preserves author->where!)
		self::assertSame([
			'title' => 'Hello',
			'author' => [
				'email' => 'ada@example.com',
				'id' => 1,
				'display' => 'Ada Lovelace',
			],
		], $posts->fetchOne(10));

		// Post 12 has author 2, filtered out by preserved author->where(id = 1)
		self::assertSame([
			'title' => 'Graph',
			'author' => null,
		], $posts->fetchOne(12));

		// Removing 'card' on a copy drops AuthorSummary while keeping independent author->select('email')
		$copy = $posts->copy()->withoutSelectionTag('card');
		self::assertSame([
			'title' => 'Hello',
			'author' => ['email' => 'ada@example.com'],
		], $copy->fetchOne(10));

		// Authorization inspects contributed relation's private computed inputs BEFORE execution
		$denied = DataRuntime::fromDatabase($db)->forUser((object) ['denyLastName' => true])->query($postsCol);
		$denied->select('title', new FluentAuthorSummary());
		$this->expectException(AccessDeniedException::class);
		$denied->fetchOne(10);
	}

	public function testIncompatibleRelationContributionsAndAliasesAreRejectedAndDerivedSqlLabelsWork(): void
	{
		[$db, $registry] = $this->makeBlogDatabase();
		$runtime = DataRuntime::fromDatabase($db);
		$postsCol = $registry->getCollection('posts');

		// Incompatible collision inside combined relation contributions
		$colliding = $runtime->query($postsCol);
		$colliding->author->select($colliding->author->email->as('display'));
		$colliding->select('title', new FluentAuthorSummary());
		$this->assertThrows(InvalidSchemaException::class, static fn () => $colliding->getRepresentationSchema());

		// The qualified field and the routed foreign key share the author relation.
		$routed = $runtime->query($postsCol);
		$routed->select(
			$routed->author->firstName,
			$routed->id->as('details.code'),
			$routed->userId->as('author.code'),
		);
		self::assertSame([
			'details' => ['code' => 10],
			'author' => ['firstName' => 'Ada', 'code' => 1],
		], $routed->fetchOne(10));

		$forbidden = $runtime->query($postsCol);
		$forbidden->select($forbidden->title->as('author.description'));
		$this->assertThrows(RelationSelectionException::class, static fn () => $forbidden->getRepresentationSchema());

		// Derived SQL outputs: field-only ObjectSelection expands to SQL labels; ComputedNode & relations rejected
		$inner = $runtime->query($postsCol)->select(new ObjectSelection('details', 'id', 'title'));
		$original = $inner->getSelections()->getAll();
		$outer = $runtime->query($inner->as('sub'));
		$outer->orderBy($outer->field('details.id')->asc());
		self::assertSame([
			['details' => ['id' => 10, 'title' => 'Hello']],
			['details' => ['id' => 11, 'title' => 'World']],
			['details' => ['id' => 12, 'title' => 'Graph']],
		], $outer->fetchAll());
		self::assertSame($original, $inner->getSelections()->getAll());

		$withComputed = $runtime->query($registry->getCollection('users'))->select('id', new FluentFullName());
		$this->assertThrows(UnsupportedQueryException::class, static fn () => $withComputed->as('u'));

		$withRelation = $runtime->query($postsCol)->select('id', new FluentAuthorSummary());
		$this->assertThrows(UnsupportedQueryException::class, static fn () => $withRelation->as('p'));

		$emptyDerived = $runtime->query($postsCol)->select(new FluentOptionalPhone(false));
		$this->assertThrows(UnsupportedQueryException::class, static fn () => $runtime->query($emptyDerived->as('e'))->fetchAll());
	}

	/** @param class-string<Throwable> $class */
	private function assertThrows(string $class, callable $fn): void
	{
		try {
			$fn();
			self::fail("Expected {$class}.");
		} catch (Throwable $error) {
			self::assertInstanceOf($class, $error);
		}
	}

	/** @return array{Database, Registry} */
	private function makeBlogDatabase(?PDO $pdo = null, bool $withPolicies = false): array
	{
		$defs = new Definitions();
		$users = $defs->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('firstName', 'string')->column('first_name');
		$users->field('lastName', 'string')->column('last_name');
		$users->field('email', 'string');
		$users->field('phone', 'string')->nullable(true);
		$users->field('createdAt', 'string')->column('created_at');
		$users->field('updatedAt', 'string')->column('updated_at');

		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('userId', 'int')->column('user_id');
		$posts->field('title', 'string');
		$posts->field('published', 'bool');

		if ($withPolicies) {
			$users->policy(FluentUserPolicy::class);
			$posts->policy(AllowAllPolicy::class);
		}

		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId');
		$posts->belongsTo('author', 'users')->innerKey('userId')->outerKey('id');

		$registry = $defs->build();
		$db = $pdo !== null ? Database::fromPdo($pdo) : Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, first_name TEXT, last_name TEXT, email TEXT, phone TEXT, created_at TEXT, updated_at TEXT)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, published INTEGER)');
		$db->sql("INSERT INTO users VALUES (1, 'Ada', 'Lovelace', 'ada@example.com', NULL, '2026-01-10', '2026-02-15')");
		$db->sql("INSERT INTO users VALUES (2, 'Grace', 'Hopper', 'grace@example.com', '555', '2026-01-11', '2026-02-16')");
		$db->sql("INSERT INTO posts VALUES (10, 1, 'Hello', 1), (11, 1, 'World', 0), (12, 2, 'Graph', 1)");

		return [$db, $registry];
	}
}

final readonly class FluentFullName extends Computed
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

final readonly class FluentAuditFields implements SelectionInterface
{
	public function resolve(SelectionContext $context): array
	{
		return [
			$context->field('createdAt'),
			$context->field('updatedAt'),
		];
	}
}

final readonly class FluentOptionalPhone implements SelectionInterface
{
	public function __construct(private bool $include)
	{
	}

	public function resolve(SelectionContext $context): array
	{
		return $this->include ? [$context->field('phone')] : [];
	}
}

final readonly class FluentAuthorSummary implements SelectionInterface
{
	public function resolve(SelectionContext $context): array
	{
		return [
			$context->relation('author', [
				'id',
				'display' => new FluentFullName(),
			]),
		];
	}
}

final readonly class FluentAuthorEmail implements SelectionInterface
{
	public function resolve(SelectionContext $context): array
	{
		return [
			$context->relation('author', ['email']),
		];
	}
}

final class FluentUserPolicy extends AbstractPolicy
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
		$deny = is_object($context->user) && ($context->user->denyLastName ?? false);

		return $deny
			? ['id', 'firstName', 'email', 'phone', 'createdAt', 'updatedAt']
			: ['id', 'firstName', 'lastName', 'email', 'phone', 'createdAt', 'updatedAt'];
	}
}
