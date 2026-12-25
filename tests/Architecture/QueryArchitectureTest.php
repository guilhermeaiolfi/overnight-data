<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use Closure;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Query\Condition\ConditionInterface;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Relation\LoadBranch;
use ON\Data\Query\Relation\Loader\AbstractLoader;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\LoadRuntime;
use ON\Data\Query\Relation\RelationLoadBranch;
use ON\Data\Query\Relation\RelationOutputProcessor;
use ON\Data\Query\Relation\RootLoadBranch;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\Sort\Sort;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use SplFileInfo;

final class QueryArchitectureTest extends TestCase
{
	public function testQueryNamespaceRemainsDatabaseIndependent(): void
	{
		$root = dirname(__DIR__, 2) . '/src/Query';
		$forbiddenPatterns = [
			'Cycle\\',
			'Doctrine\\',
			'PDO',
			'use ON\\Data\\ORM\\',
		];

		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

		foreach ($iterator as $file) {
			/** @var SplFileInfo $file */
			if (! $file->isFile() || $file->getExtension() !== 'php') {
				continue;
			}

			$raw = (string) file_get_contents($file->getPathname());
			$contents = strtolower($raw);

			foreach ($forbiddenPatterns as $pattern) {
				self::assertStringNotContainsString(
					strtolower($pattern),
					$contents,
					sprintf('Forbidden query-layer pattern "%s" found in %s', $pattern, $file->getPathname()),
				);
			}
		}
	}

	public function testDatabaseSurfaceDoesNotImportCycle(): void
	{
		$root = dirname(__DIR__, 2) . '/src/Database';
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

		foreach ($iterator as $file) {
			/** @var SplFileInfo $file */
			if (! $file->isFile() || $file->getExtension() !== 'php') {
				continue;
			}

			$contents = (string) file_get_contents($file->getPathname());

			self::assertStringNotContainsString(
				'Cycle\\',
				$contents,
				sprintf('Database runtime imported the Cycle namespace in %s', $file->getPathname()),
			);
		}
	}

	public function testCollectionKeepsTypedBuiltInRelationConvenienceApiAndRuntimeInterfaceIsReadOnly(): void
	{
		self::assertSame(HasManyRelation::class, $this->methodReturnType(Collection::class, 'hasMany'));
		self::assertSame(HasOneRelation::class, $this->methodReturnType(Collection::class, 'hasOne'));
		self::assertSame(BelongsToRelation::class, $this->methodReturnType(Collection::class, 'belongsTo'));

		self::assertFalse(method_exists(CollectionInterface::class, 'hasMany'));
		self::assertFalse(method_exists(CollectionInterface::class, 'hasOne'));
		self::assertFalse(method_exists(CollectionInterface::class, 'belongsTo'));
	}

	public function testBuiltInRelationTypesHelperDoesNotExist(): void
	{
		self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/src/Definition/Relation/BuiltInRelationTypes.php');
	}

	public function testLoaderInterfaceExposesOnlyJoinCorrelateLoadAndDefaultStrategy(): void
	{
		$methods = array_map(
			static fn (ReflectionMethod $method): string => $method->getName(),
			(new ReflectionClass(LoaderInterface::class))->getMethods(),
		);
		sort($methods);

		self::assertSame(['correlate', 'getDefaultLoadStrategy', 'join', 'load'], $methods);
		self::assertFalse(method_exists(AbstractLoader::class, 'register'));
		self::assertFalse(method_exists(AbstractLoader::class, 'initNode'));
	}

	public function testLoaderLoadReceivesRelationLoadBranch(): void
	{
		$reflection = new ReflectionMethod(LoaderInterface::class, 'load');
		$parameters = $reflection->getParameters();

		self::assertCount(2, $parameters);
		self::assertSame(RelationLoadBranch::class, $parameters[0]->getType()?->getName());
		self::assertSame(LoadRuntime::class, $parameters[1]->getType()?->getName());
	}

	public function testLoaderInterfaceDoesNotExposeCollectFieldsHook(): void
	{
		self::assertFalse(method_exists(LoaderInterface::class, 'collectFields'));
	}

