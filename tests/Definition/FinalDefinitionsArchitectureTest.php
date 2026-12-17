<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Interface\MutableTextareaInterface;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\M2MThrough;
use ON\Data\Definition\Relation\MutableM2MRelation;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;
use Tests\ON\Data\Fixture\CustomDisplay;
use Tests\ON\Data\Fixture\CustomInterface;
use Tests\ON\Data\Fixture\CustomMutableDisplay;
use Tests\ON\Data\Fixture\CustomMutableInterface;
use Tests\ON\Data\Fixture\CustomMutableOwnedRelation;
use Tests\ON\Data\Fixture\CustomOwnedRelation;
use Tests\ON\Data\Fixture\CustomRelationOptions;

final class FinalDefinitionsArchitectureTest extends TestCase
{
	public function testFieldMapRejectsNonArrayBackedImplementations(): void
	{
		self::assertFalse(method_exists((new Definitions())->collection('posts')->getFields(), 'set'));
	}

	public function testRelationMapRejectsNonArrayBackedImplementations(): void
	{
		self::assertFalse(method_exists((new Definitions())->collection('posts')->getRelations(), 'set'));
	}

	public function testDisplayAndInterfaceCreationExportCompleteDefinitions(): void
	{
		$definitions = new Definitions();
		$field = $definitions->collection('posts')->field('title', 'string');

		$field->extend(MutableUiDefinitionPlugin::class)
			->display(CustomMutableDisplay::class)->type('badge')->color('green')->end()
			->interface(CustomMutableInterface::class)->limit(80)->end();

		$ui = $definitions->build()->toArray()['collections']['posts']['fields']['title']['extend'][UiDefinitionPlugin::class];
		self::assertIsArray($ui);
		self::assertSame(
			[
				'class' => CustomDisplay::class,
				'type' => 'badge',
				'color' => 'green',
				'font' => null,
				'italic' => null,
				'bold' => null,
				'prefix' => null,
				'suffix' => null,
				'background' => null,
				'icon' => null,
			],
			$ui['display'],
		);
		self::assertSame(
			[
				'class' => CustomInterface::class,
				'trim' => false,
				'placeholder' => null,
				'limit' => 80,
			],
			$ui['interface'],
		);
	}

	public function testStrictRestorationDefersInvalidNestedClassFailuresUntilAccess(): void
	{
		$registry = Registry::fromArray([
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => [
				'users' => [
					'class' => Collection::class,
					'table' => 'users',
					'fields' => [
						'id' => ['type' => 'int'],
					],
					'relations' => [
						'manager' => [
							'class' => stdClass::class,
						],
					],
				],
				'summary' => [
					'class' => Collection::class,
					'fields' => [
						'title' => [
							'class' => Field::class,
							'type' => 'string',
							'extend' => [
								UiDefinitionPlugin::class => [
									'class' => UiDefinitionPlugin::class,
									'display' => ['class' => stdClass::class],
									'interface' => ['class' => stdClass::class],
								],
							],
						],
					],
				],
			],
		]);

		self::assertNotNull($registry->getCollection('users'));
		self::assertNotNull($registry->getCollection('summary'));

		try {
			$registry->getCollection('users')?->getField('id');
			self::fail('Expected invalid field class discriminator to fail on access.');
		} catch (InvalidDefinitionClassException) {
		}

		try {
			$registry->getCollection('users')?->getRelation('manager');
			self::fail('Expected invalid relation class discriminator to fail on access.');
		} catch (InvalidDefinitionClassException) {
		}

		try {
			$registry->getCollection('summary')?->getField('title')?->getPlugin(UiDefinitionPlugin::class)?->getDisplay();
			self::fail('Expected invalid display class discriminator to fail on access.');
		} catch (InvalidDefinitionClassException) {
		}

		$this->expectException(InvalidDefinitionClassException::class);
		$registry->getCollection('summary')?->getField('title')?->getPlugin(UiDefinitionPlugin::class)?->getInterface();
	}

