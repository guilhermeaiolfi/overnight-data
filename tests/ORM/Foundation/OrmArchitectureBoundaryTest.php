<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Foundation;

use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\UpdateCommand;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

final class OrmArchitectureBoundaryTest extends TestCase
{
	public function testHasNoPublicEntityManager(): void
	{
		self::assertFalse(class_exists('ON\\Data\\ORM\\EntityManager'));
		self::assertFileDoesNotExist(dirname(__DIR__, 3) . '/src/ORM/EntityManager.php');
	}

	public function testHasNoGlobalSyncFunction(): void
	{
		self::assertFalse(function_exists('ON\\Data\\ORM\\sync'));
	}

	public function testHasNoGlobalFlushFunction(): void
	{
		self::assertFalse(function_exists('ON\\Data\\ORM\\flush'));
		self::assertFileDoesNotExist(dirname(__DIR__, 3) . '/src/ORM/Flush.php');
	}

	public function testPersistenceCommandsRemainNeutralDataObjects(): void
	{
		$commandClasses = [
			InsertCommand::class,
			UpdateCommand::class,
			DeleteCommand::class,
		];

		foreach ($commandClasses as $commandClass) {
			$reflection = new ReflectionClass($commandClass);

			self::assertTrue($reflection->implementsInterface(CommandInterface::class));
			self::assertFalse($reflection->hasMethod('execute'));
		}
	}

	public function testPersistenceLayerDoesNotContainDatabaseSpecificCode(): void
	{
		$persistenceRoot = dirname(__DIR__, 3) . '/src/ORM/Persistence';
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($persistenceRoot));
		$forbiddenPatterns = [
			'Cycle\\',
			'Doctrine\\',
			'PDO',
			' SQL',
			' sql',
		];

		foreach ($iterator as $file) {
			/** @var SplFileInfo $file */
			if (! $file->isFile() || $file->getExtension() !== 'php') {
				continue;
			}

			$contents = file_get_contents($file->getPathname());
			self::assertNotFalse($contents);

			foreach ($forbiddenPatterns as $pattern) {
				self::assertStringNotContainsString(
					$pattern,
					$contents,
					sprintf('Database-specific persistence pattern "%s" found in %s', $pattern, $file->getPathname()),
				);
			}
		}
	}

	public function testHasNoEntityQuery(): void
	{
		self::assertFalse(class_exists('ON\\Data\\ORM\\EntityQuery'));
		self::assertFileDoesNotExist(dirname(__DIR__, 3) . '/src/ORM/EntityQuery.php');
	}

	public function testHasNoGlobalWithFunction(): void
	{
		self::assertFalse(function_exists('ON\\Data\\ORM\\with'));
	}

	public function testCorePersistenceLayerRemainsRelationTypeAgnostic(): void
	{
		$files = [
			'ChangeSet.php',
			'Internal/FlushAttempt.php',
			'FlushCompiler.php',
			'FlushExecutor.php',
			'FlushPlan.php',
			'RowEffect.php',
			'RowTarget.php',
		];
		$forbiddenPatterns = [
			'M2MRelation',
			'HasManyRelation',
			'HasOneRelation',
			'BelongsToRelation',
			'ManyToManyPersistencePlanner',
			'HasManyPersistencePlanner',
			'HasOnePersistencePlanner',
			'BelongsToPersistencePlanner',
			'getThrough',
		];

		$persistenceRoot = dirname(__DIR__, 3) . '/src/ORM/Persistence';
		foreach ($files as $fileName) {
			$path = $persistenceRoot . '/' . $fileName;
			self::assertFileExists($path);
			$contents = file_get_contents($path);
			self::assertNotFalse($contents);

			foreach ($forbiddenPatterns as $pattern) {
				self::assertStringNotContainsString(
					$pattern,
					$contents,
					sprintf('Concrete relation pattern "%s" found in %s', $pattern, $path),
				);
			}
		}
	}

	public function testFieldGeneratorsDoNotDependOnOrm(): void
	{
		$generatorRoot = dirname(__DIR__, 3) . '/src/Definition/Field/Generator';
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($generatorRoot));

		foreach ($iterator as $file) {
			/** @var SplFileInfo $file */
			if (! $file->isFile() || $file->getExtension() !== 'php') {
				continue;
			}

			$contents = file_get_contents($file->getPathname());
			self::assertNotFalse($contents);
			self::assertStringNotContainsString(
				'ON\\Data\\ORM',
				$contents,
				sprintf('ORM dependency found in %s', $file->getPathname()),
			);
		}
	}

	public function testCoreLayersDoNotDependOnOrmHistory(): void
	{
		$projectRoot = dirname(__DIR__, 3);
		$paths = [
			$projectRoot . '/src/DataRuntime.php',
			$projectRoot . '/src/ORM/Session.php',
			$projectRoot . '/src/ORM/SessionContext.php',
			$projectRoot . '/src/ORM/Persistence',
			$projectRoot . '/src/ORM/Record',
			$projectRoot . '/src/ORM/Relation',
			$projectRoot . '/src/ORM/Representation',
			$projectRoot . '/src/Database',
		];
		$forbiddenPatterns = [
			'ORM\\History',
			'FlushHistory',
			'FlushCapture',
			'FlushReverter',
			'HistoryException',
			'InspectableCommandInterface',
		];

		foreach ($paths as $target) {
			$files = is_file($target)
				? [new SplFileInfo($target)]
				: iterator_to_array(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target)));

			foreach ($files as $file) {
				if (! $file instanceof SplFileInfo || ! $file->isFile() || $file->getExtension() !== 'php') {
					continue;
				}

				$contents = file_get_contents($file->getPathname());
				self::assertNotFalse($contents);

				foreach ($forbiddenPatterns as $pattern) {
					self::assertStringNotContainsString(
						$pattern,
						$contents,
						sprintf('History coupling "%s" found in %s', $pattern, $file->getPathname()),
					);
				}
			}
		}
	}

	public function testFlushExecutorDoesNotDependOnSessionCheckpoint(): void
	{
		$path = dirname(__DIR__, 3) . '/src/ORM/Persistence/FlushExecutor.php';
		$contents = file_get_contents($path);
		self::assertIsString($contents);
		self::assertStringNotContainsString('SessionCheckpoint', $contents, $path);
		self::assertStringNotContainsString('->checkpoint(', $contents, $path);
		self::assertStringNotContainsString('->atomic(', $contents, $path);
	}

	public function testSessionCheckpointDoesNotUseReflection(): void
	{
		$path = dirname(__DIR__, 3) . '/src/ORM/SessionCheckpoint.php';
		$contents = file_get_contents($path);
		self::assertIsString($contents);
		self::assertStringNotContainsString('ReflectionClass', $contents, $path);
		self::assertStringNotContainsString('ReflectionProperty', $contents, $path);
	}
}