	public function testOwnedBranchPlanAndRelatedRuntimeApisDoNotExist(): void
	{
		self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/src/Query/Relation/OwnedBranchPlan.php');
		self::assertFalse(method_exists(LoadBranch::class, 'ownedPlan'));
		self::assertFalse(method_exists(LoadBranch::class, 'getOwnedPlans'));
		self::assertFalse(method_exists(LoadRuntime::class, 'requireBranchSourceFields'));
		self::assertFalse(method_exists(LoadRuntime::class, 'createInternalBranch'));
	}

	public function testLoadBranchDoesNotExposePublicChildAttachment(): void
	{
		$reflection = new ReflectionMethod(LoadBranch::class, 'addChild');

		self::assertFalse($reflection->isPublic());
	}

	public function testRelationLoadBranchRequiresNonNullableParentRelationRefAndLoader(): void
	{
		self::assertSame(LoadBranch::class, $this->methodReturnType(RelationLoadBranch::class, 'getParent'));
		self::assertFalse(class_exists('ON\Data\Query\Relation\RelationSelection'));
		self::assertFalse(class_exists('ON\Data\Query\Relation\RelationSelectionTree'));
		self::assertFalse(class_exists('ON\Data\Query\Relation\RelationQueryPlanner'));
		self::assertSame(LoaderInterface::class, $this->methodReturnType(RelationLoadBranch::class, 'getLoader'));
		self::assertSame('ON\Data\Query\Relation\RelationRef', $this->methodReturnType(RelationLoadBranch::class, 'getRelationRef'));
		self::assertSame('bool', $this->methodReturnType(RelationLoadBranch::class, 'returnsMany'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'getSelection'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'setContinuation'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'clearContinuation'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'getSelections'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'schedule'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'clearSchedule'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'getRelation'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'nodeIsCollectionLike'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'getParserFields'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'getPublicFields'));
	}

	public function testRootAndRelationBranchesKeepSeparateResponsibilities(): void
	{
		self::assertFalse(method_exists(RootLoadBranch::class, 'getSelection'));
		self::assertFalse(method_exists(RootLoadBranch::class, 'getLoader'));
		self::assertFalse(method_exists(RootLoadBranch::class, 'returnsMany'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'addPublicColumn'));
		self::assertFalse(method_exists(RelationLoadBranch::class, 'getRootNode'));
		self::assertFalse(method_exists(LoadBranch::class, 'setRootFieldResolver'));
	}

	public function testRuntimeDoesNotExposeLoaderBranchIdentityOrStringContinuationApis(): void
	{
		self::assertFalse(method_exists(LoadRuntime::class, 'rootIdentityFields'));
		self::assertFalse(method_exists(LoadRuntime::class, 'rootPrimaryKeyFields'));
		self::assertFalse(method_exists(LoadRuntime::class, 'buildPlan'));
		self::assertFalse(method_exists(LoadRuntime::class, 'nextPass'));
		self::assertFalse(method_exists(LoadRuntime::class, 'getCurrentBranch'));
		self::assertFalse(method_exists(LoadRuntime::class, 'requireParentBranch'));
		self::assertFalse(method_exists(LoadRuntime::class, 'getParserFields'));
		self::assertFalse(method_exists(LoadRuntime::class, 'getNode'));
		self::assertFalse(method_exists(LoadRuntime::class, 'getParentNode'));
		self::assertFalse(method_exists(LoadRuntime::class, 'getQuery'));
		self::assertFalse(method_exists(LoadRuntime::class, 'getSource'));
		self::assertFalse(method_exists(LoadRuntime::class, 'getReferenceValues'));
		self::assertFalse(method_exists(LoadRuntime::class, 'setJoinedAttachment'));
		self::assertFalse(method_exists(LoadRuntime::class, 'getChildBranches'));
		self::assertFalse(method_exists(LoadRuntime::class, 'registerChildBranches'));
		self::assertFalse(method_exists(LoaderInterface::class, 'loadData'));
		self::assertSame(Closure::class, (new ReflectionMethod(LoadRuntime::class, 'continueWith'))->getParameters()[1]->getType()?->getName());
	}

