<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use InvalidArgumentException;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\JoinType;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

final class ScopeTest extends TestCase
{
	public function testImmutableScopeSetRegistrationOrderAndDuplicateRejection(): void
	{
		$registry = $this->makeRegistry();
		$posts = $registry->getCollection('posts');

		$base = ScopeSet::empty();
		$withSoftDelete = $base->with(
			$posts,
			new Scope('scope.soft_delete', static fn (FieldSourceInterface $source) => x()->isNull($source->field('deletedAt'))),
		);
		$withTenant = $withSoftDelete->with(
			$posts,
			new Scope(
				ConditionTag::POLICY,
				static fn (FieldSourceInterface $source) => x()->eq($source->field('tenantId'), 1),
				required: true,
				restrictsMembership: false,
			),
		);

		self::assertTrue($base->isEmpty());
		self::assertSame([], $base->forCollection($posts));
		self::assertCount(1, $withSoftDelete->forCollection($posts));
		self::assertCount(2, $withTenant->forCollection($posts));
		self::assertSame(['scope.soft_delete', 'policy'], array_map(
			static fn (Scope $scope): string => $scope->name,
			$withTenant->forCollection($posts),
		));
		self::assertFalse($withTenant->forCollection($posts)[0]->required);
		self::assertTrue($withTenant->forCollection($posts)[0]->restrictsMembership);
		self::assertTrue($withTenant->forCollection($posts)[1]->required);
		self::assertFalse($withTenant->forCollection($posts)[1]->restrictsMembership);

		$this->expectException(InvalidArgumentException::class);
		$withTenant->with(
			$posts,
			new Scope('scope.soft_delete', static fn (FieldSourceInterface $source) => x()->isNull($source->field('deletedAt'))),
		);
	}

