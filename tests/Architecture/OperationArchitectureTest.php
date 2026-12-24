<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class OperationArchitectureTest extends TestCase
{
	public function testCoreLayersDoNotDependOnPolicyBehaviorOrOperation(): void
	{
		$root = dirname(__DIR__, 2) . '/src';
		$coreTargets = [
			$root . '/Schema',
			$root . '/Database',
			$root . '/Mapper',
		];

		$forbidden = [
			'ON\\Data\\Policy\\',
			'ON\\Data\\Behavior\\',
			'ON\\Data\\Operation\\',
		];

		$violations = $this->scanForbidden($coreTargets, [], $forbidden);
		self::assertSame([], $violations, "Core layers must not depend on Policy/Behavior/Operation:\n" . implode("\n", $violations));
	}

	public function testOperationLayerIsRelationAgnosticFrameworkFreeAndBuiltInBehaviorFree(): void
	{
		$root = dirname(__DIR__, 2) . '/src/Operation';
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
		self::assertSame([], $violations, "Operation layer violated relation/framework boundaries:\n" . implode("\n", $violations));
	}

	public function testGenericOrmLayerDoesNotReferenceConcreteRelationClasses(): void
	{
		$root = dirname(__DIR__, 2) . '/src/ORM';
		$allowed = [
			'/src/ORM/Relation/Loading/BelongsToLoader.php',
			'/src/ORM/Relation/Loading/HasManyLoader.php',
			'/src/ORM/Relation/Loading/HasOneLoader.php',
			'/src/ORM/Relation/Loading/ManyToManyLoader.php',
			'/src/ORM/Relation/Planning/BelongsToPlanner.php',
			'/src/ORM/Relation/Planning/HasManyPlanner.php',
			'/src/ORM/Relation/Planning/HasOnePlanner.php',
			'/src/ORM/Relation/Planning/ManyToManyPlanner.php',
		];
		$forbidden = [
			'HasOneRelation',
			'HasManyRelation',
			'BelongsToRelation',
			'M2MRelation',
			'FirstOfManyRelation',
			'M2MThrough',
		];

		$violations = $this->scanForbidden([$root], $allowed, $forbidden, [
			'/src/ORM/Relation/RelationMetadataResolver.php',
		]);
		self::assertSame([], $violations, "Generic ORM code must not reference concrete relation classes:\n" . implode("\n", $violations));
	}

	/**
	 * @param list<string> $targets
	 * @param list<string> $allowedPaths
	 * @param list<string> $forbidden
	 * @param list<string> $nativeMaps
	 * @return list<string>
	 */
	private function scanForbidden(array $targets, array $allowedPaths, array $forbidden, array $nativeMaps = []): array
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
			foreach ($nativeMaps as $map) {
				if (str_ends_with($normalized, $map)) {
					// Permit only imports and exact type => handler pairs in the native defaults.
					$contents = preg_replace([
						'/^use ON\\\\Data\\\\Definition\\\\Relation\\\\\w+;$/m',
						'/^\h*\w+::class => \w+::class,$/m',
					], '', str_replace("\r", '', $contents));
					self::assertNotNull($contents);
				}
			}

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
