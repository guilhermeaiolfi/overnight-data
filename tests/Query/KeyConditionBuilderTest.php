<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Query\Condition\ComparisonCondition;
use ON\Data\Query\Condition\ComparisonOperator;
use ON\Data\Query\Condition\InCondition;
use ON\Data\Query\Condition\LogicalCondition;
use ON\Data\Query\Condition\LogicalOperator;
use ON\Data\Query\Expression\LiteralExpression;
use ON\Data\Query\JoinType;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use PHPUnit\Framework\TestCase;

final class KeyConditionBuilderTest extends TestCase
{
	public function testJoinOnKeysAddsOneConditionPerPairAndPreservesTags(): void
	{
		$registry = $this->makeRegistry();
		$query = new SelectQuery($registry->getCollection('articles'));
		$join = $query->join($registry->getCollection('article_tags'), JoinType::INNER, 'article_tags');
		$pairing = RelationKeyPairing::from(['tenant_id', 'slug'], ['article_tenant_id', 'article_slug']);

		$returned = $join->withConditionTags('custom', static fn () => $join->onKeys($pairing));

		self::assertSame($join, $returned);
		$conditions = $join->getConditions();
		self::assertCount(2, $conditions);

		foreach ($conditions as $index => $condition) {
			self::assertInstanceOf(ComparisonCondition::class, $condition);
			self::assertSame(ComparisonOperator::EQ, $condition->getOperator());
			self::assertSame($pairing->getLeftFields()[$index], $condition->getLeft()->getName());
			self::assertSame($query, $condition->getLeft()->getSource());
			self::assertSame($pairing->getRightFields()[$index], $condition->getRight()->getName());
			self::assertSame($join, $condition->getRight()->getSource());
		}

		self::assertCount(2, $join->getConditionList()->getByTag('custom'));
	}

	public function testMatchKeysReturnsComparisonForSinglePairAndAndForCompositePairs(): void
	{
		$registry = $this->makeRegistry();
		$parent = new SelectQuery($registry->getCollection('articles'));
		$child = new SelectQuery($registry->getCollection('article_tags'));

		$single = x()->matchKeys($parent, $child, RelationKeyPairing::from(['id'], ['article_id']));
		self::assertInstanceOf(ComparisonCondition::class, $single);
		self::assertSame(ComparisonOperator::EQ, $single->getOperator());
		self::assertSame('id', $single->getLeft()->getName());
		self::assertSame($parent, $single->getLeft()->getSource());
		self::assertSame('article_id', $single->getRight()->getName());
		self::assertSame($child, $single->getRight()->getSource());

		$pairing = RelationKeyPairing::from(['tenant_id', 'slug'], ['article_tenant_id', 'article_slug']);
		$reversed = x()->matchKeys($child, $parent, $pairing->reverse());
		self::assertInstanceOf(LogicalCondition::class, $reversed);
		self::assertSame(LogicalOperator::AND, $reversed->getOperator());
		$comparisons = $reversed->getConditions();
		self::assertCount(2, $comparisons);

		foreach ($comparisons as $index => $condition) {
			self::assertInstanceOf(ComparisonCondition::class, $condition);
			self::assertSame(ComparisonOperator::EQ, $condition->getOperator());
			self::assertSame($pairing->getRightFields()[$index], $condition->getLeft()->getName());
			self::assertSame($child, $condition->getLeft()->getSource());
			self::assertSame($pairing->getLeftFields()[$index], $condition->getRight()->getName());
			self::assertSame($parent, $condition->getRight()->getSource());
		}
	}

	public function testInKeysAcceptsScalarsListsAndMapsForSingleFieldAndPairing(): void
	{
		$registry = $this->makeRegistry();
		$query = new SelectQuery($registry->getCollection('article_tags'));
		$pairing = RelationKeyPairing::from(['id'], ['article_id']);

		foreach ([[10, 11], [[10], [11]], [['id' => 10], ['id' => 11]]] as $tuples) {
			$condition = x()->inKeys($query, $pairing, $tuples);
			self::assertInstanceOf(InCondition::class, $condition);
			self::assertSame('article_id', $condition->getExpression()->getName());
			self::assertSame([10, 11], array_map(
				static fn (LiteralExpression $expression): mixed => $expression->getValue(),
				$condition->getSet(),
			));
		}

		foreach ([[10, 11], [[10], [11]], [['article_id' => 10], ['article_id' => 11]]] as $tuples) {
			$condition = x()->inKeys($query, ['article_id'], $tuples);
			self::assertInstanceOf(InCondition::class, $condition);
			self::assertSame('article_id', $condition->getExpression()->getName());
			self::assertSame([10, 11], array_map(
				static fn (LiteralExpression $expression): mixed => $expression->getValue(),
				$condition->getSet(),
			));
		}
	}

