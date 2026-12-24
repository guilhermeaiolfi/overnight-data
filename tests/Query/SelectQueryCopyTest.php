<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Query\Condition\ExistsCondition;
use ON\Data\Query\Exception\DuplicateDerivedOutputColumnException;
use ON\Data\Query\Exception\UnknownQueryFieldException;
use ON\Data\Query\Expression\SourceFieldExpression;
use ON\Data\Query\Expression\SubqueryExpression;
use function ON\Data\Query\query;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use PHPUnit\Framework\TestCase;
use stdClass;

final class SelectQueryCopyTest extends TestCase
{
	public function testCopyYieldsNewRootAndLeavesOriginalUnchanged(): void
	{
		$users = $this->makeQuery('users');
		$users->where(x()->eq($users->name, 'Ada'))->limit(1)->to(stdClass::class);
		$conditions = $users->getConditions();

		$copy = $users->copy();

		self::assertNotSame($users, $copy);
		self::assertSame($conditions, $users->getConditions());
		self::assertCount(1, $users->getConditions());
		self::assertSame(1, $users->getLimit());
		self::assertSame(stdClass::class, $users->getResultClass());
		self::assertCount(1, $copy->getConditions());
		self::assertSame(1, $copy->getLimit());
		self::assertSame(stdClass::class, $copy->getResultClass());
		self::assertNotSame($users->getConditions()[0], $copy->getConditions()[0]);
	}

	public function testCopyPreservesExecutorBinding(): void
	{
		$executor = new class () implements QueryExecutorInterface {
			public ?SelectQuery $executedQuery = null;

			public function fetchAll(SelectQuery $query): array
			{
				$this->executedQuery = $query;

				return [['id' => 7, 'name' => 'Ada']];
			}

			public function fetchOne(SelectQuery $query): ?array
			{
				return null;
			}

			public function iterate(SelectQuery $query): iterable
			{
				return [];
			}
		};

		$users = new SelectQuery($this->makeRegistry()->getCollection('users'), $executor);
		$copy = $users->copy();

		self::assertTrue($copy->isExecutable());
		self::assertSame([['id' => 7, 'name' => 'Ada']], $copy->fetchAll());
		self::assertSame($copy, $executor->executedQuery);
	}

	public function testCopyPreservesSelectionsWithCollidingResultNamesForExecutorValidation(): void
	{
		$query = $this->makeQuery('users');
		$query->select($query->id, $query->name->as('id'));

		$copy = $query->copy();

		self::assertCount(2, $copy->getSelections());
		self::assertSame(
			['id', 'id'],
			array_map(static fn ($item): string => $item->getSelectionKey(), $copy->getSelections()->getAll()),
		);
	}

	public function testCopySharesDerivedFromInstance(): void
	{
		$inner = $this->makeQuery('users')->select(x()->literal(1)->as('marker'));
		$derived = $inner->as('derived_users');
		$outer = query($derived);
		$copy = $outer->copy();

		self::assertSame($derived, $outer->getFrom());
		self::assertSame($outer->getFrom(), $copy->getFrom());
	}

	public function testCopyRemountsExistsSubquery(): void
	{
		$users = $this->makeQuery('users');
		$users->where(x()->exists($users->relatedQuery($users->posts)));

		$copy = $users->copy();
		$condition = $copy->getConditions()[0];
		self::assertInstanceOf(ExistsCondition::class, $condition);
		self::assertNotSame(
			$users->getConditions()[0]->getQuery(),
			$condition->getQuery(),
		);
		self::assertSame($copy, $condition->getQuery()->getConditions()[0]->getRight()->getSource());
	}

	public function testCopyRemountsScalarSubqueryExpression(): void
	{
		$users = $this->makeQuery('users');
		$scalar = $users->relatedQuery($users->posts)->select($users->posts->id)->limit(1);
		$users->select((new SubqueryExpression($scalar))->as('post_id'));

		$copy = $users->copy();
		$expression = $copy->getSelections()->getNamedExpression('post_id');
		self::assertInstanceOf(SubqueryExpression::class, $expression);
		self::assertNotSame($scalar, $expression->getQuery());
	}

	/** SQL-013: a scoped fetch copies its query before the executor can reject a cycle. */
	public function testScopedFetchRejectsCyclicSubqueryBeforeExecution(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$scopes = ScopeSet::empty()->with($users, new Scope('named', static fn ($source) => $source->field('name')->isNotNull()));
		$executor = $this->createMock(QueryExecutorInterface::class);
		$executor->expects(self::never())->method('fetchAll');
		$query = new SelectQuery($users, $executor, scopeContext: ScopeContext::fromSet($scopes));
		$query->select((new SubqueryExpression($query))->as('cycle'));

		$this->expectException(UnsupportedQueryException::class);
		$this->expectExceptionMessage('Cyclic query references are not supported.');
		$query->fetchAll();
	}

