<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Foundation;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class RepresentationArchitectureTest extends TestCase
{
	public function testRepresentationSchemaDocumentationNamesTheModelBoundaries(): void
	{
		$contents = file_get_contents(dirname(__DIR__, 3) . '/docs/orm/representation-schema.md');

		self::assertIsString($contents);
		self::assertStringContainsString('Definition tree', $contents);
		self::assertStringContainsString('Query graph', $contents);
		self::assertStringContainsString('Shape conversion only; not persistence provenance.', $contents);
		self::assertStringContainsString('RepresentationSchema', $contents);
		self::assertStringContainsString('RepresentationState', $contents);
		self::assertStringContainsString('field schemas', $contents);
		self::assertStringContainsString('relation schemas', $contents);
		self::assertStringContainsString('getRelatedSchema()', $contents);
		self::assertStringContainsString('Multiple instances may share one schema', $contents);
		self::assertStringContainsString('Scalar sync: writable **field** schemas', $contents);
		self::assertStringContainsString('getPublicScalarPaths()', $contents);
		self::assertStringContainsString('RepresentationFieldRole', $contents);
	}

	public function testNoSeparateBindingOrPersistenceGraphClassesWereIntroduced(): void
	{
		$forbidden = [
			'BindingNode',
			'BindingGraph',
			'PersistenceGraph',
			'QueryGraph',
			'BindingTree',
			'LoadGraph',
			'LoadGraphNode',
			'LoadGraphBuilder',
			'FetchPlan',
			'ProjectionLayout',
			'SpreadPlan',
			'RepresentationBinding',
			'RepresentationFieldBinding',
			'RepresentationRelationBinding',
			'RepresentationBindingMerger',
			'RepresentationBindingAssembler',
			'RepresentationRelationCardinality',
			'RepresentationStore',
			'ProjectionRepresentationAdopter',
			'GraphAdopter',
			'RepresentationAdopter',
			'AdoptionRecordResolver',
			'QueryRepresentationIdentityPlanner',
		];

		foreach ($this->phpFiles(dirname(__DIR__, 3) . '/src') as $path) {
			$contents = file_get_contents($path);
			self::assertIsString($contents);

			foreach ($forbidden as $name) {
				self::assertStringNotContainsString('class ' . $name, $contents, $path);
				self::assertStringNotContainsString('interface ' . $name, $contents, $path);
				self::assertStringNotContainsString('enum ' . $name, $contents, $path);
			}
		}
	}

	public function testLegacyBindingDocumentationWasRemoved(): void
	{
		self::assertFileDoesNotExist(dirname(__DIR__, 3) . '/docs/orm/representation-binding.md');
	}

	public function testRepresentationSchemaIsNotCoupledToMapperHydrationApi(): void
	{
		foreach ([
			dirname(__DIR__, 3) . '/src/Schema',
			dirname(__DIR__, 3) . '/src/ORM/Representation/State',
		] as $root) {
			foreach ($this->phpFiles($root) as $path) {
				$contents = file_get_contents($path);
				self::assertIsString($contents);
				self::assertStringNotContainsString('ON\\Data\\Mapper', $contents, $path);
				self::assertStringNotContainsString('map(', $contents, $path);
			}
		}
	}

	public function testScalarSyncStillUsesExplicitFieldSchemasOnly(): void
	{
		$sourceReader = file_get_contents(dirname(__DIR__, 3) . '/src/ORM/Representation/Sync/RepresentationSourceReader.php');
		self::assertIsString($sourceReader);
		self::assertStringContainsString('getFields()', $sourceReader);
		self::assertStringNotContainsString('getRelations()', $sourceReader);
		self::assertStringNotContainsString('getExpressions()', $sourceReader);

		$syncer = file_get_contents(dirname(__DIR__, 3) . '/src/ORM/Representation/Sync/RepresentationSyncer.php');
		self::assertIsString($syncer);
		self::assertStringContainsString('getWritableFields()', $syncer);
		self::assertStringNotContainsString('RepresentationRelationSchema', $syncer);
		self::assertStringNotContainsString('->getSchema()->getRelations()', $syncer);
		self::assertStringNotContainsString('getExpressions()', $syncer);
	}

	public function testSelectQueryMutableExportMayCompileSchemasButAvoidsPersistenceCoupling(): void
	{
		$contents = file_get_contents(dirname(__DIR__, 3) . '/src/Query/SelectQuery.php');

		self::assertIsString($contents);
		self::assertStringNotContainsString('ON\\Data\\ORM\\Persistence', $contents);
		self::assertStringNotContainsString('RecordState', $contents);
		self::assertStringContainsString('QueryRepresentationSchemaCompiler', $contents);
		self::assertStringContainsString('function projection(', $contents);
		self::assertStringContainsString('WritableResultHandler', $contents);
	}

	public function testWritablePrepareCompilesViaSelectQueryProjection(): void
	{
		$contents = file_get_contents(dirname(__DIR__, 3) . '/src/ORM/Representation/State/Query/QueryResultHydrator.php');

		self::assertIsString($contents);
		self::assertStringContainsString('$query->projection()', $contents);
		self::assertStringNotContainsString('QueryRepresentationSchemaCompiler', $contents);
	}

	/**
	 * @return list<string>
	 */
	private function phpFiles(string $root): array
	{
		$files = [];
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
		foreach ($iterator as $file) {
			if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
				continue;
			}

			$files[] = $file->getPathname();
		}

		return $files;
	}
}
