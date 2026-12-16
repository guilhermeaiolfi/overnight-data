<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomCollection;
use Tests\ON\Data\Fixture\CustomDisplay;
use Tests\ON\Data\Fixture\CustomField;
use Tests\ON\Data\Fixture\CustomInterface;
use Tests\ON\Data\Fixture\CustomRelation;
use Tests\ON\Data\PlainDataAsserts;

final class RegistryStorageTest extends TestCase
{
	use PlainDataAsserts;

	public function testRegistryAllIsPlainDataAndRestoresCustomWrappers(): void
	{
		$registry = new Registry();
		$users = $registry->collection('users', CustomCollection::class);
		$users->table('app_users')->primaryKey('id')->metadata('domain', 'accounts');

		$id = $users->field('id', 'int', CustomField::class)
			->column('user_id')
			->required(true)
			->extend(UiDefinitionPlugin::class)
				->display(CustomDisplay::class)->type('badge')->color('green')->end()
				->interface(CustomInterface::class)->limit(32)->end()
				->end()
			->metadata('kind', 'pk');

		$manager = $users->relation('manager', CustomRelation::class)
			->collection('users')
			->innerKey('id')
			->outerKey('id')
			->extend(UiDefinitionPlugin::class)
				->display(CustomDisplay::class)->type('relation')->color('blue')->end()
				->interface(CustomInterface::class)->limit(12)->end()
				->end()
			->metadata('role', 'self');

		$all = $registry->all();

		self::assertPlainData($all);
		self::assertSame(CustomCollection::class, $all['collections']['users']['class']);
		self::assertSame(CustomField::class, $all['collections']['users']['fields']['id']['class']);
		self::assertSame(CustomRelation::class, $all['collections']['users']['relations']['manager']['class']);
		self::assertSame(CustomDisplay::class, $all['collections']['users']['fields']['id']['extend'][UiDefinitionPlugin::class]['display']['class']);
		self::assertSame(CustomInterface::class, $all['collections']['users']['fields']['id']['extend'][UiDefinitionPlugin::class]['interface']['class']);
		self::assertArrayNotHasKey('name', $all['collections']['users']);
		self::assertArrayNotHasKey('name', $all['collections']['users']['fields']['id']);
		self::assertArrayNotHasKey('name', $all['collections']['users']['relations']['manager']);

		$restored = new Registry($all);
		$restoredUsers = $restored->getCollection('users');

		self::assertNotNull($restoredUsers);
		self::assertSame($all, $restored->all());
		self::assertInstanceOf(CustomCollection::class, $restoredUsers);
		self::assertSame($id->getName(), $restoredUsers->getField('id')?->getName());
		self::assertSame($manager->getName(), $restoredUsers->getRelation('manager')?->getName());
		self::assertInstanceOf(CustomField::class, $restoredUsers->getField('id'));
		self::assertInstanceOf(CustomRelation::class, $restoredUsers->getRelation('manager'));
		self::assertInstanceOf(CustomDisplay::class, $restoredUsers->getField('id')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay());
		self::assertInstanceOf(CustomInterface::class, $restoredUsers->getField('id')?->getPlugin(UiDefinitionPlugin::class)?->getInterface());
	}

	public function testWrappersStayBoundToMasterArrayWithStableIdentity(): void
	{
		$registry = new Registry();
		$field = $registry->collection('posts')
			->field('title', 'string')
			->required(true)
			->extend(UiDefinitionPlugin::class)
				->display(CustomDisplay::class)->type('headline')->color('red')->end()
				->interface(CustomInterface::class)->limit(80)->end()
				->end();

		$ui = $field->getPlugin(UiDefinitionPlugin::class);
		self::assertSame($registry->getCollection('posts'), $registry->getCollection('posts'));
		self::assertSame($field, $registry->getCollection('posts')?->getField('title'));
		self::assertSame($ui?->getDisplay(), $ui?->getDisplay());
		self::assertSame($ui?->getInterface(), $ui?->getInterface());

		$field->required(false);
		self::assertFalse($registry->all()['collections']['posts']['fields']['title']['required']);
	}

