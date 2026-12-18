<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Registry;
use ON\Data\Policy\Exception\AccessDeniedException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;

/**
 * Guards module boundaries for Operation, Policy, Behavior, and Definition metadata.
 */
final class OperationPolicyBehaviorArchitectureTest extends TestCase
{
	public function testCoreOperationPolicyAndBehaviorNamespacesRemainFrameworkAndBuiltInFree(): void
	{
		$root = dirname(__DIR__, 2) . '/src';
		$targets = [
			$root . '/Operation',
			$root . '/Policy',
			$root . '/Support',
			$root . '/Definition',
			$root . '/Behavior/ActorId.php',
			$root . '/Behavior/Behavior.php',
			$root . '/Behavior/BehaviorHandlers.php',
			$root . '/Behavior/BehaviorResolver.php',
			$root . '/Behavior/Clock.php',
			$root . '/Behavior/RegistryBehavior.php',
			$root . '/Behavior/RuntimeBehaviors.php',
			$root . '/Behavior/TenantResolverInterface.php',
		];

		$forbiddenFragments = [
			'Psr\\Http\\',
			'Psr\\Container\\',
			'ON\\Auth\\',
			'ON\\DataIntegration\\',
			'ON\\Storage\\',
			'ON\\Validation\\',
			'ON\\RestApi\\',
			'ON\\GraphQL\\',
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

		$violations = $this->scanForbidden($targets, $forbiddenFragments);
		$coreBehaviorFiles = [
			$root . '/Behavior/ActorId.php',
			$root . '/Behavior/Behavior.php',
			$root . '/Behavior/BehaviorHandlers.php',
			$root . '/Behavior/BehaviorResolver.php',
			$root . '/Behavior/Clock.php',
			$root . '/Behavior/RegistryBehavior.php',
			$root . '/Behavior/RuntimeBehaviors.php',
			$root . '/Behavior/TenantResolverInterface.php',
		];
		$builtInShortNames = [
			'Auditable',
			'Blameable',
			'BuiltinBehaviors',
			'FileUpload',
			'Slug',
			'SoftDeletePermission',
			'SoftDeletes',
			'TenantScoped',
			'Timestamps',
		];
		$violations = [...$violations, ...$this->scanForbidden($coreBehaviorFiles, $builtInShortNames)];
		self::assertSame([], $violations, "Forbidden dependencies found:\n" . implode("\n", $violations));
	}

	public function testBuiltInBehaviorsRemainFrameworkFreeAndRelationAgnostic(): void
	{
		$root = dirname(__DIR__, 2) . '/src/Behavior';
		$forbiddenFragments = [
			'Psr\\Http\\',
			'Psr\\Container\\',
			'ON\\Auth\\',
			'ON\\DataIntegration\\',
			'ON\\Storage\\',
			'ON\\Validation\\',
			'ON\\RestApi\\',
			'ON\\GraphQL\\',
			'FileUpload',
			'RevisionAddon',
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
		];

		$violations = $this->scanForbidden([$root], $forbiddenFragments);
		self::assertSame([], $violations, "Built-in behaviors violated framework or relation-agnostic boundaries:\n" . implode("\n", $violations));
	}

	/**
	 * @param list<string> $targets
	 * @param list<string> $forbiddenFragments
	 * @return list<string>
	 */
	private function scanForbidden(array $targets, array $forbiddenFragments): array
	{
		$violations = [];
		foreach ($targets as $target) {
			$files = [];
			if (is_file($target)) {
				$files[] = $target;
			} else {
				$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($target));
				foreach ($iterator as $file) {
					/** @var SplFileInfo $file */
					if (! $file->isFile() || $file->getExtension() !== 'php') {
						continue;
					}
					$files[] = $file->getPathname();
				}
			}

			foreach ($files as $pathname) {
				$contents = file_get_contents($pathname);
				self::assertNotFalse($contents);

				foreach ($forbiddenFragments as $fragment) {
					if (str_contains($contents, $fragment)) {
						$violations[] = sprintf('%s references %s', $pathname, $fragment);
					}
				}
			}
		}

		return $violations;
	}

	public function testSealedRuntimeRegistryAndCollectionInterfaceDoNotExposeAuthoringDsl(): void
	{
		$registry = new ReflectionClass(Registry::class);
		foreach (['use', 'without', 'policy', 'compile'] as $method) {
			self::assertFalse($registry->hasMethod($method), sprintf('Sealed Registry must not expose %s().', $method));
		}

		$collection = new ReflectionClass(CollectionInterface::class);
		foreach (['use', 'without', 'policy'] as $method) {
			self::assertFalse($collection->hasMethod($method), sprintf('Read-only CollectionInterface must not expose %s().', $method));
		}
	}

	public function testCentralizedMetadataPathsAndTransportNeutralAccessDeniedException(): void
	{
		self::assertSame('data.policy', DefinitionMetadata::POLICY);
		self::assertSame('data.behaviors', DefinitionMetadata::BEHAVIORS);
		self::assertSame('data.registryBehaviors', DefinitionMetadata::REGISTRY_BEHAVIORS);

		$guest = new AccessDeniedException(guest: true);
		$auth = new AccessDeniedException(guest: false);
		self::assertTrue($guest->isGuest());
		self::assertFalse($auth->isGuest());
		self::assertSame(0, $guest->getCode());
		self::assertSame(0, $auth->getCode());
	}
}
