<?php

declare(strict_types=1);

namespace Tests\ON\Data\Operation;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\UnbuiltDefinitionException;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use PHPUnit\Framework\TestCase;

final class OperationContextTest extends TestCase
{
	public function testConstructsWithOperationOrStandalonePermission(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end();
		$posts = $definitions->build()->getCollection('posts');
		self::assertNotNull($posts);

		$context = new OperationContext($posts, Action::Update, user: 'u1', key: $posts->getKey(1), data: ['title' => 'Hi']);
		self::assertSame(Action::Update, $context->operation);
		self::assertSame(Action::Update, $context->permission);
		self::assertSame('u1', $context->user);
		self::assertSame(['title' => 'Hi'], $context->data);
		self::assertSame([], $context->recordParents);

		$custom = new OperationContext($posts, Action::Update, permission: OperationTestPermission::Publish);
		self::assertSame(Action::Update, $custom->operation);
		self::assertSame(OperationTestPermission::Publish, $custom->permission);

		$standalone = OperationContext::permission($posts, OperationTestPermission::Publish, user: 7);
		self::assertNull($standalone->operation);
		self::assertSame(OperationTestPermission::Publish, $standalone->permission);
		self::assertSame(7, $standalone->user);
	}

	public function testRequiresOperationOrPermission(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$posts = $definitions->build()->getCollection('posts');
		self::assertNotNull($posts);

		$this->expectException(InvalidArgumentException::class);
		new OperationContext($posts);
	}

	public function testRejectsUnbuiltAuthoringCollection(): void
	{
		$definitions = new Definitions();
		$unbuilt = $definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end();

		$this->expectException(UnbuiltDefinitionException::class);
		new OperationContext($unbuilt, Action::List);
	}
}

enum OperationTestPermission
{
	case Publish;
}
