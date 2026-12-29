<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

final class TagPrefixCases
{
	/** @return iterable<string, array{string, bool}> */
	public static function policy(): iterable
	{
		yield 'exact' => ['policy', true];
		yield 'dot descendant' => ['policy.tenant', true];
		yield 'colon descendant' => ['policy:tenant', true];
		yield 'mixed descendants' => ['policy:tenant.region', true];
		yield 'longer word' => ['policyholder', false];
		yield 'camel case' => ['policyTenant', false];
		yield 'unrelated' => ['audit.policy', false];
	}
}
