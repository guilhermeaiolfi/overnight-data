<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use PHPUnit\Framework\TestCase;

final class RegistryArchitectureTest extends TestCase
{
	public function testRegistryRemainsOrmAgnostic(): void
	{
		$contents = file_get_contents(dirname(__DIR__, 2) . '/src/Definition/Registry.php');
		self::assertNotFalse($contents);

		foreach ([
			'ON\\Data\\ORM',
			'RecordState',
			'UnitOfWork',
			'IdentityMap',
			'LazyLoading',
			'RepresentationState',
		] as $forbidden) {
			self::assertStringNotContainsString($forbidden, $contents, $forbidden);
		}
	}
}
