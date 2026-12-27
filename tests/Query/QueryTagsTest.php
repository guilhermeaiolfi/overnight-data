<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use InvalidArgumentException;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Tag\QueryTags;
use ON\Database\Query\Tag\TagSet;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\StatusEnum;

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

	public function testGlobAndDotOnlyPrefixSemanticsDifferFromDatabaseColonPrefixes(): void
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

		// ON\Database\Query\Tag\TagSet::hasPrefix() matches both ':' and '.' boundaries.
		self::assertTrue($set->hasPrefix('policy'));
		self::assertTrue($set->hasPrefix('facet'));

		// QueryTags enforces strict dot-only prefix boundaries for logical queries.
		self::assertTrue(QueryTags::hasPrefix($set, 'scope'));
		self::assertTrue(QueryTags::hasPrefix($set, 'scope.on'));
		self::assertTrue(QueryTags::hasPrefix($set, 'scope.on.soft_delete'));
		self::assertTrue(QueryTags::hasPrefix($set, 'restapi.request'));
		self::assertFalse(QueryTags::hasPrefix($set, 'scop'));
		self::assertFalse(QueryTags::hasPrefix($set, 'restapi.req'));
		self::assertFalse(QueryTags::hasPrefix($set, 'policy'));
		self::assertFalse(QueryTags::hasPrefix($set, 'facet'));
		self::assertFalse(QueryTags::matchesPrefix('policy:tenant', ConditionTag::POLICY));
		self::assertTrue(QueryTags::matchesPrefix('policy.tenant', ConditionTag::POLICY));
		self::assertTrue(QueryTags::matchesPrefix('policy', ConditionTag::POLICY));
		self::assertTrue(QueryTags::hasAnyPrefix($set, 'other', 'restapi.request'));
		self::assertFalse(QueryTags::hasAnyPrefix($set, 'policy', 'facet'));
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

		// Dot-only withoutPrefix removes policy.app.tenant while leaving policy:tenant untouched.
		$afterPolicyPrefix = QueryTags::withoutPrefix($afterPrefix, ConditionTag::POLICY);
		self::assertNotNull($afterPolicyPrefix);
		self::assertSame(['policy:tenant'], $afterPolicyPrefix->all());
		self::assertSame($afterPolicyPrefix, QueryTags::withoutPrefix($afterPolicyPrefix, ConditionTag::POLICY));

		// Wildcard removal still removes colon-delimited tags.
		self::assertNull(QueryTags::without($afterPolicyPrefix, 'policy:*'));
		self::assertNull(QueryTags::without($set, '*'));
	}
}
