<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Interface\AbstractInterface;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Plugin\CycleCollectionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\M2MThrough;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

final class DefinitionFactoryArchitectureTest extends TestCase
{
	public function testCollectionNoLongerExposesPublicBindDefinitionArrayMethod(): void
	{
		self::assertFalse(method_exists(Collection::class, 'bindDefinitionArray'));
	}

	public function testRawHydrationConstructorParametersAreAbsentFromPublicConstructors(): void
	{
		$classes = [
			Collection::class,
			Field::class,
			AbstractRelation::class,
			RawDisplay::class,
			AbstractInterface::class,
			M2MThrough::class,
			UiDefinitionPlugin::class,
			CycleCollectionPlugin::class,
		];

		foreach ($classes as $class) {
			$constructor = new ReflectionMethod($class, '__construct');
			self::assertFalse($constructor->isPublic(), $class . ' still exposes a public constructor.');
		}
	}

	public function testDefinitionFactoryIsMarkedInternal(): void
	{
		$reflection = new ReflectionClass(DefinitionFactory::class);
		$docComment = $reflection->getDocComment();

		self::assertIsString($docComment);
		self::assertStringContainsString('@internal', $docComment);
	}

	public function testRegistryDoesNotExposeRuntimeCollectionCacheAsPublicProperty(): void
	{
		foreach ([Registry::class, Definitions::class] as $rootClass) {
			foreach (['collections', 'rawCollections'] as $property) {
				$reflection = new ReflectionProperty($rootClass, $property);

				self::assertFalse($reflection->isPublic());
			}
		}
	}
}
