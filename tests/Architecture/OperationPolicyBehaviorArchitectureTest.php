<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Registry;
use ON\Data\Policy\Exception\AccessDeniedException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/**
 * Guards module boundaries for Operation, Policy, Behavior, and Definition metadata.
 */
final class OperationPolicyBehaviorArchitectureTest extends TestCase
{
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
