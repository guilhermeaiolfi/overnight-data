<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Metadata\MetadataMap;
use ON\Data\Definition\Metadata\MutableMetadataMap;
use PHPUnit\Framework\TestCase;
use stdClass;

final class MetadataMapTest extends TestCase
{
	public function testSupportsTopLevelAndDotPathOperations(): void
	{
		$map = new MutableMetadataMap();
		self::assertTrue($map->isEmpty());
		self::assertFalse($map->has('a.b'));
		self::assertSame('fallback', $map->get('a.b', 'fallback'));

		$map->set('ui::hint', 'Help text');
		$map->set('overnight.behaviors.softDelete', ['column' => 'deleted_at']);
		$map->set('nullable', null);

		self::assertFalse($map->isEmpty());
		self::assertTrue($map->has('ui::hint'));
		self::assertSame('Help text', $map->get('ui::hint'));
		self::assertTrue($map->has('overnight.behaviors.softDelete.column'));
		self::assertSame('deleted_at', $map->get('overnight.behaviors.softDelete.column'));
		self::assertTrue($map->has('nullable'));
		self::assertNull($map->get('nullable', 'fallback'));

		$map->remove('overnight.behaviors.softDelete');
		self::assertFalse($map->has('overnight.behaviors.softDelete'));
		self::assertTrue($map->has('overnight.behaviors'));

		$map->remove('ui::hint');
		self::assertFalse($map->has('ui::hint'));
		self::assertSame(
			[
				'overnight' => ['behaviors' => []],
				'nullable' => null,
			],
			iterator_to_array($map),
		);
	}

	public function testUpdatingAnImportedLiteralKeyUsesTheSamePrecedenceAsReadingIt(): void
	{
		$map = new MutableMetadataMap(['data.policy' => 'old']);
		$map->set('data.policy', 'new');
		self::assertSame('new', $map->get('data.policy'));
		$map->remove('data.policy');
		self::assertTrue($map->isEmpty());
	}

	public function testDetachesReferencesAndRejectsInvalidOrCyclicValues(): void
	{
		$ref = 'v1';
		$map = new MutableMetadataMap(['nested' => ['x' => &$ref]]);
		$ref = 'v2';

		self::assertSame('v1', $map->get('nested.x'));
		self::assertSame('v1', (new MetadataMap($map->all()))->get('nested.x'));

		$cycle = [];
		$cycle['self'] = &$cycle;

		try {
			$map->set('cycle', $cycle);
			self::fail('Expected self-referential metadata to be rejected.');
		} catch (InvalidDefinitionDataException) {
			self::assertFalse($map->has('cycle'));
		}

		$this->expectException(InvalidDefinitionDataException::class);
		$map->set('bad', new stdClass());
	}
}
