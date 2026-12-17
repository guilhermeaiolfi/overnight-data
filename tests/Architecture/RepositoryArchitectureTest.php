<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Guards module boundaries for ON\Data\Repository and ensures core Query, Schema, ORM,
 * Database, Mapper, and DataRuntime stay independent of Repository, Policy, Behavior,
 * Operation, and concrete relation checks.
 */
final class RepositoryArchitectureTest extends TestCase
{
	public function testCoreLayersDoNotDependOnRepositoryPolicyBehaviorOrOperation(): void
	{
		$root = dirname(__DIR__, 2) . '/src';
		$coreTargets = [
			$root . '/Query',
			$root . '/Schema',
			$root . '/ORM',
			$root . '/Database',
			$root . '/Mapper',
			$root . '/DataRuntime.php',
		];

		$forbidden = [
			'ON\\Data\\Repository\\',
			'ON\\Data\\Policy\\',
			'ON\\Data\\Behavior\\',
			'ON\\Data\\Operation\\',
		];

		$violations = $this->scanForbidden($coreTargets, [], $forbidden);
		self::assertSame([], $violations, "Core layers must not depend on Repository/Policy/Behavior/Operation:\n" . implode("\n", $violations));
	}

	public function testRepositoryLayerIsRelationAgnosticFrameworkFreeAndBuiltInBehaviorFree(): void
	{
		$root = dirname(__DIR__, 2) . '/src/Repository';
		$forbidden = [
			// Concrete relation classes, loaders, and planners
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
			'HasOnePersistencePlanner',
			'HasManyPersistencePlanner',
			'BelongsToPersistencePlanner',
			'ManyToManyPersistencePlanner',
			// Framework and transport layers
			'Psr\\Http\\',
			'Psr\\Container\\',
			'ON\\Auth\\',
			'ON\\Validation\\',
			'ON\\Storage\\',
			'ON\\DataIntegration\\',
			'ON\\RestApi\\',
			'ON\\GraphQL\\',
			// Built-in concrete behaviors
			'ON\\Data\\Behavior\\Auditable',
			'ON\\Data\\Behavior\\Blameable',
			'ON\\Data\\Behavior\\BuiltinBehaviors',
			'ON\\Data\\Behavior\\FileUpload',
			'ON\\Data\\Behavior\\Slug',
			'ON\\Data\\Behavior\\SoftDeletePermission',
			'ON\\Data\\Behavior\\SoftDeletes',
			'ON\\Data\\Behavior\\TenantScoped',
			'ON\\Data\\Behavior\\Timestamps',
		];

		$violations = $this->scanForbidden([$root], [], $forbidden);
		self::assertSame([], $violations, "Repository layer violated relation/framework boundaries:\n" . implode("\n", $violations));
	}

	public function testGenericOrmLayerDoesNotReferenceConcreteRelationClasses(): void
	{
		$root = dirname(__DIR__, 2) . '/src/ORM';
		$allowed = [
			'/src/ORM/Relation/Persistence/BelongsToPersistencePlanner.php',
			'/src/ORM/Relation/Persistence/HasManyPersistencePlanner.php',
			'/src/ORM/Relation/Persistence/HasOnePersistencePlanner.php',
			'/src/ORM/Relation/Persistence/ManyToManyPersistencePlanner.php',
		];
		$forbidden = [
			'HasOneRelation',
			'HasManyRelation',
			'BelongsToRelation',
			'M2MRelation',
			'FirstOfManyRelation',
			'M2MThrough',
		];

		$violations = $this->scanForbidden([$root], $allowed, $forbidden);
		self::assertSame([], $violations, "Generic ORM code must not reference concrete relation classes:\n" . implode("\n", $violations));
	}

	/**
	 * @param list<string> $targets
	 * @param list<string> $allowedPaths
	 * @param list<string> $forbidden
	 * @return list<string>
	 */
	private function scanForbidden(array $targets, array $allowedPaths, array $forbidden): array
	{
		$violations = [];
		foreach ($this->phpFiles($targets) as $path) {
			$normalized = str_replace('\\', '/', $path);
			$skip = false;
			foreach ($allowedPaths as $allowed) {
				if (str_contains($normalized, $allowed)) {
					$skip = true;

					break;
				}
			}
			if ($skip) {
				continue;
			}

			$contents = file_get_contents($path);
			self::assertNotFalse($contents);

			foreach ($forbidden as $fragment) {
				if (str_contains($contents, $fragment)) {
					$violations[] = sprintf('%s references %s', $normalized, $fragment);
				}
			}
		}

		return $violations;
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
}
