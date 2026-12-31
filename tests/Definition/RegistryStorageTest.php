<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use Benchmarks\ON\Data\Definition\DefinitionSchemaFixture;
use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Plugin\UiPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\M2MThrough;
use ON\Data\Definition\Widget\Dropdown;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomCollection;
use Tests\ON\Data\Fixture\CustomDisplay;
use Tests\ON\Data\Fixture\CustomField;
use Tests\ON\Data\Fixture\CustomRelation;
use Tests\ON\Data\Fixture\CustomWidget;
use Tests\ON\Data\Fixture\ValuePlugin;
use Tests\ON\Data\PlainDataAsserts;

final class RegistryStorageTest extends TestCase
{
	use PlainDataAsserts;

	public function testRelationMetadataSurvivesBothCacheBoundariesWithoutLoadingServices(): void
	{
		$definitions = new Definitions();
		$definitions->metadata('query.loaders.' . HasManyRelation::class, 'App\\CustomLoader');
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('manager_id', 'int');
		$users->relation('reports', HasManyRelation::class)
			->collection('users')->innerKey('id')->outerKey('manager_id')
			->metadata('orm.planner', null);

		$built = Definitions::fromArray($definitions->toArray())->build();
		$restored = Registry::fromArray($built->toArray());
		$relation = $restored->getCollection('users')?->getRelation('reports');
		self::assertNotNull($relation);
		self::assertSame('App\\CustomLoader', $restored->getMetadata('query.loaders.' . $relation::class));
		self::assertNull($relation->getMetadata('orm.planner', 'fallback'));
		self::assertFalse($relation->hasMetadata('query.loader'));
	}

	public function testVersionOneRelationOverridesCannotSilentlyFallBackToNativeHandlers(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('manager_id', 'int');
		$users->relation('reports', HasManyRelation::class)
			->collection('users')->innerKey('id')->outerKey('manager_id');

		foreach ([$definitions, $definitions->build()] as $source) {
			$payload = $source->toArray();
			$payload['version'] = 1;
			$payload['collections']['users']['relations']['reports']['values']['loader'] = 'App\\RestrictedLoader';

			try {
				$source::fromArray($payload);
				self::fail('Accepted a stale ' . $source::class . ' cache with a legacy loader override.');
			} catch (InvalidDefinitionDataException $error) {
				self::assertStringContainsString('version', $error->getMessage());
			}
		}
	}

	public function testRegistryToArrayIsPlainDataAndRestoresCustomNodes(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users', CustomCollection::class);
		$users->table('app_users')->primaryKey('id')->metadata('domain', 'accounts');

		$id = $users->field('id', 'int', CustomField::class)
			->column('user_id')
			->required(true)
			->extend(UiPlugin::class)
				->display(CustomDisplay::class)->type('badge')->color('green')->end()
				->widget(CustomWidget::class)->limit(32)->end()
				->end()
			->metadata('kind', 'pk');

		$manager = $users->relation('manager', CustomRelation::class)->metadata('query.loader', HasManyLoader::class)
			->collection('users')
			->innerKey('id')
			->outerKey('id')
			->extend(UiPlugin::class)
				->display(CustomDisplay::class)->type('relation')->color('blue')->end()
				->widget(CustomWidget::class)->limit(12)->end()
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
		self::assertSame(CustomDisplay::class, $all['collections']['users']['fields']['id']['plugins'][UiPlugin::class]['children']['display']['class']);
		self::assertSame(CustomWidget::class, $all['collections']['users']['fields']['id']['plugins'][UiPlugin::class]['children']['widget']['class']);
		self::assertArrayNotHasKey('name', $all['collections']['users']);
		self::assertArrayNotHasKey('name', $all['collections']['users']['fields']['id']);
		self::assertArrayNotHasKey('name', $all['collections']['users']['relations']['manager']);

		$restored = Registry::fromArray($all);
		$restoredUsers = $restored->getCollection('users');

		self::assertNotNull($restoredUsers);
		self::assertSame($all, $restored->toArray());
		self::assertInstanceOf(CustomCollection::class, $restoredUsers);
		$restoredId = $restoredUsers->getField('id');
		$restoredManager = $restoredUsers->getRelation('manager');
		self::assertInstanceOf(CustomField::class, $restoredId);
		self::assertInstanceOf(CustomRelation::class, $restoredManager);
		$restoredUi = $restoredId->getPlugin(UiPlugin::class);
		self::assertInstanceOf(UiPlugin::class, $restoredUi);
		self::assertSame($id->getName(), $restoredId->getName());
		self::assertSame($manager->getName(), $restoredManager->getName());
		self::assertInstanceOf(CustomDisplay::class, $restoredUi->getDisplay());
		self::assertInstanceOf(CustomWidget::class, $restoredUi->getWidget());
	}

