<?php

declare(strict_types=1);

namespace ON\Data\Definition\Build;

use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorSet;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\CollectionHook;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\CollectionContributorInterface;
use ON\Data\Policy\CollectionPolicyInterface;
use ReflectionClass;

/**
 * Materializes declarations on the detached graph and runs each definition hook once.
 *
 * @internal
 */
final class OperationDefinitionCompiler
{
	/** @var array<class-string<Behavior>, array<string, mixed>> */
	private array $registryBehaviors = [];

	/** @var list<array{behavior: class-string<Behavior>, options: array<string, mixed>, only: list<string>, except: list<string>}> */
	private array $globals = [];

	/** @var array<string, array<class-string<Behavior>, array<string, mixed>>> */
	private array $collections = [];

	public function beforeGenerate(DefinitionBuildContext $context): void
	{
		$definitions = $context->getDefinitions();
		// Registry hooks can register other hooks or remove a pending registration.
		$defined = [];
		while (true) {
			$pending = $definitions->getPendingRegistryBehaviors();
			$next = array_key_first(array_diff_key($pending, $defined));
			if ($next === null) {
				break;
			}

			$defined[$next] = $pending[$next];
			$next::define($definitions, null, $pending[$next]);
		}

		foreach ($pending as $class => $options) {
			if ($defined[$class] !== $options) {
				throw new LogicException("Registry behavior '{$class}' changed options after define().");
			}
		}
		$this->registryBehaviors = $pending;
		$this->globals = $definitions->getPendingGlobalBehaviors();
		if ($pending !== []) {
			$definitions->metadata(DefinitionMetadata::REGISTRY_BEHAVIORS, $pending);
		}

		// Filtered defaults override registry-provided defaults in either declaration order.
		foreach ($this->globals as $rule) {
			$definitions->on(CollectionHook::Define, static function (Collection $collection) use ($rule): void {
				$name = $collection->getName();
				if (! $collection->isHidden() && ! $collection->isGenerated()
					&& ($rule['only'] === [] || in_array($name, $rule['only'], true))
					&& ! in_array($name, $rule['except'], true)) {
					$collection->use($rule['behavior'], $rule['options']);
				}
			});
		}
		$hooks = $definitions->beginCollections();
		$contributed = [];
		// A behavior may create a collection or add a behavior to an earlier collection.
		do {
			$changed = false;
			foreach ($definitions->getCollections() as $name => $collection) {
				if (isset($this->collections[$name]) && ! $collection->hasPendingOperationDeclarations()) {
					continue;
				}
				$this->defineCollection($collection, $hooks);
				$changed = true;
			}
			if ($changed) {
				continue;
			}

			// Let explicit declarations from behaviors win before creating internal collections.
			foreach ($context->getCollections() as $collection) {
				foreach ($collection->getRelations() as $relation) {
					if ($relation instanceof CollectionContributorInterface && ! isset($contributed[spl_object_id($relation)])) {
						$contributed[spl_object_id($relation)] = true;
						$relation->contributeCollections($context);
						$changed = true;
					}
				}
			}
		} while ($changed);
	}

	private function defineCollection(Collection $collection, array $hooks): void
	{
		$name = $collection->getName();
		$pending = $collection->consumePendingOperationDeclarations();
		if ($hooks !== [] && ! isset($this->collections[$name])) {
			// Declarations made directly on the collection take precedence over defaults.
			foreach ($hooks as $hook) {
				$hook($collection);
			}
			$defaults = $collection->consumePendingOperationDeclarations();
			$pending['policy'] ??= $defaults['policy'];
			$pending['overrides'] = array_replace($defaults['overrides'], $pending['overrides']);
		}
		$policy = $pending['policy'];
		if ($policy !== null) {
			if (! is_a($policy, CollectionPolicyInterface::class, true) || (new ReflectionClass($policy))->isAbstract()) {
				throw new InvalidArgumentException("Invalid policy for '{$name}'.");
			}
			$collection->metadata(DefinitionMetadata::POLICY, $policy);
		}

		$previous = $this->collections[$name] ?? [];
		$merged = array_replace($previous, $pending['overrides']);
		$behaviors = BehaviorSet::registrations(
			array_filter($merged, static fn ($options): bool => $options !== null),
		);
		foreach ($previous as $class => $options) {
			if (($behaviors[$class] ?? null) !== $options) {
				throw new LogicException("Behavior '{$class}' on '{$name}' changed after define().");
			}
		}

		$this->collections[$name] = $behaviors;
		if ($behaviors !== []) {
			$collection->metadata(DefinitionMetadata::BEHAVIORS, $behaviors);
		}
		foreach (array_diff_key($behaviors, $previous) as $class => $options) {
			BehaviorSet::validateCollection($class, $this->registryBehaviors);
			$class::define($collection->getDefinitions(), $collection, $options);
		}
	}

	public function afterGenerate(Definitions $definitions): void
	{
		$this->assertDeclarationsFinal($definitions);
		foreach ($definitions->getCollections() as $name => $collection) {
			foreach ($this->collections[$name] as $class => $options) {
				$class::validate($definitions, $collection, $options);
			}
		}

		foreach ($this->registryBehaviors as $class => $options) {
			$class::validate($definitions, null, $options);
		}
		$this->assertDeclarationsFinal($definitions);
	}

	private function assertDeclarationsFinal(Definitions $definitions): void
	{
		if ($definitions->getPendingRegistryBehaviors() !== $this->registryBehaviors
			|| $definitions->getPendingGlobalBehaviors() !== $this->globals
			|| $definitions->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS, []) !== $this->registryBehaviors) {
			throw new LogicException('Register global and registry behaviors before collection hooks run.');
		}

		foreach ($definitions->getCollections() as $name => $collection) {
			if ($collection->hasPendingOperationDeclarations()
				|| $collection->getMetadata(DefinitionMetadata::BEHAVIORS, []) !== ($this->collections[$name] ?? null)) {
				throw new LogicException("Declare '{$name}' and its behaviors before relation generation.");
			}
		}
	}
}
