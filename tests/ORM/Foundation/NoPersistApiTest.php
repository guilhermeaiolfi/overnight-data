<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Foundation;

use ON\Data\ORM\Persistence\Session;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class NoPersistApiTest extends TestCase
{
	public function testDeletionRemainsExplicitAndSeparateFromCreateAndUpdate(): void
	{
		$reflection = new ReflectionClass(Session::class);
		foreach (['create', 'update', 'delete', 'flush'] as $operation) {
			self::assertTrue($reflection->getMethod($operation)->isPublic());
		}
		self::assertFalse($reflection->hasMethod('persist'));
	}
}
