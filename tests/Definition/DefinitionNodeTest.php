<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use LogicException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\PlainDataAsserts;

final class DefinitionNodeTest extends TestCase
{
	use PlainDataAsserts;

	public function testNodeStoresSparsePlainDataValuesWithoutDefaultsBoilerplate(): void
	{
		$definitions = new Definitions();
		$collection = $definitions->collection('users', TestCollectionNode::class);
		$node = $collection->childNode();

		self::assertSame(
			[
				'class' => TestDefaultDefinitionNode::class,
			],
			$node->exportDefinition(),
		);

		$node->configure(['tenant_id', 'id'], 'Users');

		$exported = $node->exportDefinition();
		self::assertPlainData($exported);
		self::assertSame(
			[
				'class' => TestDefaultDefinitionNode::class,
				'values' => [
					'primaryKey' => ['tenant_id', 'id'],
					'label' => 'Users',
				],
			],
			$exported,
		);
	}

	public function testObjectOwnedNodeRoundTripsThroughBuildAndExport(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users', TestCollectionNode::class);
		$collection = $definitions->getCollection('users');

		self::assertInstanceOf(TestCollectionNode::class, $collection);
		self::assertSame('users', $collection->getName());

		$collection->table('app_users');

		$authored = $definitions->toArray();
		self::assertSame('app_users', $authored['collections']['users']['values']['table']);
		self::assertPlainData($authored);

		$registry = $definitions->build();
		$exported = $registry->toArray();
		self::assertSame('app_users', $exported['collections']['users']['values']['table']);
		self::assertPlainData($exported);

		$restored = Registry::fromArray($exported);
		$restoredUsers = $restored->getCollection('users');
		self::assertInstanceOf(TestCollectionNode::class, $restoredUsers);
		self::assertSame('app_users', $restoredUsers->getTable());
	}

	public function testDefinitionNodesCannotBeCloned(): void
	{
		$node = (new Definitions())->collection('users', TestCollectionNode::class);

		$this->expectException(LogicException::class);
		clone $node;
	}
}

final class TestDefaultDefinitionNode extends DefinitionNode
{
	/**
	 * @param list<string> $primaryKey
	 */
	public function configure(array $primaryKey, string $label): self
	{
		return $this->setMany([
			'primaryKey' => $primaryKey,
			'label' => $label,
		]);
	}
}

final class TestCollectionNode extends Collection
{
	public function childNode(): TestDefaultDefinitionNode
	{
		return $this->child(
			'custom',
			TestDefaultDefinitionNode::class,
			TestDefaultDefinitionNode::class,
			'custom node',
		);
	}
}
