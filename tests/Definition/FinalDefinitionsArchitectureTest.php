<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Interface\TextareaInterface;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\M2MThrough;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomDisplay;
use Tests\ON\Data\Fixture\CustomInterface;
use Tests\ON\Data\Fixture\CustomOwnedRelation;
use Tests\ON\Data\Fixture\CustomRelationOptions;

final class FinalDefinitionsArchitectureTest extends TestCase
{
	public function testFieldMapRejectsNonArrayBackedImplementations(): void
	{
		self::assertFalse(method_exists((new Registry())->collection('posts')->fields, 'set'));
	}

	public function testRelationMapRejectsNonArrayBackedImplementations(): void
	{
		self::assertFalse(method_exists((new Registry())->collection('posts')->relations, 'set'));
	}

	public function testDisplayAndInterfaceCreationStoreCompleteDefinitionsImmediately(): void
	{
		$field = (new Registry())->collection('posts')->field('title', 'string');

		$field->extend(UiDefinitionPlugin::class)
			->display(CustomDisplay::class)->type('badge')->color('green')->end()
			->interface(CustomInterface::class)->limit(80)->end();

		$ui = $field->all()['extend'][UiDefinitionPlugin::class];
		self::assertIsArray($ui);
		self::assertSame(
			CustomDisplay::createDefinition([
				'type' => 'badge',
				'color' => 'green',
			]),
			$ui['display'],
		);
		self::assertSame(
			CustomInterface::createDefinition([
				'limit' => 80,
			]),
			$ui['interface'],
		);
	}

