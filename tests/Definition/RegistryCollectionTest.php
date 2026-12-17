<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Collection\MutableCollection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Plugin\CycleCollectionPlugin;
use ON\Data\Definition\Plugin\MutableCycleCollectionPlugin;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomMapper;
use Tests\ON\Data\Fixture\CustomSource;

final class RegistryCollectionTest extends TestCase
{
	public function testRegistryTracksCollectionsAndDefinitionFiles(): void
	{
		$definitions = new Definitions();

		$usersDraft = $definitions->collection('users');
		$postsDraft = $definitions->collection('posts');

		self::assertInstanceOf(MutableCollection::class, $usersDraft);
		self::assertInstanceOf(CollectionInterface::class, $usersDraft);
		self::assertFalse($usersDraft->isBuilt());
		self::assertSame('users', $usersDraft->getName());
		self::assertSame('users', $usersDraft->getTable());
		self::assertSame($usersDraft, $definitions->getCollection('users'));
		self::assertNull($definitions->getCollection('missing'));
		self::assertSame(['users', 'posts'], array_keys($definitions->getCollections()));

		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);
		self::assertSame('users', $users->getName());
		self::assertSame('users', $users->getTable());
		self::assertNull($registry->getCollection('missing'));
		self::assertSame(['users', 'posts'], array_keys($registry->getCollections()));

		$files = $registry->getDefinitionFiles();

		self::assertCount(1, $files);
		self::assertSame(['users', 'posts'], array_values($files)[0]);
	}

	public function testRepeatedCollectionCreationReturnsExistingDraft(): void
	{
		$definitions = new Definitions();
		$original = $definitions->collection('article');

		self::assertSame($original, $definitions->collection('article'));
	}

	public function testCollectionCharacterizationIncludesStandaloneMapperAndSourceChanges(): void
	{
		$definitions = new Definitions();
		$draft = $definitions->collection('report');

		self::assertFalse($draft->hasPlugin(CycleCollectionPlugin::class));
		self::assertNull($draft->getSource());

		$draft
			->database('analytics')
			->parentCollection('base_report')
			->extend(MutableCycleCollectionPlugin::class)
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

		self::assertSame($definitions, $draft->end());

		$registry = $definitions->build();
		$collection = $registry->getCollection('report');
		self::assertNotNull($collection);

		$cycle = $collection->getPlugin(CycleCollectionPlugin::class);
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
		self::assertSame($registry, $collection->getRegistry());
	}

	public function testCollectionFieldAndRowHelpersPreserveLegacyBehavior(): void
	{
		$definitions = new Definitions();
		$draft = $definitions->collection('post')->primaryKey('id');

		$draft->field('id', 'int')->column('post_id')->nullable(false)->end();
		$draft->field('title', 'string')->column('post_title')->end();
		$draft->field('secret', 'string')->column('secret_value')->hidden(true)->end();

		self::assertSame($draft->getFields()->get('id'), $draft->field('id'));

		$collection = $definitions->build()->getCollection('post');
		self::assertNotNull($collection);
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