	public function testManyToManyThroughRestoresWithoutMutatingDefinitionArray(): void
	{
		$definitions = new Definitions();
		$definitions->collection('article')
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();
		$definitions->collection('tag')
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();
		$definitions->collection('article_tag')
			->field('article_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();

		$relation = $definitions->getCollection('article')
			?->relation('tags', MutableM2MRelation::class)
			->collection('tag')
			->innerKey('id')
			->outerKey('id')
			->through('article_tag')
				->innerKey('article_id')
				->outerKey('tag_id')
				->end();

		self::assertInstanceOf(MutableM2MRelation::class, $relation);

		$exported = $definitions->build()->toArray();
		$restored = Registry::fromArray($exported);
		$before = $restored->toArray();
		$restoredRelation = $restored->getCollection('article')?->getRelation('tags');

		self::assertInstanceOf(M2MRelation::class, $restoredRelation);
		self::assertTrue($restoredRelation->hasThrough());
		$through = $restoredRelation->getThrough();
		self::assertInstanceOf(M2MThrough::class, $through);
		self::assertSame('article_tag', $through->getCollectionName());
		self::assertSame(['article_id'], $through->getInnerKeys());
		self::assertSame(['tag_id'], $through->getOuterKeys());
		self::assertSame($before, $restored->toArray());
	}

	public function testCustomOwnedRelationRoundTripsItsNestedChildWithoutRegistrySpecialCases(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('group_id', 'int')->end()
			->end();
		$definitions->collection('groups')
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();

		$relation = $definitions->getCollection('users')
			?->relation('groups', CustomMutableOwnedRelation::class)
			->collection('groups')
			->innerKey('group_id')
			->outerKey('id');

		self::assertInstanceOf(CustomMutableOwnedRelation::class, $relation);
		$relation->options()->strategy('prefetch')->flags(['visible' => true])->end();
		$relation->extend(MutableUiDefinitionPlugin::class)
			->display(CustomMutableDisplay::class)->type('relation')->end()
			->interface(MutableTextareaInterface::class)->limit(3)->end();

		$exported = $definitions->build()->toArray();
		$restored = Registry::fromArray($exported);
		$before = $restored->toArray();
		$restoredRelation = $restored->getCollection('users')?->getRelation('groups');

		self::assertInstanceOf(CustomOwnedRelation::class, $restoredRelation);
		self::assertTrue($restoredRelation->hasOptions());
		self::assertInstanceOf(CustomRelationOptions::class, $restoredRelation->getOptions());
		self::assertSame('prefetch', $restoredRelation->getOptions()->getStrategy());
		self::assertSame(['visible' => true], $restoredRelation->getOptions()->getFlags());
		self::assertSame($before, $restored->toArray());
	}

	public function testCollectionMapsAndManyToManyThroughAreEncapsulatedBehindGetters(): void
	{
		foreach ([
			[Collection::class, 'fields'],
			[Collection::class, 'relations'],
			[M2MRelation::class, 'through'],
		] as [$class, $property]) {
			$reflection = new ReflectionProperty($class, $property);
			self::assertTrue($reflection->isProtected());
			self::assertFalse($reflection->isPublic());
		}

		$definitions = new Definitions();
		$definitions->collection('article')->primaryKey('id')->field('id', 'int')->end()->end();
		$definitions->collection('tag')->primaryKey('id')->field('id', 'int')->end()->end();
		$definitions->collection('article_tag')
			->field('article_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();

		$relation = $definitions->getCollection('article')
			?->relation('tags', MutableM2MRelation::class)
			->collection('tag');

		self::assertInstanceOf(MutableM2MRelation::class, $relation);
		self::assertFalse($relation->hasThrough());

		$relation->through('article_tag')
			->innerKey('article_id')
			->outerKey('tag_id')
			->end();

		self::assertTrue($relation->hasThrough());
		self::assertSame('article_tag', $relation->getThrough()->getCollectionName());
	}
}
