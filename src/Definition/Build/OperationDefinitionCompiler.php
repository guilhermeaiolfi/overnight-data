<?php

declare(strict_types=1);

namespace ON\Data\Definition\Build;

use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Policy\CollectionPolicyInterface;
use ON\Data\Support\ServiceResolverInterface;
use ReflectionClass;

/**
 * Compiles authoring policy and behavior declarations into plain metadata and
 * invokes behavior build hooks across {@see Definitions::build()} phases.
 *
 * @internal
 */
final class OperationDefinitionCompiler
{
	/** @var array<string, Behavior|RegistryBehavior> Per-build stable handler instances. */
	private array $handlers = [];

	/** @var array<class-string<RegistryBehavior>, array<string, mixed>> */
	private array $compiledRegistryBehaviors = [];

	public function beforeGenerate(DefinitionBuildContext $context): void
	{
		$definitions = $context->getDefinitions();
		$services = $context->getServices();

		/** @var array<class-string<RegistryBehavior>, array<string, mixed>> $definedRegistry */
		$definedRegistry = [];

		/** @var array<string, true> $compiledCollections */
		$compiledCollections = [];

		/** @var array<string, array<class-string<Behavior>, true>> $definedCollectionBehaviors */
		$definedCollectionBehaviors = [];

		do {
			$progressed = false;

			// 1. Compile pending registry behaviors to a fixpoint so one registry behavior
			//    can register or remove another before collection behaviors run.
			do {
				$registryProgressed = false;
				foreach ($definitions->getPendingRegistryBehaviors() as $class => $options) {
					if (isset($definedRegistry[$class])) {
						continue;
					}
					if (! $definitions->hasPendingRegistryBehavior($class)) {
						continue;
					}

					self::assertConcreteClass($class, RegistryBehavior::class, "Invalid registry behavior '%s'.");
					if (! is_array($options)) {
						throw new InvalidArgumentException("Options for registry behavior '{$class}' must be an array.");
					}

					/** @var array<string, mixed> $sanitizedOptions */
					$sanitizedOptions = PlainData::sanitizeArray($options, sprintf('registryBehaviors[%s]', $class));
					$definedRegistry[$class] = $sanitizedOptions;
					$registryProgressed = true;
					$progressed = true;

					$handler = $this->resolveRegistryBehavior($services, $class);
					$handler->define($definitions, $sanitizedOptions);
				}
			} while ($registryProgressed);

			// 2. Compile collections (including dynamically created ones and collections receiving
			//    late local policy/behavior declarations from another behavior's define()).
			do {
				$collectionProgressed = false;
				foreach ($definitions->getCollections() as $name => $collection) {
					$alreadyCompiled = isset($compiledCollections[$name]);
					if ($alreadyCompiled && ! $collection->hasPendingOperationDeclarations()) {
						continue;
					}

					$compiledCollections[$name] = true;
					$collectionProgressed = true;
					$progressed = true;

					$pending = $collection->consumePendingOperationDeclarations();

					if ($pending['policy'] !== null) {
						self::assertConcreteClass(
							$pending['policy'],
							CollectionPolicyInterface::class,
							"Invalid policy for '{$name}'.",
						);
						$collection->metadata(DefinitionMetadata::POLICY, $pending['policy']);
					}

					$existingRaw = $collection->getMetadata(DefinitionMetadata::BEHAVIORS);
					if ($existingRaw !== null && ! is_array($existingRaw)) {
						throw new InvalidArgumentException("Compiled behaviors metadata for '{$name}' must be an array.");
					}

					/** @var array<class-string<Behavior>, array<string, mixed>> $existingBehaviors */
					$existingBehaviors = is_array($existingRaw) ? $existingRaw : [];

					$globals = $alreadyCompiled ? [] : $this->globalsFor($definitions, $collection);
					$merged = array_replace($globals, $existingBehaviors, $pending['overrides']);

					/** @var array<class-string<Behavior>, array<string, mixed>> $behaviors */
					$behaviors = [];
					foreach ($merged as $class => $options) {
						if ($options === null) {
							continue;
						}
						if (! is_string($class)) {
							throw new InvalidArgumentException("Invalid behavior class for '{$name}'.");
						}
						self::assertConcreteClass($class, Behavior::class, "Invalid behavior '%s' for '{$name}'.");
						if (! is_array($options)) {
							throw new InvalidArgumentException("Options for behavior '{$class}' on '{$name}' must be an array.");
						}

						/** @var array<string, mixed> $sanitizedOptions */
						$sanitizedOptions = PlainData::sanitizeArray($options, sprintf('collections[%s].behaviors[%s]', $name, $class));
						$behaviors[$class] = $sanitizedOptions;
					}

					if ($behaviors === []) {
						if ($existingBehaviors !== []) {
							$collection->removeMetadata(DefinitionMetadata::BEHAVIORS);
							if ($collection->getMetadata('data') === []) {
								$collection->removeMetadata('data');
							}
						}

						continue;
					}

					$collection->metadata(DefinitionMetadata::BEHAVIORS, $behaviors);

					foreach ($behaviors as $class => $options) {
						if (isset($definedCollectionBehaviors[$name][$class])) {
							continue;
						}

						$definedCollectionBehaviors[$name][$class] = true;
						$handler = $this->resolveBehavior($services, $class, $name);
						$handler->define($collection, $options);
					}
				}
			} while ($collectionProgressed);

			// Re-check if any collection behavior registered a brand new pending registry behavior.
			foreach ($definitions->getPendingRegistryBehaviors() as $class => $options) {
				if (! isset($definedRegistry[$class])) {
					$progressed = true;

					break;
				}
			}
		} while ($progressed);

		// Reflect any mid-build Definitions::without() removals and latest options.
		$pendingRegistry = $definitions->getPendingRegistryBehaviors();
		/** @var array<class-string<RegistryBehavior>, array<string, mixed>> $activeRegistry */
		$activeRegistry = [];
		foreach ($definedRegistry as $class => $options) {
			if (! array_key_exists($class, $pendingRegistry)) {
				continue;
			}
			$latest = $pendingRegistry[$class];
			if (! is_array($latest)) {
				throw new InvalidArgumentException("Options for registry behavior '{$class}' must be an array.");
			}

			/** @var array<string, mixed> $sanitizedLatest */
			$sanitizedLatest = PlainData::sanitizeArray($latest, sprintf('registryBehaviors[%s]', $class));
			$activeRegistry[$class] = $sanitizedLatest;
		}

		$existingRegistryRaw = $definitions->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS);
		if ($existingRegistryRaw !== null && ! is_array($existingRegistryRaw)) {
			throw new InvalidArgumentException('Compiled registry behaviors metadata must be an array.');
		}

