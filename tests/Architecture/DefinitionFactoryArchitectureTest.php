<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Plugin\CyclePlugin;
use ON\Data\Definition\Plugin\UiPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\M2MThrough;
use ON\Data\Definition\Widget\AbstractWidget;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class DefinitionFactoryArchitectureTest extends TestCase
{
	public function testRawHydrationConstructorParametersAreAbsentFromPublicConstructors(): void
	{
		$classes = [
			Collection::class,
			Field::class,
			AbstractRelation::class,
			RawDisplay::class,
			AbstractWidget::class,
			M2MThrough::class,
			UiPlugin::class,
			CyclePlugin::class,
		];

		foreach ($classes as $class) {
			$constructor = new ReflectionMethod($class, '__construct');
			self::assertFalse($constructor->isPublic(), $class . ' still exposes a public constructor.');
		}
	}

	public function testRegistryDoesNotExposeRuntimeCollectionCacheAsPublicProperty(): void
	{
		foreach ([Registry::class, Definitions::class] as $rootClass) {
			foreach (['collections', 'rawCollections'] as $property) {
				self::assertNotContains($property, array_keys(get_class_vars($rootClass)));
			}
		}
	}
}
