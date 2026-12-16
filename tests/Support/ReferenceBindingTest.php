<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;

final class ReferenceBindingTest extends TestCase
{
	public function testRepeatedRootLookupsReturnSameInstance(): void
	{
		$seed = new Registry();
		$seed->collection('users')->end();
		$exported = $seed->all();
		$exported['views'] = [];

		$registry = new Registry($exported);

		$first = $registry->getCollection('users');
		$second = $registry->getCollection('users');

		self::assertSame($first, $second);
	}

	public function testRepeatedNestedLookupsReturnSameInstance(): void
	{
		$registry = new Registry();
		$field = $registry->collection('users')->field('email', 'string');

		self::assertSame($field, $registry->getCollection('users')?->getField('email'));
	}

	public function testReadOnlyLookupsDoNotMutateCanonicalExport(): void
	{
		$registry = new Registry();
		$registry->collection('users')->field('email', 'string');
		$before = $registry->all();

		$registry->getCollection('users');
		$registry->getCollection('users')?->getField('email');

		self::assertSame($before, $registry->all());
	}
}
