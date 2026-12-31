<?php

declare(strict_types=1);

namespace ON\Data\Definition\Build;

use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorHandlers;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\CollectionContributorInterface;
use ON\Data\Policy\CollectionPolicyInterface;
use ON\Data\Support\ServiceResolverInterface;
use ReflectionClass;

/**
 * Materializes declarations on the detached graph and runs each definition hook once.
 *
 * @internal
 */
final class OperationDefinitionCompiler
{
	private readonly BehaviorHandlers $handlers;

	/** @var array<class-string<RegistryBehavior>, array<string, mixed>> */
	private array $registryBehaviors = [];

	/** @var list<array{behavior: class-string<Behavior>, options: array<string, mixed>, only: list<string>, except: list<string>}> */
	private array $globals = [];

	/** @var array<string, array<class-string<Behavior>, array<string, mixed>>> */
	private array $collections = [];

	public function __construct(ServiceResolverInterface $services)
	{
		$this->handlers = new BehaviorHandlers($services);
	}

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
			$this->handlers->get($next)->define($definitions, $pending[$next]);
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

		$contributed = [];
		// A behavior may create a collection or add a behavior to an earlier collection.
		do {
			$changed = false;
			foreach ($definitions->getCollections() as $name => $collection) {
				if (isset($this->collections[$name]) && ! $collection->hasPendingOperationDeclarations()) {
					continue;
				}
				$this->defineCollection($collection);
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

	private function defineCollection(Collection $collection): void
	{
		$name = $collection->getName();
		$pending = $collection->consumePendingOperationDeclarations();
		$policy = $pending['policy'];
		if ($policy !== null) {
			if (! is_a($policy, CollectionPolicyInterface::class, true) || (new ReflectionClass($policy))->isAbstract()) {
				throw new InvalidArgumentException("Invalid policy for '{$name}'.");
			}
			$collection->metadata(DefinitionMetadata::POLICY, $policy);
		}

		$previous = $this->collections[$name] ?? [];
		$defaults = $this->collections[$name] ?? $this->globalsFor($collection);
		$merged = array_replace($defaults, $pending['overrides']);
		$behaviors = BehaviorHandlers::registrations(
			array_filter($merged, static fn ($options): bool => $options !== null),
			Behavior::class,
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
			$this->handlers->get($class::getDefinitionClass())->define($collection, $options);
		}
	}

	public function afterGenerate(Definitions $definitions): void
	{
		$this->assertDeclarationsFinal($definitions);
		foreach ($definitions->getCollections() as $name => $collection) {
			foreach ($this->collections[$name] as $class => $options) {
				$this->handlers->get($class::getDefinitionClass())->validate($collection, $options);
			}
		}

		foreach ($this->registryBehaviors as $class => $options) {
			$this->handlers->get($class)->afterDefine($definitions, $options);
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

	/** @return array<class-string<Behavior>, array<string, mixed>> */
	private function globalsFor(Collection $collection): array
	{
		if ($collection->isHidden() || $collection->isGenerated()) {
			return [];
		}

		$name = $collection->getName();
		$globals = [];
		foreach ($this->globals as $rule) {
			if (($rule['only'] === [] || in_array($name, $rule['only'], true))
				&& ! in_array($name, $rule['except'], true)) {
				$globals[$rule['behavior']] = $rule['options'];
			}
		}

		return $globals;
	}
}
