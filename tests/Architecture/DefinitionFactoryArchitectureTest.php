<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use ArrayAccess;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\MutableCollection;
use ON\Data\Definition\Display\MutableRawDisplay;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Field\MutableField;
use ON\Data\Definition\Interface\AbstractInterface;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Metadata\MetadataMap;
use ON\Data\Definition\Plugin\CycleCollectionPlugin;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\Definition\Plugin\MutableCycleCollectionPlugin;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\M2MThrough;
use ON\Data\Definition\Relation\MutableM2MThrough;
use ON\Data\Support\DefinitionNode;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use SplFileInfo;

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
			MutableCollection::class,
			Field::class,
			MutableField::class,
			AbstractRelation::class,
			RawDisplay::class,
			MutableRawDisplay::class,
			AbstractInterface::class,
			M2MThrough::class,
			MutableM2MThrough::class,
			UiDefinitionPlugin::class,
			MutableUiDefinitionPlugin::class,
			CycleCollectionPlugin::class,
			MutableCycleCollectionPlugin::class,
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
		$reflection = new ReflectionProperty(Registry::class, 'collections');

		self::assertFalse($reflection->isPublic());
	}

	public function testDefinitionLayerNoLongerDependsOnDotOrArrayAccessBags(): void
	{
		self::assertFalse(class_exists('ON\\Data\\Support\\Dot'));

		foreach ([Registry::class, DefinitionNode::class, MetadataMap::class] as $class) {
			$reflection = new ReflectionClass($class);
			self::assertFalse($reflection->implementsInterface(ArrayAccess::class), $class . ' should not implement ArrayAccess.');
			self::assertFalse($reflection->hasMethod('setReference'), $class . ' should not expose setReference().');
		}

		$nodeReflection = new ReflectionClass(DefinitionNode::class);
		foreach (['createDefinition', 'fromDefinition', 'definitionDefaults', 'get', 'set', 'has', 'delete', 'all'] as $legacyMethod) {
			self::assertFalse($nodeReflection->hasMethod($legacyMethod), sprintf('DefinitionNode should not expose %s().', $legacyMethod));
		}

		foreach ([
			Registry::class,
			Collection::class,
			Field::class,
			AbstractRelation::class,
			M2MThrough::class,
			DefinitionPlugin::class,
			RawDisplay::class,
			AbstractInterface::class,
		] as $class) {
			$reflection = new ReflectionClass($class);
			foreach (['items', 'config', 'data'] as $bagProperty) {
				self::assertFalse(
					$reflection->hasProperty($bagProperty),
					sprintf('%s should not hold a generic "$%s" config bag.', $class, $bagProperty),
				);
			}
		}
	}

	public function testDefinitionAndSupportSourcesContainNoPhpReferenceBindings(): void
	{
		$root = dirname(__DIR__, 2);
		$directories = [$root . '/src/Definition', $root . '/src/Support'];

		foreach ($directories as $directory) {
			$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
			foreach ($iterator as $file) {
				/** @var SplFileInfo $file */
				if (! $file->isFile() || $file->getExtension() !== 'php') {
					continue;
				}

				$contents = file_get_contents($file->getPathname());
				self::assertNotFalse($contents);
				self::assertDoesNotMatchRegularExpression(
					'/(?:array\s+&\$|=\s*&\$)/',
					$contents,
					sprintf('PHP reference binding found in %s.', $file->getPathname()),
				);
			}
		}
	}
}
