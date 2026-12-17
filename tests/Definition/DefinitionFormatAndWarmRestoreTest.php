<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use Benchmarks\ON\Data\Definition\DefinitionSchemaFixture;
use InvalidArgumentException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Interface\DropdownInterface;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\M2MThrough;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\ValuePlugin;
use Tests\ON\Data\PlainDataAsserts;

final class DefinitionFormatAndWarmRestoreTest extends TestCase
{
	use PlainDataAsserts;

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

		// Cross-loading is rejected.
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
			['kind' => Registry::FORMAT_KIND, 'version' => 99, 'collections' => []],
			['kind' => Registry::FORMAT_KIND, 'version' => 1],
			['kind' => Registry::FORMAT_KIND, 'version' => 1, 'collections' => 'invalid'],
			['kind' => Registry::FORMAT_KIND, 'version' => 1, 'collections' => ['' => []]],
			['kind' => Registry::FORMAT_KIND, 'version' => 1, 'collections' => ['users' => 'invalid']],
			['kind' => Registry::FORMAT_KIND, 'version' => 1, 'collections' => [], 'metadata' => 'invalid'],
		];

		foreach ($badPayloads as $payload) {
			try {
				Registry::fromArray($payload);
				self::fail('Expected invalid payload to fail Registry::fromArray().');
			} catch (InvalidDefinitionDataException) {
			}
		}

		$this->expectException(InvalidDefinitionDataException::class);
		Definitions::fromArray(['kind' => Definitions::FORMAT_KIND, 'version' => 1, 'collections' => [], 'values' => 'invalid']);
	}

	public function testExportsAreDetachedPreservePassthroughKeysAndIsolateMutations(): void
	{
		$source = [
			'kind' => Definitions::FORMAT_KIND,
			'version' => Definitions::FORMAT_VERSION,
			'collections' => [
				'users' => [
					'class' => Collection::class,
					'values' => ['table' => 'users'],
					'fields' => [
						'id' => ['class' => Field::class, 'values' => ['type' => 'int']],
					],
				],
			],
			'views' => [
				'active_users' => ['collection' => 'users'],
			],
		];

		$definitions = Definitions::fromArray($source);
		$defExport = $definitions->toArray();
		DefinitionSchemaFixture::assertDetached($defExport);
		self::assertPlainData($defExport);
		self::assertSame(['active_users' => ['collection' => 'users']], $defExport['views'] ?? null);

		// Mutating exported arrays does not affect Definitions or built Registry.
		$defExport['collections']['users']['values']['table'] = 'mutated';
		self::assertSame('users', $definitions->getCollection('users')?->getTable());

		$registry = $definitions->build();
		$regExport = $registry->toArray();
		DefinitionSchemaFixture::assertDetached($regExport);
		self::assertPlainData($regExport);
		self::assertSame(['active_users' => ['collection' => 'users']], $regExport['views'] ?? null);

		$regExport['collections']['users']['values']['table'] = 'mutated_reg';
		self::assertSame('users', $registry->getCollection('users')?->getTable());
	}

	public function testWarmRestorePreservesStableIdentityAndExportEquivalenceAcrossLazyAccesses(): void
	{
		$definitions = new Definitions();
		$definitions->metadata('app', ['env' => 'prod']);
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('role', 'string')
				->extend(UiDefinitionPlugin::class)
					->display(RawDisplay::class)->type('badge')->end()
					->interface(DropdownInterface::class)->choices(['admin' => 'Admin'])->end()
					->end()
				->end()
			->manyToMany('tags', 'tags')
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

		$builtPayload = $definitions->build()->toArray();
		$warm = Registry::fromArray($builtPayload);

		self::assertSame($builtPayload, $warm->toArray());
		self::assertSame('prod', $warm->getMetadata('app.env'));

		$usersA = $warm->getCollection('users');
		$usersB = $warm->getCollection('users');
		self::assertNotNull($usersA);
		self::assertSame($usersA, $usersB);

		$roleA = $usersA->getField('role');
		$roleB = $usersA->getField('role');
		self::assertNotNull($roleA);
		self::assertSame($roleA, $roleB);

		$uiA = $roleA->getPlugin(UiDefinitionPlugin::class);
		$uiB = $roleA->getPlugin(UiDefinitionPlugin::class);
		self::assertNotNull($uiA);
		self::assertSame($uiA, $uiB);
		self::assertSame($uiA->getDisplay(), $uiB->getDisplay());
		self::assertSame($uiA->getInterface(), $uiB->getInterface());

		$m2m = $usersA->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $m2m);
		self::assertSame($m2m, $usersA->getRelation('tags'));
		$through = $m2m->getThrough();
		self::assertInstanceOf(M2MThrough::class, $through);
		self::assertSame($through, $m2m->getThrough());

		// Accessing every lazy wrapper does not mutate the exported payload.
		self::assertSame($builtPayload, $warm->toArray());
	}

	public function testMetadataSupportsExplicitNullDotPathsLiteralKeysRemovalAndPlainDataChecks(): void
	{
		$definitions = new Definitions();
		$definitions
			->metadata('explicit_null', null)
			->metadata('nested.deep.flag', true)
			->metadata('literal.dotted', 'nested_value')
			->metadata('literal.dotted', 'override_literal');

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

		$collection->removeMetadata('nullable_override');
		$collection->removeMetadata('ui.columns.title.width');
		self::assertFalse($collection->hasMetadata('nullable_override'));
		self::assertFalse($collection->hasMetadata('ui.columns.title.width'));
		self::assertSame('default', $collection->getMetadata('nullable_override', 'default'));

		$definitions->removeMetadata('explicit_null');
		self::assertFalse($definitions->hasMetadata('explicit_null'));

		// Literal key takes precedence over nested path when both exist.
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

		// Reject objects, closures, resources, and cyclic arrays.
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
			->validation('required', ['required' => 'Price required'])
			->extend(UiDefinitionPlugin::class)
				->interface(DropdownInterface::class)
					->choices(['a' => 'A'])
					->allowOther(false)
					->end()
				->end();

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
			$field->validation('numeric', ['numeric' => new stdClass()]);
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

		$dropdown = $field->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(DropdownInterface::class, $dropdown);

		try {
			$dropdown->setOptions([
				'allow_other' => true,
				'unknown_option' => 'nope',
			]);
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
