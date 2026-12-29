<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use InvalidArgumentException;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Tag\QueryTags;
use ON\Database\Query\Tag\TagSet;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\StatusEnum;
use Tests\ON\Data\Fixture\TagPrefixCases;

final class QueryTagsTest extends TestCase
{
	public function testNormalizesDeduplicatesSupportsBackedEnumsAndReusesValidSharedTagSet(): void
	{
		$set = QueryTags::of([
			' scope.on.soft_delete ',
			ConditionTag::POLICY,
			'scope.on.soft_delete',
			StatusEnum::Active,
		]);

		self::assertSame(['scope.on.soft_delete', 'policy', 'active'], $set->all());
		self::assertSame($set, QueryTags::of($set));
		self::assertTrue($set->hasTag(ConditionTag::POLICY));
		self::assertTrue($set->hasTag(StatusEnum::Active));
		self::assertTrue($set->hasAnyTag('missing', 'policy'));
		self::assertTrue($set->hasAllTags('scope.on.soft_delete', ConditionTag::POLICY));
		self::assertFalse($set->hasAllTags('scope.on.soft_delete', 'missing'));
		self::assertFalse($set->hasAllTags());
		self::assertTrue(QueryTags::equals($set, QueryTags::of(['scope.on.soft_delete', 'policy', 'active'])));
		self::assertFalse(QueryTags::equals($set, QueryTags::of(['policy', 'scope.on.soft_delete', 'active'])));
	}