	public function testVersionedEnvelopesRejectInvalidKindVersionAndMalformedContainers(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();

		$defPayload = $definitions->toArray();
		$regPayload = $definitions->build()->toArray();

		self::assertSame(Definitions::FORMAT_KIND, $defPayload['kind']);
		self::assertSame(Definitions::FORMAT_VERSION, $defPayload['version']);
		self::assertSame(Registry::FORMAT_KIND, $regPayload['kind']);
		self::assertSame(Registry::FORMAT_VERSION, $regPayload['version']);

		try {
			Registry::fromArray($defPayload);
			self::fail('Expected Registry::fromArray() to reject Definitions payload.');
		} catch (InvalidDefinitionDataException) {
		}

		try {
			Definitions::fromArray($regPayload);
			self::fail('Expected Definitions::fromArray() to reject Registry payload.');
		} catch (InvalidDefinitionDataException) {
		}

		$badPayloads = [
			[],
			['kind' => Registry::FORMAT_KIND, 'collections' => []],
			['kind' => Registry::FORMAT_KIND, 'version' => '1', 'collections' => []],
			['kind' => Registry::FORMAT_KIND, 'version' => 4, 'collections' => []],
			['kind' => Registry::FORMAT_KIND, 'version' => 99, 'collections' => []],
			['kind' => Registry::FORMAT_KIND, 'version' => Registry::FORMAT_VERSION],
			['kind' => Registry::FORMAT_KIND, 'version' => Registry::FORMAT_VERSION, 'collections' => 'invalid'],
			['kind' => Registry::FORMAT_KIND, 'version' => Registry::FORMAT_VERSION, 'collections' => ['' => []]],
			['kind' => Registry::FORMAT_KIND, 'version' => Registry::FORMAT_VERSION, 'collections' => ['users' => 'invalid']],
			['kind' => Registry::FORMAT_KIND, 'version' => Registry::FORMAT_VERSION, 'collections' => [], 'metadata' => 'invalid'],
		];

		foreach ($badPayloads as $payload) {
			try {
				Registry::fromArray($payload);
				self::fail('Expected invalid payload to fail Registry::fromArray().');
			} catch (InvalidDefinitionDataException) {
			}
		}

		$this->expectException(InvalidDefinitionDataException::class);
		Definitions::fromArray(['kind' => Definitions::FORMAT_KIND, 'version' => Definitions::FORMAT_VERSION, 'collections' => [], 'values' => 'invalid']);
	}

	public function testExportsAreDetachedPreservePassthroughKeysAndIsolateMutations(): void
	{
		$canonical = [
			'kind' => Definitions::FORMAT_KIND,
			'version' => Definitions::FORMAT_VERSION,
			'collections' => [
				' post.user ' => [
					'class' => CustomCollection::class,
					'values' => ['table' => ' post.user '],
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
					'values' => ['source' => ' post.user '],
				],
			],
		];

		$definitions = Definitions::fromArray($canonical);
		$defExport = $definitions->toArray();
		DefinitionSchemaFixture::assertDetached($defExport);
		self::assertPlainData($defExport);
		self::assertSame($canonical['views'], $defExport['views'] ?? null);

		$defExport['collections'][' post.user ']['values']['table'] = 'mutated';
		self::assertSame(' post.user ', $definitions->getCollection(' post.user ')?->getTable());

		$registry = $definitions->build();
		$regExport = $registry->toArray();
		DefinitionSchemaFixture::assertDetached($regExport);
		self::assertPlainData($regExport);
		self::assertArrayHasKey(' post.user ', $regExport['collections']);
		self::assertArrayHasKey(' report summary ', $regExport['views']);

		$warm = Registry::fromArray($regExport);
		$warmPostUser = $warm->getCollection(' post.user ');
		self::assertFalse($warm->hasCollection(' report summary '));
		self::assertNotNull($warmPostUser);
		self::assertSame($regExport, $warm->toArray());

		$regExport['collections'][' post.user ']['values']['table'] = 'mutated_reg';
		self::assertSame(' post.user ', $warmPostUser->getTable());
	}

