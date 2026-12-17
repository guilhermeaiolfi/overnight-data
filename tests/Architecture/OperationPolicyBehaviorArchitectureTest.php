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
		$directories = [
			$root . '/Operation',
			$root . '/Policy',
			$root . '/Behavior',
			$root . '/Support',
			$root . '/Definition',
		];

		$forbiddenFragments = [
			'Psr\\Http\\',
			'Psr\\Container\\',
			'ON\\Auth\\',
			'ON\\DataIntegration\\',
			'ON\\Storage\\',
			'ON\\Validation\\',
			'ON\\Data\\Behavior\\Auditable',
			'ON\\Data\\Behavior\\Blameable',
			'ON\\Data\\Behavior\\FileUpload',
			'ON\\Data\\Behavior\\Slug',
			'ON\\Data\\Behavior\\SoftDeletes',
			'ON\\Data\\Behavior\\TenantScoped',
			'ON\\Data\\Behavior\\Timestamps',
		];

		$violations = [];
		foreach ($directories as $directory) {
			$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));
			foreach ($iterator as $file) {
				/** @var SplFileInfo $file */
				if (! $file->isFile() || $file->getExtension() !== 'php') {
					continue;
				}

				$contents = file_get_contents($file->getPathname());
				self::assertNotFalse($contents);

				foreach ($forbiddenFragments as $fragment) {
					if (str_contains($contents, $fragment)) {
						$violations[] = sprintf('%s references %s', $file->getPathname(), $fragment);
					}
				}
			}
		}

		self::assertSame([], $violations, "Forbidden dependencies found:\n" . implode("\n", $violations));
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
