<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Interface\TextareaInterface;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\M2MThrough;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;
use Tests\ON\Data\Fixture\CustomDisplay;
use Tests\ON\Data\Fixture\CustomInterface;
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

	public function testDisplayAndInterfaceCreationStoreCompleteDefinitionsImmediately(): void
	{
		$field = (new Definitions())->collection('posts')->field('title', 'string');

		$field->extend(UiDefinitionPlugin::class)
			->display(CustomDisplay::class)->type('badge')->color('green')->end()
			->interface(CustomInterface::class)->limit(80)->end();

		$exported = $field->exportDefinition();
		$ui = $exported['plugins'][UiDefinitionPlugin::class] ?? null;
		self::assertIsArray($ui);
		self::assertSame(
			[
				'class' => CustomDisplay::class,
				'values' => [
					'type' => 'badge',
					'color' => 'green',
				],
			],
			$ui['children']['display'] ?? null,
		);
		self::assertSame(
			[
				'class' => CustomInterface::class,
				'values' => [
					'limit' => 80,
				],
			],
			$ui['children']['interface'] ?? null,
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
					'values' => [
						'table' => 'users',
					],
					'fields' => [
						'id' => [
							'values' => ['type' => 'int'],
						],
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
							'values' => ['type' => 'string'],
							'plugins' => [
								UiDefinitionPlugin::class => [
									'class' => UiDefinitionPlugin::class,
									'children' => [
										'display' => ['class' => stdClass::class],
										'interface' => ['class' => stdClass::class],
									],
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

		$relation = $definitions->collection('article')
			->relation('tags', M2MRelation::class)
			->collection('tag')
			->innerKey('id')
			->outerKey('id')
			->through('article_tag')
				->innerKey('article_id')
				->outerKey('tag_id')
				->end();

		self::assertInstanceOf(M2MRelation::class, $relation);

		$registry = $definitions->build();
		$restored = Registry::fromArray($registry->toArray());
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

		$relation = $definitions->collection('users')
			->relation('groups', CustomOwnedRelation::class)
			->collection('groups')
			->innerKey('group_id')
			->outerKey('id');

		self::assertInstanceOf(CustomOwnedRelation::class, $relation);
		$relation->options()->strategy('prefetch')->flags(['visible' => true])->end();
		$relation->extend(UiDefinitionPlugin::class)
			->display(CustomDisplay::class)->type('relation')->end()
			->interface(TextareaInterface::class)->limit(3)->end();

		$registry = $definitions->build();
		$restored = Registry::fromArray($registry->toArray());
		$before = $restored->toArray();
		$restoredRelation = $restored->getCollection('users')?->getRelation('groups');

		self::assertInstanceOf(CustomOwnedRelation::class, $restoredRelation);
		self::assertInstanceOf(CustomRelationOptions::class, $restoredRelation->getOptions());
		self::assertSame('prefetch', $restoredRelation->getOptions()->getStrategy());
		self::assertSame(['visible' => true], $restoredRelation->getOptions()->getFlags());
		self::assertSame($before, $restored->toArray());
	}

	public function testCollectionMapsAreEncapsulatedBehindGetters(): void
	{
		foreach ([
			[Collection::class, 'fields'],
			[Collection::class, 'relations'],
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

		$relation = $definitions->collection('article')
			->relation('tags', M2MRelation::class)
			->collection('tag')
			->innerKey('id')
			->outerKey('id');

		self::assertInstanceOf(M2MRelation::class, $relation);
		self::assertFalse($relation->hasThrough());

		$relation->through('article_tag')
			->innerKey('article_id')
			->outerKey('tag_id')
			->end();

		self::assertTrue($relation->hasThrough());
		self::assertSame('article_tag', $relation->getThrough()->getCollectionName());
	}
}