	public function testRejectsInvalidTagsIncludingPrebuiltTagSetWithEmptyDotSegments(): void
	{
		foreach (['', '   ', 'scope.*', '.scope', 'scope.', 'scope..soft_delete', '.', '..'] as $invalid) {
			try {
				QueryTags::of($invalid);
				self::fail(sprintf('Expected InvalidArgumentException for "%s".', $invalid));
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}

		// ON\Database\Query\Tag\TagSet allows empty dot segments; QueryTags must reject them.
		foreach (['.scope', 'scope.', 'scope..soft_delete'] as $invalidSegment) {
			$prebuilt = TagSet::of($invalidSegment);
			self::assertSame([$invalidSegment], $prebuilt->all());

			try {
				QueryTags::of($prebuilt);
				self::fail(sprintf('Expected QueryTags::of() to reject prebuilt TagSet("%s").', $invalidSegment));
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}

			try {
				QueryTags::withAdded($prebuilt, 'scope.valid');
				self::fail(sprintf('Expected QueryTags::withAdded() to reject prebuilt TagSet("%s").', $invalidSegment));
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}

		$this->expectException(InvalidArgumentException::class);
		QueryTags::of([]);
	}

	#[DataProviderExternal(TagPrefixCases::class, 'policy')]
	public function testPrefixMatchesTagSetAndPreservesOtherTags(string $tag, bool $matches): void
	{
		$set = QueryTags::of([$tag, 'keep']);
		self::assertSame($matches, $set->hasPrefix(ConditionTag::POLICY));
		self::assertSame($matches, QueryTags::hasPrefix($set, ConditionTag::POLICY));
		self::assertSame($matches, QueryTags::hasAnyPrefix($set, 'missing', ConditionTag::POLICY));
		self::assertSame($matches, QueryTags::matchesPrefix($tag, ConditionTag::POLICY));
		self::assertSame($matches ? ['keep'] : [$tag, 'keep'], QueryTags::withoutPrefix($set, 'missing', ConditionTag::POLICY)?->all());
		self::assertSame([$tag, 'keep'], $set->all());
	}

	public function testPatternsAreDistinctFromPrefixes(): void
	{
		$set = QueryTags::of(['scope.on.soft_delete', 'restapi.request.filter.category', 'policy:tenant', 'facet:name']);

		// Wildcard matching is shared with ON\Database\Query\Tag\TagSet.
		self::assertTrue($set->hasTag('scope.*'));
		self::assertTrue($set->hasTag('scope.on.*'));
		self::assertTrue($set->hasTag('*.soft_delete'));
		self::assertTrue($set->hasTag('restapi.*.category'));
		self::assertTrue($set->hasTag('policy:*'));
		self::assertTrue($set->hasTag('facet:*'));
		self::assertFalse($set->hasTag('scoped.*'));
		self::assertFalse($set->hasTag('scope'));

		self::assertFalse($set->hasTag('facet.name'));
		self::assertFalse($set->hasTag('facet.*'));
		self::assertTrue(QueryTags::hasPrefix($set, 'facet'));

		self::assertTrue(QueryTags::hasPrefix($set, 'scope'));
		self::assertTrue(QueryTags::hasPrefix($set, 'scope.on'));
		self::assertTrue(QueryTags::hasPrefix($set, 'scope.on.soft_delete'));
		self::assertTrue(QueryTags::hasPrefix($set, 'restapi.request'));
		self::assertFalse(QueryTags::hasPrefix($set, 'scop'));
		self::assertFalse(QueryTags::hasPrefix($set, 'restapi.req'));
		self::assertFalse(QueryTags::hasAnyPrefix($set, 'missing', 'scop'));
		self::assertFalse(QueryTags::hasAnyPrefix($set));

		foreach (['.scope', 'scope.', 'scope..on', 'scope.*'] as $invalidPrefix) {
			try {
				QueryTags::hasPrefix($set, $invalidPrefix);
				self::fail(sprintf('Expected InvalidArgumentException for prefix "%s".', $invalidPrefix));
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testExactAndWildcardRemovalKeepColonNamesDistinct(): void
	{
		$set = QueryTags::of(['facet', 'facet.color', 'facet:color', 'facets', 'facetColor']);

		self::assertSame(['facet', 'facet:color', 'facets', 'facetColor'], QueryTags::without($set, 'facet.color')?->all());
		self::assertSame(['facet:color', 'facets', 'facetColor'], QueryTags::without($set, 'facet', 'facet.*')?->all());
		self::assertSame(['facets', 'facetColor'], QueryTags::withoutPrefix($set, 'facet')?->all());
	}

	public function testWithAddedWithoutAndWithoutPrefix(): void
	{
		$set = QueryTags::of(['scope.on.soft_delete', 'policy.app.tenant', 'policy:tenant', 'restapi.request.filter']);

		$added = QueryTags::withAdded($set, 'audit.required');
		self::assertSame(
			['scope.on.soft_delete', 'policy.app.tenant', 'policy:tenant', 'restapi.request.filter', 'audit.required'],
			$added->all(),
		);
		self::assertSame($added, QueryTags::withAdded($added, 'audit.required'));
		self::assertSame(
			[...$set->all(), 'audit.read', 'audit.write'],
			QueryTags::withAdded($set, ['audit.read', 'policy:tenant', 'audit.write', 'audit.read'])->all(),
		);

		$afterWildcard = QueryTags::without($added, 'restapi.*');
		self::assertNotNull($afterWildcard);
		self::assertSame(['scope.on.soft_delete', 'policy.app.tenant', 'policy:tenant', 'audit.required'], $afterWildcard->all());
		self::assertSame($afterWildcard, QueryTags::without($afterWildcard));
		self::assertSame($afterWildcard, QueryTags::without($afterWildcard, 'missing.*'));

		$afterPrefix = QueryTags::withoutPrefix($afterWildcard, 'scope', 'audit.required');
		self::assertNotNull($afterPrefix);
		self::assertSame(['policy.app.tenant', 'policy:tenant'], $afterPrefix->all());
		self::assertSame($afterPrefix, QueryTags::withoutPrefix($afterPrefix));

		self::assertSame($afterPrefix, QueryTags::withoutPrefix($afterPrefix, 'missing'));
		self::assertSame(['policy:tenant'], QueryTags::without($afterPrefix, 'policy.*')?->all());
		self::assertSame(['policy.app.tenant'], QueryTags::without($afterPrefix, 'policy:*')?->all());
		self::assertNull(QueryTags::withoutPrefix($afterPrefix, ConditionTag::POLICY));
		self::assertNull(QueryTags::without($set, '*'));
	}
}