	public function testInKeysHandlesSingleAndMultipleCompositeTuples(): void
	{
		$registry = $this->makeRegistry();
		$query = new SelectQuery($registry->getCollection('article_tags'));
		$pairing = RelationKeyPairing::from(['tenant_id', 'slug'], ['article_tenant_id', 'article_slug']);

		$singleMap = x()->inKeys($query, $pairing, [['slug' => 'hello', 'tenant_id' => 1]]);
		self::assertInstanceOf(LogicalCondition::class, $singleMap);
		self::assertSame(LogicalOperator::AND, $singleMap->getOperator());
		$comparisons = $singleMap->getConditions();
		self::assertSame('article_tenant_id', $comparisons[0]->getLeft()->getName());
		self::assertSame(1, $comparisons[0]->getRight()->getValue());
		self::assertSame('article_slug', $comparisons[1]->getLeft()->getName());
		self::assertSame('hello', $comparisons[1]->getRight()->getValue());

		$singleList = x()->inKeys($query, ['article_tenant_id', 'article_slug'], [[1, 'hello']]);
		self::assertInstanceOf(LogicalCondition::class, $singleList);
		self::assertSame(LogicalOperator::AND, $singleList->getOperator());
		self::assertSame(1, $singleList->getConditions()[0]->getRight()->getValue());
		self::assertSame('hello', $singleList->getConditions()[1]->getRight()->getValue());

		$multi = x()->inKeys($query, $pairing, [
			[1, 'hello'],
			['tenant_id' => 2, 'slug' => 'world'],
		]);
		self::assertInstanceOf(LogicalCondition::class, $multi);
		self::assertSame(LogicalOperator::OR, $multi->getOperator());
		self::assertCount(2, $multi->getConditions());

		$expected = [[1, 'hello'], [2, 'world']];
		foreach ($multi->getConditions() as $index => $predicate) {
			self::assertInstanceOf(LogicalCondition::class, $predicate);
			self::assertSame(LogicalOperator::AND, $predicate->getOperator());
			self::assertSame($expected[$index][0], $predicate->getConditions()[0]->getRight()->getValue());
			self::assertSame($expected[$index][1], $predicate->getConditions()[1]->getRight()->getValue());
		}
	}

	public function testInKeysRejectsEmptyTuplesAndInvalidFields(): void
	{
		$registry = $this->makeRegistry();
		$query = new SelectQuery($registry->getCollection('article_tags'));
		$pairing = RelationKeyPairing::from(['id'], ['article_id']);

		foreach ([
			static fn () => x()->inKeys($query, $pairing, []),
			static fn () => x()->inKeys($query, [], [1]),
			static fn () => x()->inKeys($query, ['a' => 'article_id'], [1]),
			static fn () => x()->inKeys($query, [''], [1]),
			static fn () => x()->inKeys($query, ['  '], [1]),
		] as $call) {
			try {
				$call();
				self::fail('Expected InvalidArgumentException.');
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	public function testInKeysRejectsMalformedSingleAndCompositeTuples(): void
	{
		$registry = $this->makeRegistry();
		$query = new SelectQuery($registry->getCollection('article_tags'));
		$singlePairing = RelationKeyPairing::from(['id'], ['article_id']);
		$compositePairing = RelationKeyPairing::from(['tenant_id', 'slug'], ['article_tenant_id', 'article_slug']);

		foreach ([
			[['wrong' => 10]],
			[[10, 11]],
			[null],
			[['id' => null]],
		] as $tuples) {
			try {
				x()->inKeys($query, $singlePairing, $tuples);
				self::fail('Expected malformed single-field tuple to be rejected.');
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}

		foreach ([
			[1],
			[[1]],
			[[1, 'hello', 'extra']],
			[['__alias_1' => 1, '__alias_2' => 'hello']],
			[['tenant_id' => 1, 'other' => 'hello']],
			[[1, null]],
		] as $tuples) {
			try {
				x()->inKeys($query, $compositePairing, $tuples);
				self::fail('Expected malformed composite tuple to be rejected.');
			} catch (InvalidArgumentException) {
				self::assertTrue(true);
			}
		}
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();

		$definitions->collection('articles')
			->field('id', 'int')->end()
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->primaryKey('id');

		$definitions->collection('article_tags')
			->field('article_id', 'int')->end()
			->field('article_tenant_id', 'int')->end()
			->field('article_slug', 'string')->end()
			->field('tag_id', 'int')->end();

		return $definitions->build();
	}
}
