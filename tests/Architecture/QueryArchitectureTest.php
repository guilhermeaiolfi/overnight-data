<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use Closure;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Query\Relation\FetchColumns;
use ON\Data\Query\Relation\FetchMapping;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadBranch;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\RelationLoadBranch;
use ON\Data\Query\Relation\RootLoadBranch;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;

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

	public function testLoadDoesNotLeakRuntimeBranchPlumbing(): void
	{
		self::assertFalse(class_exists('ON\\Data\\Query\\Relation\\LoadParent'));

		$forbiddenMethods = [
			'prepare', 'iterateBatches', 'batches', 'consumeRows', 'finish', 'correlate',
			'releaseRows', 'clearInput', 'releaseSelections', 'setRepresentationSchema',
			'getRepresentationSchema', 'setFetchMapping', 'getFetchMapping', 'place',
			'ingest', 'mergeProjection', 'readProjection', 'setExtras',
			'getDeferredProjection', 'getMembers', 'getCoverage', 'getSliceCoverage', 'observeSlices',
			'hasOwnInput', 'hasSuppliedRows', 'getChildren', 'getChild',
			'findRecordsByKey', 'getStore', 'getParent', 'isJoinedAttachment',
		];
		$internalTypes = [
			LoadBranch::class,
			RelationLoadBranch::class,
			RootLoadBranch::class,
			LoadRuntime::class,
			FetchMapping::class,
			FetchColumns::class,
			RecordStore::class,
			RepresentationSchema::class,
		];
		$bareNounReaders = [
			'selectionOptions', 'keys', 'references', 'label', 'members', 'coverage', 'sliceCoverage',
		];

		$reflection = new ReflectionClass(Load::class);
		self::assertFalse($reflection->isSubclassOf(LoadBranch::class), 'Load must not extend LoadBranch.');
		self::assertSame([], $reflection->getProperties(ReflectionProperty::IS_PUBLIC), 'Load must not declare public properties.');

		$clone = $reflection->getMethod('__clone');
		self::assertSame('never', $clone->getReturnType()?->getName());

		foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
			$name = $method->getName();
			self::assertNotContains($name, $forbiddenMethods, "Load::{$name}() leaks runtime branch plumbing.");
			self::assertNotContains($name, $bareNounReaders, "Load::{$name}() must use get* naming.");
			if ($name === '__construct') {
				continue;
			}
			self::assertStringNotContainsString('@internal', (string) $method->getDocComment(), "Load::{$name}() must not be @internal.");
			foreach ($method->getParameters() as $parameter) {
				$this->assertNoInternalType($parameter->getType(), $internalTypes, "Load::{$name}(\${$parameter->getName()})");
			}
			$this->assertNoInternalType($method->getReturnType(), $internalTypes, "Load::{$name}() return type");
		}
	}

	/**
	 * @param list<class-string> $internalTypes
	 */
	private function assertNoInternalType(?ReflectionType $type, array $internalTypes, string $context): void
	{
		if ($type === null) {
			return;
		}
		if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
			foreach ($type->getTypes() as $member) {
				$this->assertNoInternalType($member, $internalTypes, $context);
			}

			return;
		}
		if ($type instanceof ReflectionNamedType && ! $type->isBuiltin()) {
			self::assertNotContains($type->getName(), $internalTypes, "{$context} must not expose internal type {$type->getName()}.");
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