	public function testWarmRestoreAndAuthoringPreserveStableIdentityWithoutMutatingExports(): void
	{
		$definitions = new Definitions();
		$definitions->metadata('app', ['env' => 'prod']);
		$field = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('role', 'string')->required(true);
		$field->extend(UiPlugin::class)
			->display(RawDisplay::class)->type('badge')->end()
			->widget(Dropdown::class)->choices(['admin' => 'Admin'])->end();

		$definitions->collection('users')->manyToMany('tags', 'tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tags')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$definitions->collection('user_tags')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();

		$ui = $field->getPlugin(UiPlugin::class);
		self::assertNotNull($ui);
		self::assertSame($definitions->getCollection('users'), $definitions->getCollection('users'));
		self::assertSame($field, $definitions->getCollection('users')?->getField('role'));
		self::assertSame($ui->getDisplay(), $ui->getDisplay());
		self::assertSame($ui->getWidget(), $ui->getWidget());

		$field->required(false);
		$builtPayload = $definitions->build()->toArray();
		self::assertFalse($builtPayload['collections']['users']['fields']['role']['values']['required']);

		$warm = Registry::fromArray($builtPayload);
		self::assertSame($builtPayload, $warm->toArray());
		self::assertSame('prod', $warm->getMetadata('app.env'));

		$users = $warm->getCollection('users');
		self::assertNotNull($users);
		self::assertSame($users, $warm->getCollection('users'));

		$role = $users->getField('role');
		self::assertNotNull($role);
		self::assertSame($role, $users->getField('role'));

		$warmUi = $role->getPlugin(UiPlugin::class);
		self::assertNotNull($warmUi);
		self::assertSame($warmUi, $role->getPlugin(UiPlugin::class));
		self::assertSame($warmUi->getDisplay(), $warmUi->getDisplay());
		self::assertSame($warmUi->getWidget(), $warmUi->getWidget());

		$m2m = $users->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $m2m);
		self::assertSame($m2m, $users->getRelation('tags'));
		$through = $m2m->getThrough();
		self::assertInstanceOf(M2MThrough::class, $through);
		self::assertSame($through, $m2m->getThrough());

		self::assertSame($builtPayload, $warm->toArray());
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

		$all = $definitions->build()->toArray();
		self::assertPlainData($all);
		self::assertSame(CustomCollection::class, $all['collections']['users']['class']);

		$subclass = $definitions::class;
		$restoredDefinitions = $subclass::fromArray($definitions->toArray());
		self::assertInstanceOf(CustomCollection::class, $restoredDefinitions->getCollection('users'));

