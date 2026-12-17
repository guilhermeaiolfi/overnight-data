<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Definitions;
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

	public function testRegistryToArrayIsPlainDataAndRestoresCustomNodes(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users', CustomCollection::class);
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

		$registry = $definitions->build();
		$all = $registry->toArray();

		self::assertPlainData($all);
		self::assertSame(Registry::FORMAT_KIND, $all['kind']);
		self::assertSame(Registry::FORMAT_VERSION, $all['version']);
		self::assertSame(CustomCollection::class, $all['collections']['users']['class']);
		self::assertSame(CustomField::class, $all['collections']['users']['fields']['id']['class']);
		self::assertSame(CustomRelation::class, $all['collections']['users']['relations']['manager']['class']);
		self::assertSame(CustomDisplay::class, $all['collections']['users']['fields']['id']['plugins'][UiDefinitionPlugin::class]['children']['display']['class']);
		self::assertSame(CustomInterface::class, $all['collections']['users']['fields']['id']['plugins'][UiDefinitionPlugin::class]['children']['interface']['class']);
		self::assertArrayNotHasKey('name', $all['collections']['users']);
		self::assertArrayNotHasKey('name', $all['collections']['users']['fields']['id']);
		self::assertArrayNotHasKey('name', $all['collections']['users']['relations']['manager']);

		$restored = Registry::fromArray($all);
		$restoredUsers = $restored->getCollection('users');

		self::assertNotNull($restoredUsers);
		self::assertSame($all, $restored->toArray());
		self::assertInstanceOf(CustomCollection::class, $restoredUsers);
		self::assertSame($id->getName(), $restoredUsers->getField('id')?->getName());
		self::assertSame($manager->getName(), $restoredUsers->getRelation('manager')?->getName());
		self::assertInstanceOf(CustomField::class, $restoredUsers->getField('id'));
		self::assertInstanceOf(CustomRelation::class, $restoredUsers->getRelation('manager'));
		self::assertInstanceOf(CustomDisplay::class, $restoredUsers->getField('id')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay());
		self::assertInstanceOf(CustomInterface::class, $restoredUsers->getField('id')?->getPlugin(UiDefinitionPlugin::class)?->getInterface());
	}

	public function testNodesStayConsistentWithExportedStateAndPreserveIdentity(): void
	{
		$definitions = new Definitions();
		$field = $definitions->collection('posts')
			->field('title', 'string')
			->required(true)
			->extend(UiDefinitionPlugin::class)
				->display(CustomDisplay::class)->type('headline')->color('red')->end()
				->interface(CustomInterface::class)->limit(80)->end()
				->end();

		$ui = $field->getPlugin(UiDefinitionPlugin::class);
		self::assertSame($definitions->getCollection('posts'), $definitions->getCollection('posts'));
		self::assertSame($field, $definitions->getCollection('posts')?->getField('title'));
		self::assertSame($ui?->getDisplay(), $ui?->getDisplay());
		self::assertSame($ui?->getInterface(), $ui?->getInterface());

		$field->required(false);
		self::assertFalse($definitions->toArray()['collections']['posts']['fields']['title']['values']['required']);
		self::assertFalse($definitions->build()->toArray()['collections']['posts']['fields']['title']['values']['required']);
	}

	public function testDefinitionsCanResumeRestoredCollectionsWithoutPrepopulatedMaps(): void
	{
		$definitions = Definitions::fromArray([
			'kind' => Definitions::FORMAT_KIND,
			'version' => Definitions::FORMAT_VERSION,
			'collections' => ['items' => ['class' => CustomCollection::class]],
		]);
		$items = $definitions->collection('items');
		$items->field('id', 'int');
		$items->hasOne('parent', 'items')->innerKey('id')->outerKey('id')->end();

		$restored = Registry::fromArray($definitions->build()->toArray())->getCollection('items');
		self::assertNotNull($restored);
		self::assertNotNull($restored->getField('id'));
		self::assertNotNull($restored->getRelation('parent'));
	}

	public function testCanonicalRegistryArrayRoundTripsIdempotentlyIncludingPassthrough(): void
	{
		$canonical = [
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => [
				' post.user ' => [
					'class' => CustomCollection::class,
					'values' => [
						'table' => ' post.user ',
					],
					'fields' => [
						'id' => [
							'class' => CustomField::class,
							'values' => ['type' => 'int'],
						],
					],
				],
			],
			'views' => [
				' report summary ' => [
					'class' => 'ON\\Data\\Definition\\View\\ViewDefinition',
					'values' => [
						'source' => ' post.user ',
					],
					'fields' => [
						'label' => [
							'class' => 'ON\\Data\\Definition\\View\\ViewField',
							'values' => ['type' => 'string'],
						],
					],
				],
			],
		];

		$registry = Registry::fromArray($canonical);
		self::assertFalse($registry->hasCollection(' report summary '));
		self::assertNotNull($registry->getCollection(' post.user '));
		$restored = $registry->toArray();

		self::assertSame($canonical, $restored);
		self::assertArrayHasKey(' post.user ', $restored['collections']);
		self::assertArrayHasKey(' report summary ', $restored['views']);
	}

	public function testObjectMetadataIsRejectedImmediately(): void
	{
		$definitions = new Definitions();

		$this->expectException(InvalidDefinitionDataException::class);
		$definitions->collection('users')->metadata('payload', new stdClass());
	}

	public function testDefinitionsSubclassCanOverrideDefaultCollectionClass(): void
	{
		$definitions = new class () extends Definitions {
			protected function defaultCollectionClass(): string
			{
				return CustomCollection::class;
			}
		};

		$users = $definitions->collection('users');
		$users->primaryKey('id')->field('id', 'int')->end();

		self::assertInstanceOf(CustomCollection::class, $users);

		$registry = $definitions->build();
		$all = $registry->toArray();
		self::assertPlainData($all);
		self::assertSame(CustomCollection::class, $all['collections']['users']['class']);

		$subclass = $definitions::class;
		$restoredDefinitions = $subclass::fromArray($definitions->toArray());
		self::assertInstanceOf(CustomCollection::class, $restoredDefinitions->getCollection('users'));

		$restoredRegistry = Registry::fromArray($all);
		self::assertInstanceOf(CustomCollection::class, $restoredRegistry->getCollection('users'));
		self::assertSame($all, $restoredRegistry->toArray());
	}

	public function testRootMetadataRoundTripsAndRejectsObjects(): void
	{
		$definitions = new Definitions();

		self::assertNull($definitions->getMetadata('missing'));
		self::assertNull($definitions->getMetadata('nested.key'));
		self::assertFalse($definitions->hasMetadata('nested.key'));
		self::assertArrayNotHasKey('metadata', $definitions->toArray());

		$definitions->metadata('app.registryBehaviors', [
			'MyBehavior' => ['enabled' => true],
		]);
		self::assertSame(['enabled' => true], $definitions->getMetadata('app.registryBehaviors.MyBehavior'));

		$registry = $definitions->build();
		self::assertSame(['enabled' => true], $registry->getMetadata('app.registryBehaviors.MyBehavior'));

		$all = $registry->toArray();
		self::assertPlainData($all);

		$restored = Registry::fromArray($all);
		self::assertSame(
			['MyBehavior' => ['enabled' => true]],
			$restored->getMetadata('app.registryBehaviors'),
		);
		self::assertSame($all, $restored->toArray());

		$this->expectException(InvalidDefinitionDataException::class);
		$definitions->metadata('bad', new stdClass());
	}
}