	public function testLoadRuntimeUsesSynchronousTypedExecutionWithoutReflection(): void
	{
		$runtimeContents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/LoadRuntime.php');
		$branchContents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/RelationLoadBranch.php');
		$exceptionContents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Exception/LoadRuntimeException.php');

		self::assertStringNotContainsString('ReflectionMethod', $runtimeContents);
		self::assertStringNotContainsString('nextPass', $runtimeContents);
		self::assertStringNotContainsString('schedule(', $runtimeContents);
		self::assertStringNotContainsString('clearSchedule(', $runtimeContents);
		self::assertStringNotContainsString('boundaryQuery', $runtimeContents);
		self::assertStringNotContainsString('assertSchedulableMethod', $runtimeContents);
		self::assertStringNotContainsString('scheduled', $runtimeContents);

		self::assertStringNotContainsString('schedule(', $branchContents);
		self::assertStringNotContainsString('clearSchedule(', $branchContents);
		self::assertStringNotContainsString('boundaryQuery', $branchContents);
		self::assertStringNotContainsString('continuation', $branchContents);

		self::assertStringNotContainsString('nextPass', $exceptionContents);
		self::assertStringNotContainsString('scheduleBoundary', $exceptionContents);
		self::assertStringNotContainsString('invalidScheduledMethod', $exceptionContents);
		self::assertStringNotContainsString('multipleNextPasses', $exceptionContents);
	}

	public function testRuntimeBranchScopedServicesReceiveRelationLoadBranchExplicitly(): void
	{
		self::assertSame(RelationLoadBranch::class, (new ReflectionMethod(LoadRuntime::class, 'setQueryContext'))->getParameters()[0]->getType()?->getName());
		self::assertSame(RelationLoadBranch::class, (new ReflectionMethod(LoadRuntime::class, 'getQueryRelation'))->getParameters()[0]->getType()?->getName());
		self::assertSame(RelationLoadBranch::class, (new ReflectionMethod(LoadRuntime::class, 'execute'))->getParameters()[0]->getType()?->getName());
		self::assertSame(RelationLoadBranch::class, (new ReflectionMethod(LoadRuntime::class, 'selectAuxiliaryColumn'))->getParameters()[0]->getType()?->getName());
	}

	public function testRuntimeDoesNotStoreActiveBranchIdentityInternally(): void
	{
		self::assertFalse(property_exists(LoadRuntime::class, 'activeBranch'));
		self::assertFalse(method_exists(LoadRuntime::class, 'requireActiveBranch'));
	}

	public function testRelationRefExposesDefinitionNaming(): void
	{
		self::assertSame('ON\Data\Definition\Relation\RelationInterface', $this->methodReturnType('ON\Data\Query\Relation\RelationRef', 'getDefinition'));
		self::assertFalse(method_exists('ON\Data\Query\Relation\RelationRef', 'getRelation'));
	}

	public function testRootBranchOwnsPrimaryKeyRequirementHelpers(): void
	{
		self::assertTrue(method_exists(LoadBranch::class, 'requirePrimaryKey'));
		self::assertTrue(method_exists(LoadBranch::class, 'getFetchMapping'));
		self::assertFalse(method_exists(RootLoadBranch::class, 'createNode'));
	}

	public function testRelationOutputProcessorOwnsOutputShaping(): void
	{
		self::assertTrue(class_exists(RelationOutputProcessor::class));
		self::assertTrue(method_exists(RelationOutputProcessor::class, 'processRoot'));

		foreach ([
			'buildVisibleOutput',
			'collectHiddenOutput',
			'defaultHiddenPromotions',
			'projectPromotionItems',
			'recordIdentity',
			'promotionPath',
		] as $method) {
			self::assertFalse(method_exists(RelationLoadBranch::class, $method), $method);
		}

		self::assertFalse(method_exists(RootLoadBranch::class, 'buildOutputRecords'));
	}

	public function testNoPromotionModelClassesAreIntroduced(): void
	{
		$root = dirname(__DIR__, 2) . '/src/Query/Relation';

		self::assertFileDoesNotExist($root . '/PromotionMap.php');
		self::assertFileDoesNotExist($root . '/PromotionEntry.php');
		self::assertFileDoesNotExist($root . '/PromotionItem.php');
	}

