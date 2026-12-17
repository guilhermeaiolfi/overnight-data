<?php

declare(strict_types=1);

namespace Tests\ON\Data\Mapper;

use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\MappingOptions;
use ON\Data\Mapper\MappingRuntime;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Mapper\Resolver\DefinitionNodeResolver;
use PHPUnit\Framework\TestCase;
use stdClass;

final class DefinitionNodeResolverTest extends TestCase
{
	public function testReturnsNullWhenMappingHasNoArguments(): void
	{
		$resolver = new DefinitionNodeResolver();
		$node = $this->node('id', '42');

		self::assertNull($resolver->resolve($node, $this->runtimeFor($node)));
	}

	public function testReturnsNullWhenArgumentsDoNotContainDefinition(): void
	{
		$resolver = new DefinitionNodeResolver();
		$node = $this->node('id', '42', [new stdClass(), ['id' => '42'], 'users']);

		self::assertNull($resolver->resolve($node, $this->runtimeFor($node)));
	}

	public function testDiscoversOneDirectDefinitionArgumentInAnyPosition(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->field('id', 'int')->nullable(true);
		$registry = $definitions->build();
		$definition = $registry->getCollection('users');
		$field = $definition->getField('id');
		$resolver = new DefinitionNodeResolver();
		$node = $this->node('id', '42', [new stdClass(), $definition]);

		$resolved = $resolver->resolve($node, $this->runtimeFor($node));

		self::assertInstanceOf(LeafNodeResolution::class, $resolved);
		self::assertSame('id', $resolved->getName());
		self::assertSame('int', $resolved->getType());
		self::assertTrue($resolved->isNullable());
		self::assertSame('id', $field->getName());
	}

	public function testMissingFieldReturnsNull(): void
	{
		$definition = $this->collectionDefinition();
		$resolver = new DefinitionNodeResolver();
		$node = $this->node('missing', '42', [$definition]);

		self::assertNull($resolver->resolve($node, $this->runtimeFor($node)));
	}

	public function testIntegerFieldNamesDoNotResolveAgainstDefinitions(): void
	{
		$definition = $this->collectionDefinition();
		$resolver = new DefinitionNodeResolver();
		$node = $this->node(0, '42', [$definition]);

		self::assertNull($resolver->resolve($node, $this->runtimeFor($node)));
	}

	public function testExtraMapperContextIsNotRequiredAndValueTypeDoesNotMatter(): void
	{
		$definition = $this->collectionDefinition();
		$resolver = new DefinitionNodeResolver();
		$node = $this->node('active', ['unexpected' => 'shape'], [$definition]);

		$field = $resolver->resolve($node, $this->runtimeFor($node));

		self::assertSame('bool', $field?->getType());
	}

	public function testMultipleDefinitionsFailClearlyAndIncludeNames(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$posts = $definitions->collection('posts');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$resolver = new DefinitionNodeResolver();
		$node = $this->node('id', '42', [$users, new stdClass(), $posts]);

		$this->expectException(MappingException::class);
		$this->expectExceptionMessage('ambiguous');
		$this->expectExceptionMessage('"users"');
		$this->expectExceptionMessage('"posts"');

		$resolver->resolve($node, $this->runtimeFor($node));
	}

	public function testAmbiguityIsEvaluatedFromCurrentArgumentsOnEachResolve(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$resolver = new DefinitionNodeResolver();

		try {
			$resolver->resolve(
				$this->node('id', '42', [$users, $posts]),
				$this->runtimeFor($this->node('id', '42', [$users, $posts])),
			);
			self::fail('Expected ambiguity exception.');
		} catch (MappingException $exception) {
			self::assertStringContainsString('ambiguous', $exception->getMessage());
		}

		$resolved = $resolver->resolve(
			$this->node('id', '42', [$users]),
			$this->runtimeFor($this->node('id', '42', [$users])),
		);

		self::assertInstanceOf(LeafNodeResolution::class, $resolved);
		self::assertSame('int', $resolved->getType());
	}

	private function node(string|int $name, mixed $value, array $arguments = []): MappingNode
	{
		return MappingNode::root(
			[],
			[],
			$this->options()->withArguments($arguments),
		)->createChildNode(
			name: $name,
			value: $value,
		);
	}

	private function options(): MappingOptions
	{
		return new MappingOptions($this->gateway());
	}

	private function gateway(): ConversionGateway
	{
		return ConversionGateway::createDefault();
	}

	private function collectionDefinition(): DefinitionInterface
	{
		$definitions = new Definitions();
		$definition = $definitions->collection('users');
		$definition->field('id', 'int');
		$definition->field('active', 'bool');
		$registry = $definitions->build();
		$definition = $registry->getCollection('users');

		return $definition;
	}

	private function runtimeFor(MappingNode $node): MappingRuntime
	{
		return new MappingRuntime(
			mapperManager: $node->getOptions()->getGateway()->getMapperManager(),
		);
	}
}