	public function testMissingRestoredMemberMapsWriteToCollectionStorage(): void
	{
		$registry = new Registry([
			'collections' => ['items' => ['class' => CustomCollection::class]],
			'views' => [],
		]);
		$items = $registry->collection('items');
		$items->field('id', 'int');
		$items->hasOne('parent', 'items');

		$restored = (new Registry($registry->all()))->collection('items');
		self::assertNotNull($restored->getField('id'));
		self::assertNotNull($restored->getRelation('parent'));
	}

	public function testCanonicalRegistryArrayRoundTripsIdempotently(): void
	{
		$canonical = [
			'collections' => [
				' post.user ' => [
					'class' => CustomCollection::class,
					'table' => ' post.user ',
					'primaryKey' => [],
					'fields' => [
						'id' => ['class' => CustomField::class, 'type' => 'int'],
					],
					'relations' => [],
					'metadata' => [],
				],
			],
			'views' => [
				' report summary ' => [
					'class' => 'ON\\Data\\Definition\\View\\ViewDefinition',
					'source' => ' post.user ',
					'fields' => [
						'label' => ['class' => 'ON\\Data\\Definition\\View\\ViewField', 'type' => 'string'],
					],
					'relations' => [],
					'metadata' => [],
				],
			],
		];

		$registry = new Registry($canonical);
		self::assertFalse($registry->hasDefinition(' report summary '));
		self::assertNotNull($registry->getCollection(' post.user '));
		$restored = $registry->all();

		self::assertSame($canonical, $restored);
		self::assertArrayHasKey(' post.user ', $restored['collections']);
		self::assertArrayHasKey(' report summary ', $restored['views']);
	}

	public function testRegistryExportRejectsObjectMetadata(): void
	{
		$registry = new Registry();
		$registry->collection('users')
			->metadata('payload', new stdClass());

		$this->expectException(InvalidDefinitionDataException::class);
		$registry->all();
	}

	public function testRegistrySubclassCanOverrideDefaultCollectionClass(): void
	{
		$registry = new class () extends Registry {
			protected function defaultCollectionClass(): string
			{
				return CustomCollection::class;
			}
		};

		$users = $registry->collection('users');
		$users->primaryKey('id')->field('id', 'int')->end();

		self::assertInstanceOf(CustomCollection::class, $users);

		$all = $registry->all();
		self::assertPlainData($all);
		self::assertSame(CustomCollection::class, $all['collections']['users']['class']);

		$subclass = $registry::class;
		$restored = new $subclass($all);
		self::assertInstanceOf(CustomCollection::class, $restored->getCollection('users'));
		self::assertSame($all, $restored->all());
	}

	public function testRegistryMetadataReadsWithoutMutationRoundTripsAndRejectsObjects(): void
	{
		$registry = new Registry();

		self::assertNull($registry->metadata('missing'));
		self::assertNull($registry->metadata('nested.key'));
		self::assertArrayNotHasKey('metadata', $registry->all());

		$registry->metadata('overnight.registryBehaviors', [
			'MyBehavior' => ['enabled' => true],
		]);
		self::assertSame(['enabled' => true], $registry->metadata('overnight.registryBehaviors.MyBehavior'));

		$all = $registry->all();
		self::assertPlainData($all);

		$restored = new Registry($all);
		self::assertSame(
			['MyBehavior' => ['enabled' => true]],
			$restored->metadata('overnight.registryBehaviors'),
		);
		self::assertSame($all, $restored->all());

		$badRegistry = new Registry();
		$badRegistry->metadata('bad', new stdClass());

		$this->expectException(InvalidDefinitionDataException::class);
		$badRegistry->all();
	}
}