	public function testCopyAcceptsTheSameSubqueryInSiblingSelections(): void
	{
		$query = $this->makeQuery('users');
		$subquery = $query->relatedQuery($query->posts)->limit(1);
		$value = new SubqueryExpression($subquery);
		$query->select($value->as('first'), $value->as('second'));

		$selections = $query->copy()->getSelections();
		$first = $selections->getNamedExpression('first');
		$second = $selections->getNamedExpression('second');
		self::assertInstanceOf(SubqueryExpression::class, $first);
		self::assertInstanceOf(SubqueryExpression::class, $second);
		foreach ([$first, $second] as $selection) {
			self::assertNotSame($subquery, $selection->getQuery());
			self::assertSame(1, $selection->getQuery()->getLimit());
		}
	}

	public function testAliasedQueryRejectsUnprojectedCollectionFields(): void
	{
		$users = $this->makeQuery('users')->select(x()->literal(1)->as('marker'));
		$derived = $users->as('count_rows');

		$this->expectException(UnknownQueryFieldException::class);
		$derived->field('id');
	}

	public function testDerivedDefaultStarExposesVisibleFieldNames(): void
	{
		$posts = $this->makeQuery('posts');
		$derived = $posts->as('posts_view');

		self::assertInstanceOf(SourceFieldExpression::class, $derived->field('id'));
		self::assertSame('id', $derived->field('id')->getName());
		self::assertContains('id', $derived->selectionNames());
		self::assertContains('title', $derived->selectionNames());
		self::assertNotContains('*', $derived->selectionNames());
	}

	public function testNestedDerivedExposesCanonicalFieldNames(): void
	{
		$posts = $this->makeQuery('posts');
		$first = $posts->as('first');
		$middle = query($first)->select($first->field('id'));
		$second = $middle->as('second');

		self::assertInstanceOf(SourceFieldExpression::class, $second->field('id'));
		self::assertSame(['id'], $second->selectionNames());
	}

	public function testDerivedRelatedFieldRefExposesFieldNameNotPathKey(): void
	{
		$users = $this->makeQuery('users');
		$derived = $users->select($users->company->id)->as('users_view');

		self::assertSame('company.id', $users->company->id->getSelectionKey());
		self::assertSame(['id'], $derived->selectionNames());
		self::assertInstanceOf(SourceFieldExpression::class, $derived->field('id'));
	}

	public function testDerivedRejectsCollidingCanonicalOutputNames(): void
	{
		$users = $this->makeQuery('users');

		$this->expectException(DuplicateDerivedOutputColumnException::class);
		$this->expectExceptionMessage("duplicate output column 'id'");

		$users
			->select($users->id, $users->company->id)
			->as('user_company');
	}

	public function testDerivedAcceptsAliasedCollidingFieldNames(): void
	{
		$users = $this->makeQuery('users');
		$derived = $users
			->select($users->id, $users->company->id->as('company_id'))
			->as('user_company');

		self::assertSame(['id', 'company_id'], $derived->selectionNames());
		self::assertInstanceOf(SourceFieldExpression::class, $derived->field('company_id'));
	}

	public function testAliasedQueryExposesProjectedSelectionKeys(): void
	{
		$users = $this->makeQuery('users')->select(x()->literal(1)->as('marker'));
		$derived = $users->as('count_rows');

		self::assertInstanceOf(SourceFieldExpression::class, $derived->field('marker'));
	}

	public function testCopyPreservesSelectedRelations(): void
	{
		$users = $this->makeQuery('users');
		$users->posts->load();

		$copy = $users->copy();

		self::assertTrue($users->posts->isSelected());
		self::assertTrue($copy->posts->isSelected());
		self::assertTrue($copy->hasSelectedRelations());
	}

	private function makeQuery(string $collection): SelectQuery
	{
		return query($this->makeRegistry()->getCollection($collection));
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();

		$companies = $definitions->collection('companies');
		$companies->field('id', 'int');
		$companies->field('name', 'string');
		$companies->primaryKey('id');

		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('companyId', 'int')->nullable(true);
		$users->belongsTo('company', 'companies')->innerKey('companyId')->outerKey('id')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId')->end();
		$users->primaryKey('id');

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->field('userId', 'int');
		$posts->field('title', 'string');
		$posts->primaryKey('id');
		$registry = $definitions->build();

		return $registry;
	}
}
