<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomCollection;
use Tests\ON\Data\Fixture\CustomDisplay;
use Tests\ON\Data\Fixture\CustomField;
use Tests\ON\Data\Fixture\CustomInterface;
use Tests\ON\Data\Fixture\CustomMutableCollection;
use Tests\ON\Data\Fixture\CustomMutableDisplay;
use Tests\ON\Data\Fixture\CustomMutableField;
use Tests\ON\Data\Fixture\CustomMutableInterface;
use Tests\ON\Data\Fixture\CustomMutableRelation;
use Tests\ON\Data\Fixture\CustomRelation;
use Tests\ON\Data\PlainDataAsserts;

final class RegistryStorageTest extends TestCase
{
	use PlainDataAsserts;

	public function testRegistryToArrayIsPlainDataAndRestoresCustomWrappers(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users', CustomMutableCollection::class);
		$users->table('app_users')->primaryKey('id')->metadata('domain', 'accounts');

		$id = $users->field('id', 'int', CustomMutableField::class)
			->column('user_id')
			->required(true)
			->extend(MutableUiDefinitionPlugin::class)
				->display(CustomMutableDisplay::class)->type('badge')->color('green')->end()
				->interface(CustomMutableInterface::class)->limit(32)->end()
				->end()
			->metadata('kind', 'pk');

		$manager = $users->relation('manager', CustomMutableRelation::class)
			->collection('users')
			->innerKey('id')
			->outerKey('id')
			->extend(MutableUiDefinitionPlugin::class)
				->display(CustomMutableDisplay::class)->type('relation')->color('blue')->end()
				->interface(CustomMutableInterface::class)->limit(12)->end()
				->end()
			->metadata('role', 'self');

		$registry = $definitions->build();
		$exported = $registry->toArray();

		self::assertPlainData($exported);
		self::assertSame(Registry::FORMAT_KIND, $exported['kind']);
		self::assertSame(Registry::FORMAT_VERSION, $exported['version']);
		self::assertSame(CustomCollection::class, $exported['collections']['users']['class']);
		self::assertSame(CustomField::class, $exported['collections']['users']['fields']['id']['class']);
		self::assertSame(CustomRelation::class, $exported['collections']['users']['relations']['manager']['class']);
		self::assertSame(CustomDisplay::class, $exported['collections']['users']['fields']['id']['extend'][UiDefinitionPlugin::class]['display']['class']);
		self::assertSame(CustomInterface::class, $exported['collections']['users']['fields']['id']['extend'][UiDefinitionPlugin::class]['interface']['class']);
		self::assertArrayNotHasKey('name', $exported['collections']['users']);
		self::assertArrayNotHasKey('name', $exported['collections']['users']['fields']['id']);
		self::assertArrayNotHasKey('name', $exported['collections']['users']['relations']['manager']);

		$restored = Registry::fromArray($exported);
		$restoredUsers = $restored->getCollection('users');

		self::assertNotNull($restoredUsers);
		self::assertSame($exported, $restored->toArray());
		self::assertInstanceOf(CustomCollection::class, $restoredUsers);
		self::assertSame($id->getName(), $restoredUsers->getField('id')?->getName());
		self::assertSame($manager->getName(), $restoredUsers->getRelation('manager')?->getName());
		self::assertInstanceOf(CustomField::class, $restoredUsers->getField('id'));
		self::assertInstanceOf(CustomRelation::class, $restoredUsers->getRelation('manager'));
		self::assertInstanceOf(CustomDisplay::class, $restoredUsers->getField('id')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay());
		self::assertInstanceOf(CustomInterface::class, $restoredUsers->getField('id')?->getPlugin(UiDefinitionPlugin::class)?->getInterface());
	}

	public function testNodesKeepStableIdentityAndExportCurrentValues(): void
	{
		$definitions = new Definitions();
		$field = $definitions->collection('posts')
			->field('title', 'string')
			->required(true)
			->extend(MutableUiDefinitionPlugin::class)
				->display(CustomMutableDisplay::class)->type('headline')->color('red')->end()
				->interface(CustomMutableInterface::class)->limit(80)->end()
				->end();

		$ui = $field->getPlugin(UiDefinitionPlugin::class);
		self::assertSame($definitions->getCollection('posts'), $definitions->getCollection('posts'));
		self::assertSame($field, $definitions->getCollection('posts')?->getField('title'));
		self::assertSame($ui?->getDisplay(), $ui?->getDisplay());
		self::assertSame($ui?->getInterface(), $ui?->getInterface());

		$field->required(false);
		self::assertFalse($definitions->toArray()['collections']['posts']['fields']['title']['required']);

		$registry = $definitions->build();
		$builtPosts = $registry->getCollection('posts');
		$builtField = $builtPosts?->getField('title');
		$builtUi = $builtField?->getPlugin(UiDefinitionPlugin::class);
		self::assertSame($builtPosts, $registry->getCollection('posts'));
		self::assertSame($builtField, $builtPosts?->getField('title'));
		self::assertSame($builtUi?->getDisplay(), $builtUi?->getDisplay());
		self::assertSame($builtUi?->getInterface(), $builtUi?->getInterface());
		self::assertFalse($registry->toArray()['collections']['posts']['fields']['title']['required']);
	}

