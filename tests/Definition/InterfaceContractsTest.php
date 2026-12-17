<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Sort\Sort;
use function ON\Data\Query\x;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\ValuePlugin;

final class InterfaceContractsTest extends TestCase
{
	public function testDefinitionFieldAndRelationInterfacesExposeMetadataAndPlugins(): void
	{
		$definitions = new Definitions();
		$authoredUsers = $definitions->collection('users')
			->primaryKey('id')
			->extend(ValuePlugin::class, 'person');
		$authoredUsers
			->field('id', 'int')->end()
			->field('name', 'string')->metadata('ui::hint', 'Full name')->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->metadata('graphql::resolver', 'postsByUser')->end()
			->end();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->end();

		$registry = $definitions->build();
		$collection = $registry->getCollection('users');
		self::assertNotNull($collection);

		$field = $collection->getField('name');
		self::assertNotNull($field);
		$relation = $collection->getRelation('posts');
		self::assertNotNull($relation);

		$this->assertDefinitionPluginContract($collection);
		$this->assertFieldMetadataContract($field);
		$this->assertRelationMetadataContract($relation);
		$this->assertVariadicMapArgsContract($collection, ['id' => '1', 'name' => 'Ada']);
		$this->assertValueExpressionContract(x()->count(x()->literal(1)));
	}

	private function assertDefinitionPluginContract(DefinitionInterface $definition): void
	{
		self::assertTrue($definition->hasPlugin(ValuePlugin::class));
		$plugin = $definition->getPlugin(ValuePlugin::class);
		self::assertInstanceOf(ValuePlugin::class, $plugin);
		self::assertSame('person', $plugin->getValue());
	}

	private function assertFieldMetadataContract(FieldInterface $field): void
	{
		self::assertTrue($field->hasMetadata('ui::hint'));
		self::assertSame('Full name', $field->getMetadata('ui::hint'));
	}

	private function assertRelationMetadataContract(RelationInterface $relation): void
	{
		self::assertTrue($relation->hasMetadata('graphql::resolver'));
		self::assertSame('postsByUser', $relation->getMetadata('graphql::resolver'));
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private function assertVariadicMapArgsContract(CollectionInterface $collection, array $row): void
	{
		$mapped = map($row)->args($collection)->from(WireRepresentation::class)->to([]);
		self::assertSame(['id' => 1, 'name' => 'Ada'], $mapped);
	}

	private function assertValueExpressionContract(ValueExpressionInterface $expression): void
	{
		self::assertInstanceOf(AliasedExpression::class, $expression->as('total'));
		self::assertInstanceOf(Sort::class, $expression->asc());
		self::assertInstanceOf(Sort::class, $expression->desc());
	}
}