	public function testScopeRejectsInvalidNames(): void
	{
		foreach (['', '   ', 'scope.*', '.scope', 'scope.', 'scope..soft_delete'] as $invalid) {
			try {
				new Scope($invalid, static fn (FieldSourceInterface $source) => x()->isNull($source->field('deletedAt')));
				self::fail(sprintf('Expected InvalidArgumentException for scope name "%s".', $invalid));
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testExactAndWildcardExclusionsPreserveRequiredScopes(): void
	{
		$registry = $this->makeRegistry();
		$posts = $registry->getCollection('posts');

		$scopes = ScopeSet::empty()
			->with($posts, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s) => x()->isNull($s->field('deletedAt'))))
			->with($posts, new Scope('scope:visible', static fn (FieldSourceInterface $s) => x()->eq($s->field('published'), true)))
			->with($posts, new Scope('scope.published', static fn (FieldSourceInterface $s) => x()->eq($s->field('published'), true)))
			->with($posts, new Scope('policy.tenant', static fn (FieldSourceInterface $s) => x()->eq($s->field('tenantId'), 1), required: true));

		$context = ScopeContext::fromSet($scopes);

		self::assertCount(4, $context->activeFor($posts));
		self::assertSame($context->activeFor($posts), $context->without('scope')->activeFor($posts));

		$withoutSoftDelete = $context->without('scope.soft_delete');
		self::assertSame(['scope:visible', 'scope.published', 'policy.tenant'], array_map(
			static fn (Scope $scope): string => $scope->name,
			$withoutSoftDelete->activeFor($posts),
		));

		$withoutDotted = $context->without('scope.*');
		self::assertSame(['scope:visible', 'policy.tenant'], array_map(
			static fn (Scope $scope): string => $scope->name,
			$withoutDotted->activeFor($posts),
		));

		$withoutAllScopes = $withoutDotted->without('scope:*');
		self::assertSame(['policy.tenant'], array_map(
			static fn (Scope $scope): string => $scope->name,
			$withoutAllScopes->activeFor($posts),
		));

		$withoutEverything = $context->without('policy.*', '*');
		self::assertSame(['policy.tenant'], array_map(
			static fn (Scope $scope): string => $scope->name,
			$withoutEverything->activeFor($posts),
		));
	}

	public function testWithoutRejectsEmptyPatterns(): void
	{
		$query = new SelectQuery($this->makeRegistry()->getCollection('posts'));

		$this->expectException(InvalidArgumentException::class);
		$query->withoutScope();
	}

	public function testScopeContextMergeAndConflictRejection(): void
	{
		$registry = $this->makeRegistry();
		$posts = $registry->getCollection('posts');

		$setA = ScopeSet::empty()->with(
			$posts,
			new Scope('scope.soft_delete', static fn (FieldSourceInterface $s) => x()->isNull($s->field('deletedAt'))),
		);
		$setB = ScopeSet::empty()->with(
			$posts,
			new Scope('scope.published', static fn (FieldSourceInterface $s) => x()->eq($s->field('published'), true)),
		);

		$parent = ScopeContext::fromSet($setA)->without('scope.soft_delete');
		$unscopedChild = ScopeContext::empty()->without('scope.other');
		$merged = $parent->mergeWith($unscopedChild);

		self::assertSame($setA, $merged->getScopes());
		self::assertSame(['scope.soft_delete', 'scope.other'], $merged->getExcludedPatterns());

		$reverseMerged = ScopeContext::empty()->mergeWith(ScopeContext::fromSet($setB));
		self::assertSame($setB, $reverseMerged->getScopes());

		$this->expectException(InvalidArgumentException::class);
		ScopeContext::fromSet($setA)->mergeWith(ScopeContext::fromSet($setB));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testQueryAndJoinInspectionDoesNotMutateUserConditionListAndCopiesIndependently(): void
	{
		$registry = $this->makeRegistry();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');

		$scopes = ScopeSet::empty()
			->with($posts, new Scope('scope.soft_delete', static fn (FieldSourceInterface $s) => x()->isNull($s->field('deletedAt'))))
			->with($users, new Scope('policy.tenant', static fn (FieldSourceInterface $s) => x()->eq($s->field('tenantId'), 1), required: true));

		$runtime = SqlRuntimeFactory::fromDatabase(Database::sqliteMemory(), scopes: $scopes);
		$query = $runtime->query($posts);
		$join = $query->join($users, JoinType::LEFT, 'author');

		self::assertSame([], $query->getConditions());
		self::assertTrue($query->getScopeConditions()->hasTag('scope.soft_delete'));
		self::assertTrue($join->getScopeConditions()->hasTag('policy.tenant'));

		$derivedOuter = new SelectQuery($query->select($query->id)->as('derived_posts'));
		self::assertCount(0, $derivedOuter->getScopeConditions());
		self::assertSame($query->getScopeContext(), $derivedOuter->getScopeContext());

		$copy = $query->copy();
		$query->withoutScope('scope.soft_delete');

		self::assertCount(0, $query->getScopeConditions());
		self::assertCount(1, $copy->getScopeConditions());

		$otherRuntime = $runtime->withScopes(ScopeSet::empty());
		self::assertTrue($otherRuntime->getScopes()->isEmpty());
		self::assertFalse($runtime->getScopes()->isEmpty());
	}

	public function testMembershipRestrictionsAndM2MMembershipCollections(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$tags = $registry->getCollection('tags');
		$postTags = $registry->getCollection('post_tags');

		$authorRelation = $posts->getRelation('author');
		$tagsRelation = $posts->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $tagsRelation);
		self::assertSame([$tags, $postTags], (new RelationPath($tagsRelation))->membershipCollections());

		$pivotScoped = ScopeSet::empty()->with(
			$postTags,
			new Scope('scope.soft_delete', static fn (FieldSourceInterface $s) => x()->isNull($s->field('deletedAt'))),
		);
		$context = ScopeContext::fromSet($pivotScoped);
		self::assertTrue($context->restrictsRelation($tagsRelation));
		self::assertFalse($context->restrictsRelation($authorRelation));
		self::assertFalse($context->without('scope.soft_delete')->restrictsRelation($tagsRelation));

		$nonRestrictingTenant = ScopeSet::empty()->with(
			$users,
			new Scope('policy.tenant', static fn (FieldSourceInterface $s) => x()->eq($s->field('tenantId'), 1), required: true, restrictsMembership: false),
		);
		self::assertFalse(ScopeContext::fromSet($nonRestrictingTenant)->restrictsRelation($authorRelation));

		$incompleteRegistry = Registry::fromArray([
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => [
				'articles' => [
					'class' => Collection::class,
					'values' => ['table' => 'articles'],
					'fields' => [
						'id' => [
							'class' => Field::class,
							'values' => ['type' => 'int'],
						],
					],
					'relations' => [
						'labels' => [
							'class' => M2MRelation::class,
							'values' => ['collectionName' => 'labels'],
						],
					],
				],
				'labels' => [
					'class' => Collection::class,
					'values' => ['table' => 'labels'],
					'fields' => [
						'id' => [
							'class' => Field::class,
							'values' => ['type' => 'int'],
						],
					],
				],
			],
		]);
		$incompleteM2M = $incompleteRegistry->getCollection('articles');
		$m2mTarget = $incompleteRegistry->getCollection('labels');
		$bareM2M = $incompleteM2M?->getRelation('labels');
		self::assertInstanceOf(M2MRelation::class, $bareM2M);
		self::assertSame([$m2mTarget], (new RelationPath($bareM2M))->membershipCollections());
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();

		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int')->end();
		$users->field('tenantId', 'int')->column('tenant_id')->end();
		$users->field('name', 'string')->end();

		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int')->end();
		$posts->field('userId', 'int')->column('user_id')->end();
		$posts->field('tenantId', 'int')->column('tenant_id')->end();
		$posts->field('title', 'string')->end();
		$posts->field('published', 'bool')->end();
		$posts->field('deletedAt', 'string')->column('deleted_at')->nullable(true)->end();
		$posts->belongsTo('author', 'users')->innerKey('userId')->outerKey('id')->nullable(false)->end();
		$posts->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('post_tags')
				->innerKey('postId')
				->outerKey('tagId')
				->end();

		$tags = $definitions->collection('tags')->primaryKey('id');
		$tags->field('id', 'int')->end();
		$tags->field('name', 'string')->end();

		$postTags = $definitions->collection('post_tags');
		$postTags->field('postId', 'int')->column('post_id')->end();
		$postTags->field('tagId', 'int')->column('tag_id')->end();
		$postTags->field('deletedAt', 'string')->column('deleted_at')->nullable(true)->end();
		$registry = $definitions->build();

		return $registry;
	}
}