	public function testMissingRestoredMemberMapsWriteToDraftStorage(): void
	{
		$definitions = Definitions::fromArray([
			'kind' => Definitions::FORMAT_KIND,
			'version' => Definitions::FORMAT_VERSION,
			'collections' => ['items' => ['class' => CustomMutableCollection::class]],
			'views' => [],
		]);
		$items = $definitions->collection('items');
		$items->field('id', 'int');
		$items->hasOne('parent', 'items')->innerKey('id')->outerKey('id');

		$restored = Definitions::fromArray($definitions->toArray())->collection('items');
		self::assertNotNull($restored->getField('id'));
		self::assertNotNull($restored->getRelation('parent'));

		$built = $definitions->build()->getCollection('items');
		self::assertInstanceOf(CustomCollection::class, $built);
		self::assertNotNull($built->getField('id'));
		self::assertNotNull($built->getRelation('parent'));
	}

	public function testCanonicalRegistryArrayRoundTripsIdempotently(): void
	{
		$seed = new Definitions();
		$seed->collection(' post.user ', CustomMutableCollection::class)
			->field('id', 'int', CustomMutableField::class)->end()
			->end();

		$canonical = $seed->build()->toArray();
		$canonical['views'] = [
			' report summary ' => [
				'class' => 'ON\\Data\\Definition\\View\\ViewDefinition',
				'source' => ' post.user ',
				'fields' => [
					'label' => ['class' => 'ON\\Data\\Definition\\View\\ViewField', 'type' => 'string'],
				],
				'relations' => [],
				'metadata' => [],
			],
		];

		$registry = Registry::fromArray($canonical);
		self::assertFalse($registry->hasDefinition(' report summary '));
		self::assertNotNull($registry->getCollection(' post.user '));
		$restored = $registry->toArray();

		self::assertSame($canonical, $restored);
		self::assertArrayHasKey(' post.user ', $restored['collections']);
		self::assertArrayHasKey(' report summary ', $restored['views']);
	}

	public function testDefinitionsRejectsObjectMetadataOnAssignment(): void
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
				return CustomMutableCollection::class;
			}
		};

		$users = $definitions->collection('users');
		$users->primaryKey('id')->field('id', 'int')->end();

		self::assertInstanceOf(CustomMutableCollection::class, $users);

		$draftExported = $definitions->toArray();
		self::assertPlainData($draftExported);
		self::assertSame(CustomMutableCollection::class, $draftExported['collections']['users']['class']);

		$subclass = $definitions::class;
		$restoredDefs = $subclass::fromArray($draftExported);
		self::assertInstanceOf(CustomMutableCollection::class, $restoredDefs->getCollection('users'));
		self::assertSame($draftExported, $restoredDefs->toArray());

		$registry = $definitions->build();
		self::assertInstanceOf(CustomCollection::class, $registry->getCollection('users'));
		$registryExported = $registry->toArray();
		self::assertSame(CustomCollection::class, $registryExported['collections']['users']['class']);
		self::assertInstanceOf(CustomCollection::class, Registry::fromArray($registryExported)->getCollection('users'));
	}

	public function testMetadataReadsWithoutMutationRoundTripsAndRejectsObjects(): void
	{
		$definitions = new Definitions();

		self::assertNull($definitions->metadata('missing'));
		self::assertNull($definitions->metadata('nested.key'));
		self::assertArrayNotHasKey('metadata', $definitions->toArray());

		$definitions->metadata('overnight.registryBehaviors', [
			'MyBehavior' => ['enabled' => true],
		]);
		self::assertSame(['enabled' => true], $definitions->metadata('overnight.registryBehaviors.MyBehavior'));

		$exported = $definitions->build()->toArray();
		self::assertPlainData($exported);

		$restored = Registry::fromArray($exported);
		self::assertSame(
			['MyBehavior' => ['enabled' => true]],
			$restored->metadata('overnight.registryBehaviors'),
		);
		self::assertSame($exported, $restored->toArray());

		$badDefinitions = new Definitions();

		$this->expectException(InvalidDefinitionDataException::class);
		$badDefinitions->metadata('bad', new stdClass());
	}
}