	public function testStrictRestorationDefersInvalidNestedClassFailuresUntilAccess(): void
	{
		$registry = new Registry([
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
		$registry = new Registry();
		$registry->collection('article')
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();
		$registry->collection('tag')
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();
		$registry->collection('article_tag')
			->field('article_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();

		$relation = $registry->getCollection('article')
			?->relation('tags', M2MRelation::class)
			->collection('tag')
			->innerKey('id')
			->outerKey('id')
			->through('article_tag')
				->innerKey('article_id')
				->outerKey('tag_id')
				->end();

		self::assertInstanceOf(M2MRelation::class, $relation);

		$all = $registry->all();
		$restored = new Registry($all);
		$before = $restored->all();
		$restoredRelation = $restored->getCollection('article')?->getRelation('tags');

		self::assertInstanceOf(M2MRelation::class, $restoredRelation);
		self::assertInstanceOf(M2MThrough::class, $restoredRelation->through);
		self::assertSame('article_tag', $restoredRelation->through->getCollectionName());
		self::assertSame(['article_id'], $restoredRelation->through->getInnerKeys());
		self::assertSame(['tag_id'], $restoredRelation->through->getOuterKeys());
		self::assertSame($before, $restored->all());
	}

	public function testComputedThroughCollectionFollowsTheRestoredRelation(): void
	{
		$registry = new Registry();
		$articles = $registry->collection('articles')->primaryKey('id')->field('id', 'int')->end();
		$tags = $registry->collection('tags')->primaryKey('id')->field('id', 'string')->end();
		$articles->relation('tags', M2MRelation::class)->collection('tags')->innerKey('id')->outerKey('id')
			->through('article_tag')->innerKey('article_id')->outerKey('tag_id');
		$tags->relation('articles', M2MRelation::class)->collection('articles')->innerKey('id')->outerKey('id')
			->through('article_tag')->innerKey('tag_id')->outerKey('article_id');

		$pivot = $registry->getCollection('article_tag');
		self::assertInstanceOf(Collection::class, $pivot);
		self::assertSame(['article_id', 'tag_id'], $pivot->getPrimaryKey());
		self::assertSame('string', $pivot->getField('tag_id')?->getType());

		$cached = $registry->all();
		self::assertArrayNotHasKey('article_tag', $cached['collections']);
		$restored = new Registry($cached);
		self::assertSame($cached, $restored->all());
		$restoredPivot = $restored->getCollection('article_tag');
		self::assertInstanceOf(Collection::class, $restoredPivot);
		$relation = $restored->getCollection('articles')?->getRelation('tags');
		$inverse = $restored->getCollection('tags')?->getRelation('articles');
		self::assertInstanceOf(M2MRelation::class, $relation);
		self::assertInstanceOf(M2MRelation::class, $inverse);
		self::assertSame($restoredPivot, $relation->getThrough()->getCollection());
		self::assertSame($restoredPivot, $inverse->getThrough()->getCollection());

		$relation->getThrough()->outerKey('label_id');

		try {
			$restored->getCollection('article_tag');
			self::fail('Expected mismatched pivot definitions to fail.');
		} catch (DefinitionNameConflictException $exception) {
			self::assertStringContainsString('article_tag', $exception->getMessage());
		}
		$inverse->getThrough()->innerKey('label_id');
		self::assertSame(['article_id', 'label_id'], $restoredPivot->getPrimaryKey());
		self::assertNull($restoredPivot->getField('tag_id'));
		self::assertSame($restoredPivot, $restored->getCollection('article_tag'));

		$field = $restoredPivot->getFields()->get('label_id');
		$restored->getCollection('tags')?->getField('id')?->type('uuid');
		self::assertSame($field, $restoredPivot->getField('label_id'));
		self::assertSame('uuid', $field->getType());
		self::assertTrue($restoredPivot->has('fields.label_id'));
		self::assertSame(['article_id', 'label_id'], $restoredPivot->all()['primaryKey']);
		self::assertSame($restoredPivot->all(), $restoredPivot->jsonSerialize());
		self::assertSame($restoredPivot->all(), iterator_to_array($restoredPivot));
		self::assertSame($restoredPivot->getPrimaryKey(), $restoredPivot['primaryKey']);

		$relation->through('article_label');
		$inverse->through('article_label');
		self::assertFalse($restored->hasCollection('article_tag'));
		self::assertSame(['articles', 'tags', 'article_label'], array_keys($restored->getCollections()));

		$explicit = $restored->collection('article_label')->primaryKey('pivot_id');
		self::assertSame($explicit, $relation->getThrough()->getCollection());
		self::assertSame(['pivot_id'], $explicit->getPrimaryKey());
	}

	public function testComputedThroughCollectionKeepsNumericFieldNames(): void
	{
		$registry = new Registry();
		$articles = $registry->collection('articles')->primaryKey('id')->field('id', 'int')->end();
		$registry->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$articles->relation('tags', M2MRelation::class)->collection('tags')->innerKey('id')->outerKey('id')
			->through('article_tag')->innerKey('0')->outerKey('1');

		$pivot = $registry->getCollection('article_tag');
		self::assertSame(['0', '1'], $pivot?->getPrimaryKey());
		self::assertSame('int', $pivot->getField('0')?->getType());
		self::assertSame('int', $pivot->getField('1')?->getType());
	}

	public function testMissingCollectionLookupLeavesUnrelatedRestoredDefinitionsUntouched(): void
	{
		$data = ['collections' => ['article' => ['class' => Collection::class]], 'views' => []];
		$registry = new Registry($data);

		self::assertNull($registry->getCollection('missing'));
		self::assertSame($data, $registry->all());
	}

	public function testCustomOwnedRelationRoundTripsItsNestedChildWithoutRegistrySpecialCases(): void
	{
		$registry = new Registry();
		$registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('group_id', 'int')->end()
			->end();
		$registry->collection('groups')
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();

		$relation = $registry->getCollection('users')
			?->relation('groups', CustomOwnedRelation::class)
			->collection('groups')
			->innerKey('group_id')
			->outerKey('id');

		self::assertInstanceOf(CustomOwnedRelation::class, $relation);
		$relation->options()->strategy('prefetch')->flags(['visible' => true])->end();
		$relation->extend(UiDefinitionPlugin::class)
			->display(CustomDisplay::class)->type('relation')->end()
			->interface(TextareaInterface::class)->limit(3)->end();

		$all = $registry->all();
		$restored = new Registry($all);
		$before = $restored->all();
		$restoredRelation = $restored->getCollection('users')?->getRelation('groups');

		self::assertInstanceOf(CustomOwnedRelation::class, $restoredRelation);
		self::assertInstanceOf(CustomRelationOptions::class, $restoredRelation->options());
		self::assertSame('prefetch', $restoredRelation->options()->getStrategy());
		self::assertSame(['visible' => true], $restoredRelation->options()->getFlags());
		self::assertSame($before, $restored->all());
	}
}