		/** @var array<class-string<RegistryBehavior>, array<string, mixed>> $mergedRegistry */
		$mergedRegistry = array_replace(
			is_array($existingRegistryRaw) ? $existingRegistryRaw : [],
			$activeRegistry,
		);

		if ($mergedRegistry !== []) {
			$definitions->metadata(DefinitionMetadata::REGISTRY_BEHAVIORS, $mergedRegistry);
		}

		$this->compiledRegistryBehaviors = $mergedRegistry;
	}

	public function afterGenerate(DefinitionBuildContext $context): void
	{
		$definitions = $context->getDefinitions();
		$services = $context->getServices();

		$this->assertNoPendingDeclarations($definitions);

		foreach ($definitions->getCollections() as $name => $collection) {
			$behaviors = $collection->getMetadata(DefinitionMetadata::BEHAVIORS);
			if (! is_array($behaviors)) {
				continue;
			}

			foreach ($behaviors as $class => $options) {
				if (! is_string($class)) {
					throw new InvalidArgumentException("Invalid behavior class for '{$name}'.");
				}
				self::assertConcreteClass($class, Behavior::class, "Invalid behavior '%s' for '{$name}'.");
				if (! is_array($options)) {
					throw new InvalidArgumentException("Options for behavior '{$class}' on '{$name}' must be an array.");
				}

				/** @var class-string<Behavior> $class */
				/** @var array<string, mixed> $options */
				$handler = $this->resolveBehavior($services, $class, $name);
				$handler->validate($collection, $options);
			}
		}

		foreach ($this->compiledRegistryBehaviors as $class => $options) {
			$handler = $this->resolveRegistryBehavior($services, $class);
			$handler->afterDefine($definitions, $options);
		}

		$this->assertNoPendingDeclarations($definitions);
	}

	/**
	 * @return array<class-string<Behavior>, array<string, mixed>>
	 */
	private function globalsFor(Definitions $definitions, Collection $collection): array
	{
		if ($collection->isHidden() || (bool) $collection->getMetadata(DefinitionMetadata::AUTO_GENERATED_PIVOT, false)) {
			return [];
		}

		$name = $collection->getName();

		/** @var array<class-string<Behavior>, array<string, mixed>> $globals */
		$globals = [];
		foreach ($definitions->getPendingGlobalBehaviors() as $rule) {
			if (
				($rule['only'] === [] || in_array($name, $rule['only'], true))
				&& ! in_array($name, $rule['except'], true)
			) {
				$globals[$rule['behavior']] = $rule['options'];
			}
		}

		return $globals;
	}

	/**
	 * @param class-string<RegistryBehavior> $class
	 */
	private function resolveRegistryBehavior(ServiceResolverInterface $services, string $class): RegistryBehavior
	{
		if (isset($this->handlers[$class])) {
			$cached = $this->handlers[$class];
			if ($cached instanceof RegistryBehavior) {
				return $cached;
			}
		}

		$handler = $services->resolve($class);
		if (! $handler instanceof RegistryBehavior) {
			throw new InvalidArgumentException(sprintf(
				"Invalid registry behavior '%s'; resolved %s.",
				$class,
				$handler::class,
			));
		}

		$this->handlers[$class] = $handler;

		return $handler;
	}

	/**
	 * @param class-string<Behavior> $class
	 */
	private function resolveBehavior(ServiceResolverInterface $services, string $class, string $collectionName): Behavior
	{
		if (isset($this->handlers[$class])) {
			$cached = $this->handlers[$class];
			if ($cached instanceof Behavior) {
				return $cached;
			}
		}

		$handler = $services->resolve($class);
		if (! $handler instanceof Behavior) {
			throw new InvalidArgumentException(sprintf(
				"Invalid behavior '%s' for '%s'; resolved %s.",
				$class,
				$collectionName,
				$handler::class,
			));
		}

		$this->handlers[$class] = $handler;

		return $handler;
	}

	private function assertNoPendingDeclarations(Definitions $definitions): void
	{
		foreach ($definitions->getCollections() as $name => $collection) {
			if ($collection->hasPendingOperationDeclarations()) {
				throw new LogicException(sprintf(
					"Collection '%s' registered policy() or behavior declarations after the beforeGenerate() compilation phase.",
					$name,
				));
			}
		}
	}

	/**
	 * @param class-string $expectedBase
	 */
	private static function assertConcreteClass(string $class, string $expectedBase, string $messageTemplate): void
	{
		if (trim($class) === '' || ! is_a($class, $expectedBase, true) || (new ReflectionClass($class))->isAbstract()) {
			throw new InvalidArgumentException(sprintf($messageTemplate, $class));
		}
	}
}