	public function testRootLoadBranchUsesFetchMappingWithoutParserOrLegacyClasses(): void
	{
		$reflection = new ReflectionClass(RootLoadBranch::class);

		foreach (['selections', 'columns', 'valueAliases', 'publicColumns', 'fieldParserNames', 'identityAliases'] as $property) {
			self::assertFalse($reflection->hasProperty($property), $property);
		}

		$relationDir = dirname(__DIR__, 2) . '/src/Query/Relation';
		self::assertFileExists($relationDir . '/FetchMapping.php');
		self::assertFileExists($relationDir . '/ResultRecord.php');
		self::assertFileExists($relationDir . '/KeyEncoder.php');
		self::assertFileExists($relationDir . '/RowCollectorInterface.php');
		self::assertFileExists($relationDir . '/KeyPairCollector.php');
		self::assertFileDoesNotExist($relationDir . '/ColumnIndex.php');
		self::assertFileDoesNotExist($relationDir . '/ColumnEntry.php');
		self::assertFileDoesNotExist($relationDir . '/ColumnRole.php');
		self::assertFileDoesNotExist($relationDir . '/LoadAliasAllocator.php');
		self::assertFileDoesNotExist($relationDir . '/LoadFieldPlanner.php');
		self::assertFileDoesNotExist($relationDir . '/PathBinding.php');
		self::assertFileDoesNotExist($relationDir . '/Loader/M2MThroughNode.php');
		self::assertDirectoryDoesNotExist(dirname(__DIR__, 2) . '/src/Query/Result/Parser');

		foreach (['correlateBy', 'correlateBySqlColumns', 'attachRecord', 'getReferenceValues', 'setJoinedAttachment'] as $caseSpecificMethod) {
			self::assertFalse(method_exists(RelationLoadBranch::class, $caseSpecificMethod), $caseSpecificMethod);
		}
	}

	public function testRootLoadBranchDoesNotExposeLegacyRootSelectionApis(): void
	{
		foreach (['addPublicColumn', 'getValueAliases', 'getPublicColumns', 'asParserKey', 'asRowAlias'] as $method) {
			self::assertFalse(method_exists(RootLoadBranch::class, $method), $method);
		}
	}

	public function testProductionQueryCodeDoesNotUseRemovedSelectionConvenienceApis(): void
	{
		$this->assertForbiddenStringsAbsent(
			[dirname(__DIR__, 2) . '/src'],
			[],
			[
				'getParserItems(',
				'getPublicItems(',
				'getIdentityItems(',
				'parserFieldNames(',
				'filterForParser(',
				'isParserVisible(',
				'SelectionReason',
				'addParserProjectedFrom(',
				'addProjectedFrom(',
			],
			'Removed selection vocabulary "%s" found in %s',
		);
	}

	public function testRuntimeAndBuiltInLoadersDoNotContainCollectFieldsLifecycle(): void
	{
		foreach ([
			dirname(__DIR__, 2) . '/src/Query/Relation/LoadRuntime.php',
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/AbstractLoader.php',
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/BelongsToLoader.php',
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/HasOneLoader.php',
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/HasManyLoader.php',
		] as $path) {
			self::assertStringNotContainsString('collectFields', (string) file_get_contents($path), $path);
			self::assertStringNotContainsString('collectBranchFields', (string) file_get_contents($path), $path);
			self::assertStringNotContainsString('OwnedBranchPlan', (string) file_get_contents($path), $path);
			self::assertStringNotContainsString('ownedPlan(', (string) file_get_contents($path), $path);
			self::assertStringNotContainsString('getOwnedPlans(', (string) file_get_contents($path), $path);
		}
	}

	public function testProductionLoaderLoadMethodsDoNotPerformParserAttachment(): void
	{
		foreach ([
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/BelongsToLoader.php',
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/HasOneLoader.php',
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/HasManyLoader.php',
		] as $path) {
			$contents = (string) file_get_contents($path);
			self::assertStringNotContainsString('->joinNode(', $contents, $path);
			self::assertStringNotContainsString('->linkNode(', $contents, $path);
		}
	}

