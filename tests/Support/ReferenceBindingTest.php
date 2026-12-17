<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;

final class ReferenceBindingTest extends TestCase
{
	public function testRepeatedRootLookupsReturnSameInstance(): void
	{
		$registry = Registry::fromArray([
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => [
				'users' => [
					'class' => Collection::class,
				],
			],
		]);

		$first = $registry->getCollection('users');
		$second = $registry->getCollection('users');

		self::assertNotNull($first);
		self::assertSame($first, $second);
	}

	public function testRepeatedNestedLookupsReturnSameInstance(): void
	{
		$definitions = new Definitions();
		$field = $definitions->collection('users')->field('email', 'string');

		self::assertSame($field, $definitions->getCollection('users')?->getField('email'));

		$registry = $definitions->build();
		$builtUsers = $registry->getCollection('users');
		self::assertNotNull($builtUsers);
		self::assertSame($builtUsers->getField('email'), $builtUsers->getField('email'));
	}

	public function testReadOnlyLookupsDoNotMutateExportedArray(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->field('email', 'string');
		$registry = $definitions->build();
		$restored = Registry::fromArray($registry->toArray());
		$before = $restored->toArray();

		$restored->getCollection('users')?->getField('email');

		self::assertSame($before, $restored->toArray());
	}
}
