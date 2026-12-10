<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use InvalidArgumentException;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\Tag\TagSet;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\StatusEnum;

final class TagSetTest extends TestCase
{
	public function testNormalizesDeduplicatesAndSupportsBackedEnums(): void
	{
		$set = TagSet::of([
			' scope.on.soft_delete ',
			ConditionTag::POLICY,
			'scope.on.soft_delete',
			StatusEnum::Active,
		]);

		self::assertSame(['scope.on.soft_delete', 'policy', 'active'], $set->all());
		self::assertTrue($set->has(ConditionTag::POLICY));
		self::assertTrue($set->has(StatusEnum::Active));
		self::assertTrue($set->hasAny('missing', 'policy'));
		self::assertTrue($set->hasAll('scope.on.soft_delete', ConditionTag::POLICY));
		self::assertFalse($set->hasAll('scope.on.soft_delete', 'missing'));
		self::assertTrue($set->equals(TagSet::of(['scope.on.soft_delete', 'policy', 'active'])));
		self::assertFalse($set->equals(TagSet::of(['policy', 'scope.on.soft_delete', 'active'])));
	}

	public function testRejectsInvalidTags(): void
	{
		foreach (['', '   ', 'scope.*', '.scope', 'scope.', 'scope..soft_delete'] as $invalid) {
			try {
				new TagSet($invalid);
				self::fail(sprintf('Expected InvalidArgumentException for "%s".', $invalid));
			} catch (InvalidArgumentException) {
				$this->addToAssertionCount(1);
			}
		}

		$this->expectException(InvalidArgumentException::class);
		new TagSet([]);
	}

	public function testGlobAndPrefixMatchingAcrossDotSegments(): void
	{
		$set = TagSet::of(['scope.on.soft_delete', 'restapi.request.filter.category']);

		// Cross-segment wildcard matches.
		self::assertTrue($set->has('scope.*'));
		self::assertTrue($set->has('scope.on.*'));
		self::assertTrue($set->has('*.soft_delete'));
		self::assertTrue($set->has('restapi.*.category'));
		self::assertFalse($set->has('scoped.*'));
		self::assertFalse($set->has('scope'));

		// Prefix matches exact node and descendants on dot boundaries only.
		self::assertTrue($set->hasPrefix('scope'));
		self::assertTrue($set->hasPrefix('scope.on'));
		self::assertTrue($set->hasPrefix('scope.on.soft_delete'));
		self::assertTrue($set->hasPrefix('restapi.request'));
		self::assertFalse($set->hasPrefix('scop'));
		self::assertFalse($set->hasPrefix('restapi.req'));
		self::assertTrue($set->hasAnyPrefix('other', 'restapi.request'));
	}

	public function testWithAddedWithoutAndWithoutPrefix(): void
	{
		$set = TagSet::of(['scope.on.soft_delete', 'policy.app.tenant', 'restapi.request.filter']);

		$added = $set->withAdded('audit.required');
		self::assertSame(
			['scope.on.soft_delete', 'policy.app.tenant', 'restapi.request.filter', 'audit.required'],
			$added->all(),
		);

		$afterWildcard = $added->without('restapi.*');
		self::assertNotNull($afterWildcard);
		self::assertSame(['scope.on.soft_delete', 'policy.app.tenant', 'audit.required'], $afterWildcard->all());

		$afterPrefix = $afterWildcard->withoutPrefix('scope', 'audit.required');
		self::assertNotNull($afterPrefix);
		self::assertSame(['policy.app.tenant'], $afterPrefix->all());

		self::assertNull($afterPrefix->withoutPrefix('policy'));
		self::assertNull($set->without('*'));
	}
}