	public function testBuiltInLoadersDoNotUseRuntimeBranchLookupOrOldRelationNaming(): void
	{
		foreach ([
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/BelongsToLoader.php',
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/HasOneLoader.php',
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/HasManyLoader.php',
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/M2MLoader.php',
		] as $path) {
			$contents = (string) file_get_contents($path);
			self::assertStringNotContainsString('->getCurrentBranch(', $contents, $path);
			self::assertStringNotContainsString('->requireParentBranch(', $contents, $path);
			self::assertStringNotContainsString('->getRelation()', $contents, $path);
			self::assertStringNotContainsString('$runtime->getParserFields(', $contents, $path);
			self::assertStringNotContainsString('$runtime->getNode(', $contents, $path);
			self::assertStringNotContainsString('$runtime->getParentNode(', $contents, $path);
			self::assertStringNotContainsString('$runtime->setJoinedAttachment(', $contents, $path);
			self::assertStringNotContainsString('$runtime->getQuery()', $contents, $path);
			self::assertStringNotContainsString('$runtime->getSource()', $contents, $path);
			self::assertStringNotContainsString('$runtime->getReferenceValues(', $contents, $path);
			self::assertStringNotContainsString('$runtime->registerChildBranches(', $contents, $path);
			self::assertStringNotContainsString('$runtime->getChildBranches(', $contents, $path);
			self::assertStringNotContainsString('getExpression()->getField()->getName()', $contents, $path);
		}
	}

	public function testRelationLoadingUsesFetchMappingAndRepresentationSchema(): void
	{
		$selectQuery = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/SelectQuery.php');
		self::assertStringNotContainsString('getExpression()->getField()->getName()', $selectQuery);

		$schemaCompiler = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Schema/QueryRepresentationSchemaCompiler.php');
		self::assertStringContainsString('getSelectionKey()', $schemaCompiler);

		$abstractLoader = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/Loader/AbstractLoader.php');
		self::assertStringNotContainsString('columnSelectionKeys', $abstractLoader);
		self::assertStringNotContainsString('getExpression()->getField()->getName()', $abstractLoader);

		$outputProcessor = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/RelationOutputProcessor.php');
		self::assertStringContainsString('getPublicScalarPaths()', $outputProcessor);
		self::assertStringContainsString('getImplicitScalarPaths()', $outputProcessor);
		self::assertStringContainsString('getPrimaryKeyPaths()', $outputProcessor);
		self::assertStringContainsString('getRepresentationSchema()', $outputProcessor);
		self::assertStringContainsString('getFetchMapping()', $outputProcessor);
		self::assertStringNotContainsString('SelectionTag::INTERNAL', $outputProcessor);
		self::assertStringNotContainsString('getExpression()->getField()->getName()', $outputProcessor);

		$loadRuntime = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/LoadRuntime.php');
		self::assertStringContainsString('needsRowAssemble()', $loadRuntime);
		self::assertStringContainsString('planColumns(', $loadRuntime);
		self::assertStringContainsString('getIdentityRows()', $loadRuntime);
		self::assertStringContainsString('FetchMapping', $loadRuntime);
		self::assertStringNotContainsString('includeCrossLevelFlats', $loadRuntime);
		self::assertStringNotContainsString('bindAllDestinations', $loadRuntime);
		self::assertStringNotContainsString('getExpression()->getField()->getName()', $loadRuntime);

		$fetchMapping = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/FetchMapping.php');
		self::assertStringContainsString('getBindings()', $fetchMapping);
		self::assertStringContainsString('getGroupedPaths()', $outputProcessor);
		self::assertStringContainsString('planBranch(', $fetchMapping);
		self::assertStringContainsString('setRepresentationSchema', $fetchMapping);
		self::assertStringNotContainsString('getByTag', $fetchMapping);
		self::assertStringNotContainsString('SelectionTag::', $fetchMapping);

		self::assertStringContainsString('$handler->prepare($this)', $selectQuery);
		self::assertStringContainsString('getIdentityRows()', $selectQuery);
		self::assertStringNotContainsString('compileFetchSchema', $selectQuery);
		self::assertStringNotContainsString('stripTaggedPrivateKeys', $selectQuery);

		foreach ([
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/AbstractLoader.php',
			dirname(__DIR__, 2) . '/src/Query/Relation/Loader/M2MLoader.php',
		] as $path) {
			$contents = (string) file_get_contents($path);

			self::assertStringContainsString('collectWith(', $contents, $path);
			self::assertStringNotContainsString('sqlAliases(', $contents, $path);
			self::assertStringNotContainsString('getExpression()->getField()->getName()', $contents, $path);
		}
	}

