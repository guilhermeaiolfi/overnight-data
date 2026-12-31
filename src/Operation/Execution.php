<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use ON\Data\Behavior\BehaviorBundleInterface;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\BehaviorSet;
use ON\Data\Behavior\DefaultBehaviors;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Registry;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Support\SimpleContainer;
use Psr\Container\ContainerInterface;
use WeakMap;

/** @internal Shared configuration. Mutable operation state belongs to each individual read or flush. */
final readonly class Execution
{
	/** @var WeakMap<Registry, bool> */
	private WeakMap $active;
	public ContainerInterface $container;
	public BehaviorResolver $behaviors;
	public PolicyResolver $policies;
	public PolicyGate $gate;
	public QueryScopePlanner $planner;

	/** @param list<class-string>|null $disabled */
	public function __construct(
		?ContainerInterface $container = null,
		public mixed $user = null,
		public bool $authorize = false,
		public ?array $disabled = [],
		BehaviorSet|BehaviorBundleInterface|null $behaviors = null,
	) {
		$this->container = $container ?? new SimpleContainer();
		$this->active = new WeakMap();
		if (! $behaviors instanceof BehaviorSet) {
			$defaults = BehaviorSet::from(new DefaultBehaviors());
			$behaviors = $behaviors === null ? $defaults : $defaults->with($behaviors);
		}
		$this->behaviors = new BehaviorResolver($this->container, $disabled, $behaviors, $authorize);
		$this->policies = new PolicyResolver($this->container);
		$this->gate = new PolicyGate($this->policies);
		$this->planner = new QueryScopePlanner($this->behaviors, $this->policies);
	}

	public function appliesTo(Registry $registry): bool
	{
		if ($this->authorize) {
			return true;
		}
		if ($this->disabled === null) {
			return false;
		}
		if (isset($this->active[$registry])) {
			return $this->active[$registry];
		}
		if ($this->behaviors->hasActiveRuntimeBehaviors($registry)) {
			return $this->active[$registry] = true;
		}
		// Registries are sealed before execution. A nested source can have its own scope.
		if ($registry->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS, []) !== []) {
			return $this->active[$registry] = true;
		}
		foreach ($registry->allCollections() as $collection) {
			if ($collection->getMetadata(DefinitionMetadata::BEHAVIORS, []) !== []) {
				return $this->active[$registry] = true;
			}
		}

		return $this->active[$registry] = false;
	}

	public function authorize(OperationContext $context): void
	{
		if ($this->authorize) {
			$this->gate->authorize($context);
		}
	}
}