		$restoredRegistry = Registry::fromArray($all);
		self::assertInstanceOf(CustomCollection::class, $restoredRegistry->getCollection('users'));
		self::assertSame($all, $restoredRegistry->toArray());
	}

	public function testMetadataSupportsExplicitNullDotPathsLiteralKeysRemovalAndPlainDataChecks(): void
	{
		$definitions = new Definitions();
		self::assertNull($definitions->getMetadata('missing'));
		self::assertFalse($definitions->hasMetadata('nested.key'));
		self::assertArrayNotHasKey('metadata', $definitions->toArray());

		$definitions
			->metadata('explicit_null', null)
			->metadata('nested.deep.flag', true)
			->metadata('app.registryBehaviors', ['MyBehavior' => ['enabled' => true]]);

		self::assertTrue($definitions->hasMetadata('explicit_null'));
		self::assertNull($definitions->getMetadata('explicit_null', 'fallback'));
		self::assertSame('fallback', $definitions->getMetadata('missing_key', 'fallback'));
		self::assertTrue($definitions->getMetadata('nested.deep.flag'));

		$collection = $definitions->collection('users')
			->metadata('nullable_override', null)
			->metadata('ui.columns.title.width', 120);

		self::assertTrue($collection->hasMetadata('nullable_override'));
		self::assertNull($collection->getMetadata('nullable_override', 'default'));
		self::assertSame(120, $collection->getMetadata('ui.columns.title.width'));

		$registry = $definitions->build();
		self::assertSame(['enabled' => true], $registry->getMetadata('app.registryBehaviors.MyBehavior'));
		self::assertNull($registry->getCollection('users')?->getMetadata('nullable_override', 'default'));

		$restored = Registry::fromArray($registry->toArray());
		self::assertSame(['MyBehavior' => ['enabled' => true]], $restored->getMetadata('app.registryBehaviors'));

		$collection->removeMetadata('nullable_override');
		$collection->removeMetadata('ui.columns.title.width');
		self::assertFalse($collection->hasMetadata('nullable_override'));
		self::assertFalse($collection->hasMetadata('ui.columns.title.width'));

		$definitions->removeMetadata('explicit_null');
		self::assertFalse($definitions->hasMetadata('explicit_null'));

		$literalCollision = Definitions::fromArray([
			'kind' => Definitions::FORMAT_KIND,
			'version' => Definitions::FORMAT_VERSION,
			'collections' => [],
			'metadata' => [
				'a.b' => 'literal',
				'a' => ['b' => 'nested'],
			],
		]);
		self::assertSame('literal', $literalCollision->getMetadata('a.b'));

		try {
			$collection->metadata('bad_object', new stdClass());
			self::fail('Expected object metadata to fail.');
		} catch (InvalidDefinitionDataException) {
		}

		try {
			$collection->metadata('bad_closure', static fn (): int => 1);
			self::fail('Expected closure metadata to fail.');
		} catch (InvalidDefinitionDataException) {
		}

		$stream = fopen('php://memory', 'rb');
		self::assertIsResource($stream);

		try {
			$collection->metadata('bad_resource', $stream);
			self::fail('Expected resource metadata to fail.');
		} catch (InvalidDefinitionDataException) {
		} finally {
			fclose($stream);
		}

		$cycle = [];
		$cycle['self'] = &$cycle;

		$this->expectException(InvalidDefinitionDataException::class);
		$collection->metadata('bad_cycle', $cycle);
	}

	public function testFailedCompoundUpdatesRemainAtomic(): void
	{
		$definitions = new Definitions();
		$collection = $definitions->collection('users');
		$field = $collection->field('price', 'float')
			->decimal(10, 2)
			->validation('required', ['required' => 'Price required']);

		$dropdown = $field->extend(UiPlugin::class)
			->widget(Dropdown::class)
			->choices(['a' => 'A'])
			->allowOther(false);

		$relation = $collection->relation('posts', HasManyRelation::class)
			->collection('posts')
			->innerKey(['id'])
			->outerKey(['user_id']);

		try {
			$field->decimal(4, 6);
			self::fail('Expected invalid decimal scale to fail.');
		} catch (InvalidArgumentException) {
		}
		self::assertSame(10, $field->getNumericPrecision());
		self::assertSame(2, $field->getNumericScale());

		try {
			/** @phpstan-var array<string, string> $invalidMessages */
			$invalidMessages = ['numeric' => new stdClass()];
			$field->validation('numeric', $invalidMessages);
			self::fail('Expected non-plain validation message to fail.');
		} catch (InvalidDefinitionDataException) {
		}
		self::assertSame('required', $field->getValidation());
		self::assertSame(['required' => 'Price required'], $field->getValidationMessages());

		try {
			$field->extend(ValuePlugin::class, new stdClass());
			self::fail('Expected non-plain plugin value to fail.');
		} catch (InvalidDefinitionDataException) {
		}
		self::assertFalse($field->hasPlugin(ValuePlugin::class));

		try {
			$dropdown->setOptions(['allow_other' => true, 'unknown_option' => 'nope']);
			self::fail('Expected unknown option to fail.');
		} catch (InvalidArgumentException) {
		}
		self::assertFalse($dropdown->isAllowOther());

		try {
			$relation->innerKey(['id', 'id']);
			self::fail('Expected duplicate inner keys to fail.');
		} catch (InvalidArgumentException) {
		}
		self::assertSame(['id'], $relation->getInnerKeys());

		try {
			$relation->outerKey([]);
			self::fail('Expected empty outer keys to fail.');
		} catch (InvalidArgumentException) {
		}
		self::assertSame(['user_id'], $relation->getOuterKeys());
	}
}