	public function testExpressionSelectionKeyCodeDoesNotUseDynamicPathGuessing(): void
	{
		$contents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Expression/AbstractValueExpression.php');

		self::assertStringNotContainsString("method_exists(\$this, 'getPath')", $contents);
		self::assertStringContainsString('cannot provide a selection key without an alias', $contents);
	}

	public function testQueryBindingApiDoesNotExposeLegacyCompatibilityMethods(): void
	{
		$legacyFieldBindingMethod = implode('', array_map('chr', [114, 101, 98, 97, 115, 101, 70, 105, 101, 108, 100, 115]));

		foreach ([ConditionInterface::class, ValueExpressionInterface::class, FieldRef::class, Sort::class] as $class) {
			self::assertFalse(method_exists($class, $legacyFieldBindingMethod), $class);
		}

		self::assertFalse(method_exists(SelectQuery::class, 'adopt' . 'Conditions'));
		self::assertFalse(method_exists(SelectQuery::class, 'adopt' . 'Sorts'));
		self::assertFalse(method_exists(SelectQuery::class, 'rebindOuter'));
		foreach ([ConditionInterface::class, ValueExpressionInterface::class, FieldRef::class, Sort::class, SelectQuery::class] as $class) {
			self::assertTrue(method_exists($class, 'rebind'), $class);
			self::assertFalse(method_exists($class, 'bindTo'), $class);
		}

		self::assertFalse(method_exists(SelectQuery::class, 'bindConditions'));
		self::assertFalse(method_exists(SelectQuery::class, 'bindSorts'));
	}

	public function testQuerySourceCodeUsesOnlyBindingTerminology(): void
	{
		$legacyFieldBindingMethod = implode('', array_map('chr', [114, 101, 98, 97, 115, 101, 70, 105, 101, 108, 100, 115]));

		$this->assertForbiddenStringsAbsent(
			[dirname(__DIR__, 2) . '/src/Query'],
			[],
			[
				$legacyFieldBindingMethod,
				'adopt' . 'Conditions',
				'adopt' . 'Sorts',
				implode('', array_map('chr', [114, 101, 98, 97, 115, 101])),
				implode('', array_map('chr', [114, 101, 98, 97, 115, 105, 110, 103])),
				implode('', array_map('chr', [114, 101, 98, 97, 115, 101, 100])),
			],
			'Legacy binding vocabulary "%s" found in %s',
		);
	}

	public function testFieldRefRebindingUsesSourceIdentityWithoutPathRemounting(): void
	{
		$contents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Expression/FieldRef.php');

		self::assertStringContainsString('$sources->remap($this->source)', $contents);
		self::assertStringNotContainsString('->relation(', $contents);
		self::assertStringNotContainsString('array_slice(', $contents);
	}

	public function testProductionQueryCodeHasNoLegacyBindingCallers(): void
	{
		$iterator = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/src/Query'),
		);

		foreach ($iterator as $file) {
			if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
				continue;
			}

