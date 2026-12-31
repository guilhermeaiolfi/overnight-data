<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Query;

use DateTimeImmutable;
use InvalidArgumentException;
use ON\Data\Database\Exception\QueryExecutionException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\Query\SelectTranslator;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Exception\RecursiveScopeException;
use ON\Data\Query\Expression\SubqueryExpression;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\JoinType;
use ON\Data\Query\QueryFunction\CompiledExpression;
use ON\Data\Query\QueryFunction\FunctionArguments;
use ON\Data\Query\QueryFunction\FunctionCompilationContextInterface;
use ON\Data\Query\QueryFunction\QueryFunctionInterface;
use ON\Data\Query\QueryFunction\Standard\Temporal\Day;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Schema\SelectionContext;
use ON\Data\Schema\SelectionInterface;
use ON\Database\Database;
use ON\Database\Exception\QueryExecutionException as DatabaseQueryExecutionException;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Tag\TagSet;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\CustomFieldType;

#[RequiresPhpExtension('pdo_sqlite')]
final class SelectExecutionTest extends TestCase
{
	private Database $database;
	private Registry $registry;

	protected function setUp(): void
	{
		$this->database = Database::sqliteMemory('app_');
		$this->database->sql('CREATE TABLE app_users (id INTEGER PRIMARY KEY, name TEXT, manager_id INTEGER, active INTEGER)');
		$this->database->sql('CREATE TABLE app_posts (id INTEGER PRIMARY KEY, author_id INTEGER, published INTEGER, created_at TEXT)');
		$this->database->sql("INSERT INTO app_users VALUES (1, 'ada', 2, 1), (2, 'grace', NULL, 1), (3, 'hidden', NULL, 0)");
		$this->database->sql("
			INSERT INTO app_posts VALUES
				(10, 1, 1, '2026-12-21 09:00:00'),
				(11, 1, 0, '2026-12-21 10:00:00'),
				(12, 3, 1, '2026-12-22 09:00:00')
		");

		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'custom');
		$users->field('managerId', 'int')->column('manager_id')->nullable(true);
		$users->field('active', 'bool');
		$users->belongsTo('manager', 'users')->innerKey('managerId')->outerKey('id');

		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('authorId', 'int')->column('author_id');
		$posts->field('published', 'bool');
		$posts->field('createdAt', 'datetime')->column('created_at');
		$posts->belongsTo('author', 'users')->innerKey('authorId')->outerKey('id');
		$posts->belongsTo('reviewer', 'users')->innerKey('authorId')->outerKey('id');
		$this->registry = $definitions->build();
	}

	public function testDottedAliasesRespectRelationAliasesAndNestedFields(): void
	{
		$query = $this->runtime()->query($this->registry->getCollection('posts'));
		$query->select($query->authorId->as('writer.code'));
		self::assertFalse($query->getRepresentationSchema()->hasRelation('writer'));
		$writer = $query->relation('author', 'writer');
		self::assertTrue($query->getRepresentationSchema()->hasRelation('writer'));
		$query->select($writer->manager->name->as('writer.manager.display'));
		self::assertSame(['writer' => ['code' => 1, 'manager' => ['display' => 'GRACE']]], $query->fetchOne(10));
	}

	public function testRelationFieldsAndPresentationAliasesNestIndependently(): void
	{
		$query = $this->runtime()->query($this->registry->getCollection('posts'));
		$query->select($query->author->name, $query->id->as('post.id'));
		self::assertSame(['post' => ['id' => 10], 'author' => ['name' => 'ADA']], $query->fetchOne(10));
	}

	public function testQualifiedDescendantsAreRelativeToTheirSelectionLevel(): void
	{
		$query = $this->runtime()->query($this->registry->getCollection('posts'));
		$query->select('id', $query->author->manager->name);
		$query->author->select('name', $query->author->manager->id);
		self::assertSame([
			'id' => 10,
			'author' => ['name' => 'ADA', 'manager' => ['name' => 'GRACE', 'id' => 2]],
		], $query->fetchOne(10));
	}

	public function testReopeningPreservesLocalGroupsThatMatchQualifiedFieldNames(): void
	{
		$query = $this->runtime()->query($this->registry->getCollection('posts'));
		$query->select('id');
		$query->author->select(
			$query->author->name->as('author.name'),
			$query->author->manager->name->as('author.manager.name'),
		);
		$expected = [
			'id' => 10,
			'author' => ['author' => ['name' => 'ADA', 'manager' => ['name' => 'GRACE']]],
		];
		self::assertSame($expected, $query->fetchOne(10));

		$reopened = $this->runtime()->query($query->getRepresentationSchema());
		self::assertSame($expected, $reopened->fetchOne(10));
		self::assertTrue($reopened->author->getSelections()->hasNamedExpression('author.name'));
		self::assertTrue($reopened->author->getSelections()->hasNamedExpression('author.manager.name'));
	}

