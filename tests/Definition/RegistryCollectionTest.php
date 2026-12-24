<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Plugin\CyclePlugin;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomMapper;
use Tests\ON\Data\Fixture\CustomSource;

final class RegistryCollectionTest extends TestCase
{
	public function testUniqueKeysTrackAuthoringAndRestoreLogicalAndPhysicalOrder(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items');
		$items->field('tenant', 'int')->column('tenant_id');
		$code = $items->field('code', 'string');
		self::assertSame([], $items->getUniqueKeys());
		$items->unique(['tenant', 'code']);
		self::assertSame([['tenant_id', 'code']], $items->getUniqueKeyColumns());
		$items->primaryKey('tenant', 'code');
		$items->unique(['code', 'tenant']);
		self::assertSame(['tenant_id', 'code'], $items->getPrimaryKeyColumns());
		$code->column('item_code');

		$built = $definitions->build();
		$payload = $built->toArray();
		foreach ([$built, Registry::fromArray($payload)] as $registry) {
			$collection = $registry->getCollection('items');
			self::assertSame([['tenant', 'code'], ['code', 'tenant']], $collection->getUniqueKeys());
			self::assertSame([['tenant_id', 'item_code'], ['item_code', 'tenant_id']], $collection->getUniqueKeyColumns());
			self::assertSame(['tenant_id', 'item_code'], $collection->getPrimaryKeyColumns());
			self::assertSame($payload, $registry->toArray());
		}
	}

	public function testDefinitionsTrackCollectionsAndDefinitionFiles(): void
	{
		$definitions = new Definitions();

		$users = $definitions->collection('users');
		$posts = $definitions->collection('posts');

		self::assertSame('users', $users->getName());
		self::assertSame('users', $users->getTable());
		self::assertSame($users, $definitions->getCollection('users'));
		self::assertNull($definitions->getCollection('missing'));
		self::assertSame(['users', 'posts'], array_keys($definitions->getCollections()));

		$files = $definitions->getDefinitionFiles();

		self::assertCount(1, $files);
		self::assertSame(['users', 'posts'], array_values($files)[0]);
	}

	public function testRepeatedCollectionCreationReturnsExistingInstance(): void
	{
		$definitions = new Definitions();
		$original = $definitions->collection('article');

		self::assertSame($original, $definitions->collection('article'));
	}

	public function testCollectionCharacterizationIncludesStandaloneMapperAndSourceChanges(): void
	{
		$definitions = new Definitions();
		$collection = $definitions->collection('report');

		self::assertFalse($collection->hasPlugin(CyclePlugin::class));
		self::assertNull($collection->getSource());

		$collection
			->database('analytics')
			->parentCollection('base_report')
			->extend(CyclePlugin::class)
				->entity(stdClass::class)
				->scope('ReportScope')
				->repository('ReportRepository')
				->mapper(CustomMapper::class)
				->end()
			->source(CustomSource::class)
			->note('report-note')
			->description('report-description')
			->hidden(true)
			->table('custom_reports');

		$cycle = $collection->getPlugin(CyclePlugin::class);
		self::assertSame('analytics', $collection->getDatabase());
		self::assertSame(stdClass::class, $cycle?->getEntity());
		self::assertSame('base_report', $collection->getParentCollection());
		self::assertSame('ReportScope', $cycle?->getScope());
		self::assertSame('ReportRepository', $cycle?->getRepository());
		self::assertSame(CustomMapper::class, $cycle?->getMapper());
		self::assertSame(CustomSource::class, $collection->getSource());
		self::assertSame('report-note', $collection->getNote());
		self::assertSame('report-description', $collection->getDescription());
		self::assertTrue($collection->isHidden());
		self::assertSame('custom_reports', $collection->getTable());
		self::assertSame($definitions, $collection->end());
		self::assertSame($definitions, $collection->getDefinitions());

		$registry = $definitions->build();
		$builtCollection = $registry->getCollection('report');
		self::assertNotNull($builtCollection);
		self::assertSame($registry, $builtCollection->getRegistry());
	}

	public function testCollectionFieldAndRowHelpersPreserveLegacyBehavior(): void
	{
		$definitions = new Definitions();
		$collection = $definitions->collection('post')->primaryKey('id');

		$collection->field('id', 'int')->column('post_id')->nullable(false)->end();
		$collection->field('title', 'string')->column('post_title')->end();
		$collection->field('secret', 'string')->column('secret_value')->hidden(true)->end();

		self::assertSame($collection->getFields()->get('id'), $collection->field('id'));
		self::assertTrue($collection->hasPrimaryKey());
		self::assertSame(['id'], $collection->getPrimaryKey());
		self::assertSame(['post_id'], $collection->getPrimaryKeyColumns());
		self::assertSame(['id', 'title'], $collection->getVisibleFields());
		self::assertSame(['post_id', 'post_title'], $collection->getVisibleColumns());
		self::assertSame('title', $collection->getFieldNameByColumn('post_title'));
		self::assertSame('unknown', $collection->getFieldNameByColumn('unknown'));
		self::assertSame(
			['id' => 10, 'title' => 'Hello', 'secret' => 'x'],
			$collection->mapRowFromColumns(['post_id' => 10, 'post_title' => 'Hello', 'secret_value' => 'x']),
		);
		self::assertSame(
			['id' => 10, 'title' => 'Hello'],
			$collection->mapVisibleRowFromColumns(['post_id' => 10, 'post_title' => 'Hello', 'secret_value' => 'x']),
		);
	}

	public function testGetPrimaryKeyFieldsAlwaysReturnsCanonicalArray(): void
	{
		$definitions = new Definitions();
		$definitions->collection('single')
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();
		$definitions->collection('composite')
			->primaryKey('tenant_id', 'slug')
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->end();

		$registry = $definitions->build();

		$single = $registry->getCollection('single');
		self::assertInstanceOf(CollectionInterface::class, $single);
		self::assertSame(['id'], $single->getPrimaryKey());
		self::assertCount(1, $single->getPrimaryKeyFields());
		self::assertSame('id', $single->getPrimaryKeyFields()[0]->getName());

		$composite = $registry->getCollection('composite');
		$fields = $composite?->getPrimaryKeyFields();
		self::assertIsArray($fields);
		self::assertCount(2, $fields);
		self::assertSame(['tenant_id', 'slug'], array_map(static fn ($field) => $field->getName(), $fields));
	}
}