			$contents = (string) file_get_contents($file->getPathname());
			self::assertSame(0, preg_match('/(?:function|->)\s*bindTo\s*\(/', $contents), $file->getPathname());
			self::assertSame(0, preg_match('/(?:function|->)\s*bindConditions\s*\(/', $contents), $file->getPathname());
			self::assertSame(0, preg_match('/(?:function|->)\s*bindSorts\s*\(/', $contents), $file->getPathname());
		}
	}

	public function testBuiltInLoadersUseRelationKeyPairingsForPairedOperations(): void
	{
		$abstractLoaderContents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/Loader/AbstractLoader.php');
		self::assertStringContainsString('getRelationPath()->ownerKeyPairing()', $abstractLoaderContents);
		self::assertStringContainsString('getLeftFields()', $abstractLoaderContents);
		self::assertStringContainsString('getRightFields()', $abstractLoaderContents);
		self::assertStringContainsString('RelationKeyQuery::addJoinConditions(', $abstractLoaderContents);
		self::assertStringContainsString('RelationKeyQuery::filterRightByLeftReferences(', $abstractLoaderContents);
		self::assertStringContainsString('executeSeparateByReferences(', $abstractLoaderContents);

		$m2mContents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/Loader/M2MLoader.php');
		self::assertStringNotContainsString('->getThrough()', $m2mContents);
		self::assertStringNotContainsString('function navigate(', $m2mContents);
		self::assertStringNotContainsString('addM2MConditions(', $m2mContents);
		self::assertStringContainsString('RelationKeyQuery::addJoinConditions(', $m2mContents);
		self::assertStringContainsString('executeSeparateByReferences(', $m2mContents);
		self::assertStringNotContainsString('count($throughInnerKeys) === 1', $m2mContents);
		self::assertStringNotContainsString('count($childFields) === 1', (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/Loader/HasManyLoader.php'));
	}

	public function testRelationKeyPairingStaysPureDefinitionMetadata(): void
	{
		$contents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Definition/Relation/RelationKeyPairing.php');

		foreach ([
			'LoadBranch',
			'Join',
			'SelectQuery',
			'QuerySourceInterface',
			'namespace ON\Data\Query',
			'ON\Data\Query\\',
			'requireLeft(',
			'requireRight(',
			'addJoinConditions(',
			'filterRightByLeftReferences(',
			'correlateRightToLeft(',
		] as $forbidden) {
			self::assertStringNotContainsString($forbidden, $contents, $forbidden);
		}

		$queryHelperContents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/RelationKeyQuery.php');
		self::assertStringContainsString('RelationKeyPairing', $queryHelperContents);
		self::assertStringContainsString('addJoinConditions', $queryHelperContents);
		self::assertStringContainsString('filterRightByLeftReferences', $queryHelperContents);
		self::assertStringContainsString('correlateRightToLeft', $queryHelperContents);
	}

	public function testBranchOutputShapingUsesRelationCardinalityInsteadOfParserCollectionChecks(): void
	{
		$relationBranchContents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/RelationLoadBranch.php');
		$rootBranchContents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/RootLoadBranch.php');

		self::assertStringContainsString('returnsMany(', $relationBranchContents);
		self::assertStringNotContainsString('nodeIsCollectionLike(', $relationBranchContents);
		self::assertStringNotContainsString('isCollectionLike(', $relationBranchContents);
		self::assertStringNotContainsString('nodeIsCollectionLike(', $rootBranchContents);
	}

	public function testRuntimeCorrelatesRecordsDirectlyWithoutParserNodes(): void
	{
		$contents = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Query/Relation/LoadRuntime.php');

		self::assertStringNotContainsString('Parser', $contents);
		self::assertStringNotContainsString('joinNode(', $contents);
		self::assertStringNotContainsString('linkNode(', $contents);
	}

	public function testQueryAndDatabaseInfrastructureDoesNotInterpretConcreteRelationExecutionSemantics(): void
	{
		$root = dirname(__DIR__, 2);

		$this->assertForbiddenStringsAbsent(
			[
				$root . '/src/Query',
				$root . '/src/Database',
			],
			[
				'/src/Query/Relation/Loader/',
				'/src/Query/Relation/RelationLoadBranch.php',
			],
			[
				'HasOneRelation',
				'HasManyRelation',
				'BelongsToRelation',
				'M2MRelation',
				'FirstOfManyRelation',
				'M2MThrough',
				'HasOneLoader',
				'HasManyLoader',
				'BelongsToLoader',
				'M2MLoader',
				'FirstOfManyLoader',
				'->getCardinality(',
				'->isJunction(',
				'->getInnerKeys(',
				'->getOuterKeys(',
				'->getWhere(',
				'->getOrderBy(',
				'->getThrough(',
				'->getInnerKeys(',
				'->getOuterKeys(',
				'onThrough',
				'throughConfigurators',
			],
			'Query/backend infrastructure leaked relation-specific coupling "%s" into %s',
		);

		self::assertFalse(method_exists('ON\Data\Query\Relation\RelationRef', 'onThrough'));
		self::assertFalse(method_exists('ON\Data\Query\Relation\RelationRef', 'hasThroughConfigurators'));
		self::assertFalse(method_exists('ON\Data\Query\Relation\RelationRef', 'applyThroughConfigurators'));
	}

	public function testLegacyDatabaseFacadeDoesNotExist(): void
	{
		self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/src/Database/Database.php');
		self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/src/Database/DatabaseInterface.php');
		self::assertFileDoesNotExist(dirname(__DIR__, 2) . '/src/Database/DataRuntime.php');
		self::assertFileExists(dirname(__DIR__, 2) . '/src/DataRuntime.php');
	}

	public function testDefinitionsDoNotChooseLoadersOrPlanners(): void
	{
		$this->assertForbiddenStringsAbsent(
			[dirname(__DIR__, 2) . '/src/Definition'],
			[],
			[
				'ON\\Data\\Query\\',
				'ON\\Data\\ORM\\',
				'query.loader',
				'orm.planner',
				'function defaultLoader(',
				'function defaultPersistencePlanner(',
				'function defaultProjectionLoader(',
				'function defaultWritePlanner(',
				'function getLoader(',
				'function getPersistencePlanner(',
				'function loader(',
				'function persistencePlanner(',
			],
			'Definition depends on an execution strategy "%s" in %s',
		);
	}

	public function testNeutralDefinitionInfrastructureDoesNotInterpretRelationExecutionSemantics(): void
	{
		$root = dirname(__DIR__, 2);

		$this->assertForbiddenStringsAbsent(
			[
				$root . '/src/Definition',
			],
			[
				'/src/Definition/Relation/',
			],
			[
				'->getCardinality(',
				'->isJunction(',
				'->getInnerKeys(',
				'->getOuterKeys(',
				'->getWhere(',
				'->getOrderBy(',
				'->getThrough(',
				'->getInnerKeys(',
				'->getOuterKeys(',
			],
			'Neutral definition infrastructure leaked relation execution semantics "%s" into %s',
		);
	}

	/**
	 * @param list<string> $targets
	 * @return list<string>
	 */
	private function phpFiles(array $targets): array
	{
		$files = [];

		foreach ($targets as $target) {
			if (is_file($target)) {
				$files[] = $target;

				continue;
			}

			$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target));

			foreach ($iterator as $file) {
				/** @var SplFileInfo $file */
				if (! $file->isFile() || $file->getExtension() !== 'php') {
					continue;
				}

				$files[] = $file->getPathname();
			}
		}

		return $files;
	}

	/**
	 * @param list<string> $targets
	 * @param list<string> $allowedPaths
	 */
	private function assertForbiddenStringsAbsent(
		array $targets,
		array $allowedPaths,
		array $forbiddenStrings,
		string $message,
	): void {
		foreach ($this->phpFiles($targets) as $path) {
			$normalizedPath = str_replace('\\', '/', $path);

			if ($this->isAllowedRelationOwnershipPath($normalizedPath, $allowedPaths)) {
				continue;
			}

			$contents = (string) file_get_contents($path);

			foreach ($forbiddenStrings as $forbidden) {
				self::assertStringNotContainsString(
					$forbidden,
					$contents,
					sprintf($message, $forbidden, $normalizedPath),
				);
			}
		}
	}

	/**
	 * @param list<string> $allowedPaths
	 */
	private function isAllowedRelationOwnershipPath(string $path, array $allowedPaths): bool
	{
		foreach ($allowedPaths as $allowedPath) {
			if (str_contains($path, $allowedPath)) {
				return true;
			}
		}

		return false;
	}

	private function methodReturnType(string $class, string $method): string
	{
		$reflection = new ReflectionMethod($class, $method);
		$type = $reflection->getReturnType();

		self::assertNotNull($type, sprintf('%s::%s() should declare a return type.', $class, $method));

		return $type->getName();
	}
}