	public function testCustomQualifiedFieldRequestsRouteBeforeReopening(): void
	{
		$query = $this->runtime()->query($this->registry->getCollection('posts'));
		$query->select('id', new class () implements SelectionInterface {
			public function resolve(SelectionContext $context): array
			{
				return [$context->field('author.name'), $context->field('author.manager.name')];
			}
		});
		$expected = ['id' => 10, 'author' => ['name' => 'ADA', 'manager' => ['name' => 'GRACE']]];
		self::assertSame($expected, $query->fetchOne(10));
		self::assertSame($expected, $this->runtime()->query($query->getRepresentationSchema())->fetchOne(10));
	}

	#[TestWith(['load'])]
	#[TestWith(['bare'])]
	#[TestWith(['filter'])]
	public function testQualifiedDescendantKeepsIntermediateDefaultFields(string $mode): void
	{
		$query = $this->runtime()->query($this->registry->getCollection('posts'));
		$query->select('id', $query->author->manager->name);
		match ($mode) {
			'load' => $query->author->load(),
			'bare' => $query->select($query->author),
			'filter' => $query->author->where($query->author->id->eq(1)),
		};
		self::assertSame([
			'id' => 10,
			'author' => ['id' => 1, 'name' => 'ADA', 'managerId' => 2, 'active' => true, 'manager' => ['name' => 'GRACE']],
		], $query->fetchOne(10));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testQualifiedDescendantTraversesIntermediateRelations(bool $hidden): void
	{
		$query = $this->runtime()->query($this->registry->getCollection('posts'));
		$query->author->visible(! $hidden);
		$query->select('id', 'author.manager.name');
		$manager = ['manager' => ['name' => 'GRACE']];
		$expected = ['id' => 10] + ($hidden ? $manager : ['author' => $manager]);

		$schema = $query->getRepresentationSchema();
		self::assertFalse($schema->getRelation('author')->hasScalarSelection());
		self::assertSame($expected, $query->fetchOne(10));
		self::assertSame($expected, $this->runtime()->query($schema)->fetchOne(10));
	}

	public function testPresentationPathsHaveTheSameShapeWhenStreamedOrFetched(): void
	{
		$query = $this->runtime()->query($this->registry->getCollection('posts'));
		$query->select($query->id->as('info.post.id'), $query->published->as('info.active'))->where($query->id->eq(10));
		$expected = ['info' => ['post' => ['id' => 10], 'active' => true]];
		self::assertSame([$expected], iterator_to_array($query->iterate(), false));
		self::assertSame($expected, $query->fetchOne());
		self::assertSame($expected, $this->runtime()->query($query->getRepresentationSchema())->fetchOne(10));
	}

	// SQL-005: a scope can introduce a join and must run once per translation.
	public function testTranslatesOnlyUsedRelationPathsAndPreservesTagsAndQueryState(): void
	{
		$posts = $this->registry->getCollection('posts');
		$users = $this->registry->getCollection('users');
		$scopeCalls = 0;
		$scopes = ScopeSet::empty()
			->with($users, new Scope('policy.active', static fn (FieldSourceInterface $source) => $source->field('active')->eq(true)))
			->with($posts, new Scope('policy.writer', static function (SelectQuery $source) use (&$scopeCalls): ConditionInterface {
				$scopeCalls++;

				return $source->relation('author', 'writer')->field('active')->eq(true);
			}));
		$runtime = $this->runtime(scopes: $scopes);
		$query = $runtime->query($posts);
		$writer = $query->relation('author', 'writer');
		$manager = $writer->relation('manager', 'supervisor');
		$unused = $query->relation('reviewer', 'unused');
		$unused->field('name');
		$manual = $query->join($users, JoinType::INNER, 'declared');
		$manual->on($query->authorId->eq($manual->field('id')));

		$query->select($query->id, $manager->field('name')->as('supervisor.name'))
			->withConditionTags(['user', 'search.published'], static fn (SelectQuery $source) => $source->where(
				$source->published->eq(true),
			), meta: ['origin' => 'test']);
		$originalConditions = $query->getConditionList()->getItems();
		$originalRelations = $query->getRelationRefs();
		[$builder] = (new SelectTranslator($this->database, $runtime->getGateway()))->translate($query);

		self::assertSame(['declared', 'writer', 'writer.supervisor'], array_column($builder->getJoins(), 'alias'));
		[$filter, $scope] = $builder->conditions()->getItems();
		self::assertSame(['user', 'search.published'], $filter->getTagSet()->all());
		self::assertSame(['origin' => 'test'], $filter->getMeta());
		self::assertSame(['policy.writer'], $scope->getTagSet()->all());
		self::assertSame(1, $scopeCalls);
		self::assertSame([['id' => 10, 'supervisor' => ['name' => 'GRACE']]], $query->fetchAll());
		self::assertSame([['id' => 10, 'supervisor' => ['name' => 'GRACE']]], $query->fetchAll());
		self::assertSame(3, $scopeCalls);
		self::assertSame([$manual], $query->getJoins());
		self::assertSame($originalConditions, $query->getConditionList()->getItems());
		self::assertSame($originalRelations, $query->getRelationRefs());
		self::assertFalse($writer->hasJoinedSource());
		self::assertFalse($manager->hasJoinedSource());
		self::assertFalse($unused->hasJoinedSource());
	}

	// SQL-006: a correlated subquery inherits scopes from its enclosing query.
	public function testCorrelatedSelfQueryInheritsScopes(): void
	{
		$users = $this->registry->getCollection('users');
		$scopes = ScopeSet::empty()->with($users, new Scope(
			'policy.active',
			static fn (FieldSourceInterface $source) => $source->field('active')->eq(true),
		));
		$query = $this->runtime(scopes: $scopes)->query($users);
		$manager = new SelectQuery($users);
		$manager->select($manager->name)->where($manager->id->eq($query->managerId));
		$this->database->sql('UPDATE app_users SET manager_id = 3 WHERE id = 2');

		self::assertSame([
			['id' => 1, 'manager' => 'grace'],
			['id' => 2, 'manager' => null],
		], $query->select($query->id, (new SubqueryExpression($manager))->as('manager'))->orderBy($query->id->asc())->fetchAll());
	}

	// V2-SELECT-001: generated aliases must leave explicit JOIN aliases available.
	public function testGeneratedAliasDoesNotReuseAnExplicitJoinAlias(): void
	{
		$users = $this->registry->getCollection('users');
		$scopes = ScopeSet::empty()->with($users, new Scope(
			'policy.active',
			static fn (FieldSourceInterface $source) => $source->field('active')->eq(true),
		));
		$query = $this->runtime(scopes: $scopes)->query($this->registry->getCollection('posts'));
		$manual = $query->join($users, JoinType::LEFT, 'j0');
		$manual->on($query->authorId->eq($manual->field('id')));
		$query->select($query->id, $manual->field('name')->as('declared_name'), $query->author->field('name'))
			->where($query->id->eq(10));

		self::assertSame([
			'id' => 10,
			'declared_name' => 'ADA',
			'author' => ['name' => 'ADA'],
		], $query->fetchOne());
	}

	// SQL-008 and SQL-012: a derived star preserves the backend values and exact output identifiers.
	public function testPrefixedDerivedWindowKeepsDottedOutputNamesAndStorageValues(): void
	{
		$runtime = $this->runtime();
		$posts = $runtime->query($this->registry->getCollection('posts'));
		$position = x()->fn()->rowNumber()->over(partitionBy: $posts->authorId, orderBy: $posts->id->desc());
		$ranked = $posts->select(
			$posts->id,
			$posts->published->as('post.published'),
			$position->as('row.position'),
		)->as('ranked_posts');
		$query = $runtime->query($ranked);
		$query->select($ranked->all())
			->where($ranked->field('row.position')->eq(1))
			->orderBy($ranked->field('id')->asc());

		self::assertSame([
			['id' => 11, 'post' => ['published' => 0], 'row' => ['position' => 1]],
			['id' => 12, 'post' => ['published' => 1], 'row' => ['position' => 1]],
		], $query->fetchAll());
		self::assertSame(['id' => 11, 'post' => ['published' => 0], 'row' => ['position' => 1]], $query->fetchOne());
		self::assertNull($query->getLimit());
		self::assertNull($query->limit(0)->fetchOne());
	}

	public function testUsesRuntimeGatewayForPredicateAndResultConversion(): void
	{
		$runtime = $this->runtime();
		$users = $runtime->query($this->registry->getCollection('users'));

		self::assertSame(['alias' => 'ADA'], $users->select($users->name->as('alias'))->where($users->name->eq('Ada'))->fetchOne());
	}

	public function testTranslatesApplicationAndTemporalFunctionsWithParameters(): void
	{
		$posts = $this->runtime()->query($this->registry->getCollection('posts'));
		$author = $posts->author->field('name');
		$query = $posts->select(
			x()->fn()->call(UpperLabel::class, $author, '!')->as('label'),
			x()->fn()->call(Day::class, $posts->createdAt)->as('day'),
		)->where($posts->id->eq(10));

		self::assertSame(['label' => 'ADA!', 'day' => 21], $query->fetchOne());
	}

	// SQL-002 and SQL-009: a related star projects visible fields while a manual JOIN star keeps the root shape.
	public function testDottedJoinAliasSurvivesRelationLoading(): void
	{
		$query = $this->runtime()->query($this->registry->getCollection('posts'));
		$writer = $query->join($this->registry->getCollection('users'), JoinType::LEFT, 'writer');
		$writer->on($query->authorId->eq($writer->field('id')));
		$query->select('id', $writer->field('name')->as('info.by'));
		self::assertSame(['id' => 10, 'info' => ['by' => 'ADA']], $query->fetchOne(10));
		$query->author->select('id');
		self::assertSame(['id' => 10, 'info' => ['by' => 'ADA'], 'author' => ['id' => 1]], $query->fetchOne(10));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('original manual join');
		$this->runtime()->query($query->getRepresentationSchema());
	}

	public function testRelatedAndManualJoinedStarsFollowThePublicProjection(): void
	{
		$runtime = $this->runtime();
		$posts = $this->registry->getCollection('posts');
		$related = $runtime->query($posts);
		$related->select($related->author->all())->where($related->id->eq(10));
		[, $columns] = (new SelectTranslator($this->database, $runtime->getGateway()))->translate($related);
		self::assertSame(['id', 'name', 'managerId', 'active'], array_column($columns, 'logical'));
		$derived = $related->as('authors');
		self::assertSame(['id', 'name', 'managerId', 'active'], $derived->selectionNames());
		self::assertSame(['id' => 1], $runtime->query($derived)->select($derived->id)->fetchOne());
		self::assertSame($related->author->all(), $related->getSelections()->getAll()[0]->getExpression());
		self::assertSame([
			'id' => 1,
			'name' => 'ADA',
			'managerId' => 2,
			'active' => true,
		], $related->fetchOne());
		self::assertSame([], $related->getJoins());

		$manual = $runtime->query($posts);
		$joined = $manual->join($this->registry->getCollection('users'), JoinType::LEFT, 'writer');
		$joined->on($manual->authorId->eq($joined->field('id')));
		$manual->select($manual->id, $joined->all())->where($manual->id->eq(10));
		self::assertSame(['id' => 10], $manual->fetchOne());
	}

	// SQL-001: direct target columns use the factory, and a relation predicate selects identities.
	public function testBulkTranslationUsesTheFactoryOnlyForDirectTargetColumns(): void
	{
		$runtime = $this->runtime();
		$posts = $this->registry->getCollection('posts');
		$translator = new SelectTranslator($this->database, $runtime->getGateway());
		$columns = [];
		$field = static function (CollectionInterface $collection, FieldInterface $field, string $qualifier) use (&$columns): ColumnExpr {
			$columns[] = [$collection->getName(), $field->getName(), $field->getColumn(), $qualifier];

			return new ColumnExpr($field->getColumn(), $qualifier);
		};
		$direct = $runtime->query($posts);
		$direct->withConditionTags('user.filter', static fn (SelectQuery $query) => $query->where(
			$query->authorId->eq(1),
		), meta: ['origin' => 'bulk']);
		$translated = $translator->translateBulk($direct, $field);
		self::assertSame('direct', $translated['mode']);
		self::assertSame([['posts', 'authorId', 'author_id', 'app_posts']], $columns);
		self::assertInstanceOf(TagSet::class, $translated['conditions'][0]['tags']);
		self::assertSame(['user.filter'], $translated['conditions'][0]['tags']->all());
		self::assertSame(['origin' => 'bulk'], $translated['conditions'][0]['meta']);
		self::assertSame([['id' => 10], ['id' => 11]], $this->database->table('posts')->select()
			->select(Expr::column('id'))->where(...$translated['userConditions'])->orderBy(Expr::column('id')->asc())->fetchAll());

		$joined = $runtime->query($posts);
		$joined->select($joined->createdAt)->where($joined->author->field('name')->eq('Ada'))->orderBy($joined->id->asc());
		$selections = $joined->getSelections()->getAll();
		$translated = $translator->translateBulk($joined, $field);
		self::assertSame('subquery', $translated['mode']);
		self::assertCount(1, $columns);
		self::assertSame([['id' => 10], ['id' => 11]], $translated['builder']->fetchAll());
		self::assertSame($selections, $joined->getSelections()->getAll());
		self::assertSame([], $joined->getJoins());
	}

	// SQL-007: recursive scopes are diagnosed separately from backend query failures.
	public function testRejectsRecursiveScope(): void
	{
		$posts = $this->registry->getCollection('posts');
		$scopes = ScopeSet::empty()->with($posts, new Scope(
			'policy.recursive',
			static fn () => x()->exists(new SelectQuery($posts)),
		));

		$this->expectException(RecursiveScopeException::class);
		$this->expectExceptionMessage('posts:policy.recursive');
		$this->runtime(scopes: $scopes)->query($posts)->fetchAll();
	}

	// SQL-010: conversion may fail after iteration has already yielded a row.
	public function testIterateWrapsConversionFailureAfterYieldingValidRows(): void
	{
		$this->database->sql("UPDATE app_posts SET created_at = 'invalid-datetime' WHERE id = 11");
		$posts = $this->runtime()->query($this->registry->getCollection('posts'));
		$rows = [];

		try {
			foreach ($posts->select($posts->id, $posts->createdAt)->orderBy($posts->id->asc())->iterate() as $row) {
				$rows[] = $row;
			}
		} catch (QueryExecutionException $exception) {
			self::assertStringContainsString("definition 'posts'", $exception->getMessage());
			self::assertNotNull($exception->getPrevious());
			self::assertCount(1, $rows);
			self::assertSame(10, $rows[0]['id']);
			self::assertInstanceOf(DateTimeImmutable::class, $rows[0]['createdAt']);

			return;
		}
		self::fail('Expected the invalid storage value to interrupt iteration.');
	}

	public function testIterateWrapsDatabaseFailureWithItsCause(): void
	{
		$posts = $this->runtime()->query($this->registry->getCollection('posts'));
		$rows = $posts->iterate();
		$this->database->sql('DROP TABLE app_posts');

		try {
			iterator_to_array($rows);
		} catch (QueryExecutionException $exception) {
			self::assertStringContainsString("definition 'posts'", $exception->getMessage());
			self::assertInstanceOf(DatabaseQueryExecutionException::class, $exception->getPrevious());

			return;
		}
		self::fail('Expected iteration to fail when preparing the physical SELECT.');
	}

	// SQL-011: a scope predicate cannot stand in for the explicit link.
	public function testRejectsJoinWithoutOnEvenWhenItsCollectionHasAScope(): void
	{
		$users = $this->registry->getCollection('users');
		$scopes = ScopeSet::empty()->with($users, new Scope(
			'policy.active',
			static fn (FieldSourceInterface $source) => $source->field('active')->eq(true),
		));
		$query = $this->runtime(scopes: $scopes)->query($this->registry->getCollection('posts'));
		$query->join($users, JoinType::LEFT, 'unlinked');

		$this->expectException(UnsupportedQueryException::class);
		$this->expectExceptionMessage('Join "unlinked" requires at least one ON condition.');
		$query->fetchAll();
	}

	// SQL-013: cyclic queries are rejected before compilation.
	#[TestWith([false])]
	#[TestWith([true])]
	public function testRejectsCyclicQueryGraph(bool $applyScope): void
	{
		$posts = $this->registry->getCollection('posts');
		$scopes = $applyScope ? ScopeSet::empty()->with($posts, new Scope(
			'policy.published',
			static fn (FieldSourceInterface $source) => $source->field('published')->eq(true),
		)) : null;
		$query = $this->runtime(scopes: $scopes)->query($posts);
		$query->select((new SubqueryExpression($query))->as('cycle'));

		$this->expectException(UnsupportedQueryException::class);
		$this->expectExceptionMessage('Cyclic query references are not supported.');
		$query->fetchAll();
	}

	private function runtime(?ScopeSet $scopes = null): DataRuntime
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(CustomFieldType::class);

		return SqlRuntimeFactory::fromDatabase($this->database, gateway: $gateway, scopes: $scopes);
	}
}

final class UpperLabel implements QueryFunctionInterface
{
	public function compile(FunctionCompilationContextInterface $context, FunctionArguments $arguments): CompiledExpression
	{
		$label = $context->compile(x()->concat($arguments->expression(0), $arguments->expression(1)));

		return $context->sql('UPPER(' . $label->getSql() . ')', $label->getParameters());
	}
}
