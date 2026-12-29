<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use Closure;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadBranch;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\LoadParent;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

final class QueryArchitectureTest extends TestCase
{
	public function testCollectionKeepsTypedBuiltInRelationConvenienceApiAndRuntimeInterfaceIsReadOnly(): void
	{
		self::assertSame(HasManyRelation::class, $this->methodReturnType(Collection::class, 'hasMany'));
		self::assertSame(HasOneRelation::class, $this->methodReturnType(Collection::class, 'hasOne'));
		self::assertSame(BelongsToRelation::class, $this->methodReturnType(Collection::class, 'belongsTo'));

		self::assertFalse(method_exists(CollectionInterface::class, 'hasMany'));
		self::assertFalse(method_exists(CollectionInterface::class, 'hasOne'));
		self::assertFalse(method_exists(CollectionInterface::class, 'belongsTo'));
	}

	public function testLoaderInterfaceOnlyRequiresFetchAndLoad(): void
	{
		$methods = array_map(
			static fn (ReflectionMethod $method): string => $method->getName(),
			(new ReflectionClass(LoaderInterface::class))->getMethods(),
		);
		sort($methods);

		self::assertSame(['fetch', 'load'], $methods);
	}

	public function testLoaderLoadReceivesLoad(): void
	{
		$reflection = new ReflectionMethod(LoaderInterface::class, 'load');
		$parameters = $reflection->getParameters();

		self::assertCount(1, $parameters);
		self::assertSame(Load::class, $parameters[0]->getType()?->getName());
		self::assertSame(Closure::class, $this->methodReturnType(LoaderInterface::class, 'fetch'));
	}

	public function testLoadAndLoadParentDoNotLeakRuntimeBranchPlumbing(): void
	{
		$forbiddenMethods = [
			'prepare', 'iterateBatches', 'batches', 'consumeRows', 'finish', 'correlate',
			'releaseRows', 'clearInput', 'releaseSelections', 'setRepresentationSchema',
			'getRepresentationSchema', 'setFetchMapping', 'getFetchMapping', 'place',
			'ingest', 'mergeProjection', 'readProjection', 'setExtras',
			'getDeferredProjection', 'getMembers', 'getCoverage', 'getSliceCoverage',
			'hasOwnInput', 'hasSuppliedRows', 'getChildren', 'getChild',
			'findRecordsByKey', 'getStore',
		];
		$bareNounReaders = [
			'selectionOptions', 'keys', 'references', 'label', 'members', 'coverage', 'sliceCoverage',
		];

		foreach ([Load::class, LoadParent::class] as $contract) {
			$reflection = new ReflectionClass($contract);
			self::assertFalse($reflection->isSubclassOf(LoadBranch::class), "{$contract} must not extend LoadBranch.");
			self::assertSame([], $reflection->getProperties(ReflectionProperty::IS_PUBLIC), "{$contract} must not declare public properties.");

			foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
				$name = $method->getName();
				self::assertNotContains($name, $forbiddenMethods, "{$contract}::{$name}() leaks runtime branch plumbing.");
				self::assertNotContains($name, $bareNounReaders, "{$contract}::{$name}() must use get* naming.");
				if ($name !== '__construct') {
					self::assertStringNotContainsString('@internal', (string) $method->getDocComment(), "{$contract}::{$name}() must not be @internal.");
				}
			}
		}
	}

	private function methodReturnType(string $class, string $method): string
	{
		$reflection = new ReflectionMethod($class, $method);
		$type = $reflection->getReturnType();

		self::assertNotNull($type, sprintf('%s::%s() should declare a return type.', $class, $method));

		return $type->getName();
	}
}
