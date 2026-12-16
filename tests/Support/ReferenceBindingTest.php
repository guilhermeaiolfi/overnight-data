<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;

final class ReferenceBindingTest extends TestCase
{
	public function testRepeatedRootLookupsReturnSameInstance(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->end();
		$exported = $definitions->build()->toArray();
		$exported['views'] = [];

		$registry = Registry::fromArray($exported);

		$first = $registry->getCollection('users');
		$second = $registry->getCollection('users');

		self::assertSame($first, $second);
	}

	public function testRepeatedNestedLookupsReturnSameInstance(): void
	{
		$definitions = new Definitions();
		$field = $definitions->collection('users')->field('email', 'string');

		self::assertSame($field, $definitions->getCollection('users')?->getField('email'));

		$registry = $definitions->build();
		self::assertSame(
			$registry->getCollection('users')?->getField('email'),
			$registry->getCollection('users')?->getField('email'),
		);
	}

	public function testReadOnlyLookupsDoNotMutateCanonicalExport(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->field('email', 'string');
		$registry = $definitions->build();
		$before = $registry->toArray();

		$registry->getCollection('users');
		$registry->getCollection('users')?->getField('email');

		self::assertSame($before, $registry->toArray());
	}
}
