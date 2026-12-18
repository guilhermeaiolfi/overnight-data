<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Registry;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Support\ServiceResolverInterface;
use WeakMap;

/** @internal Shared configuration. Mutable operation state belongs to each individual read or flush. */
final readonly class Execution
{
	/** @var WeakMap<Registry, bool> */
	private WeakMap $active;
	public BehaviorResolver $behaviors;
	public PolicyResolver $policies;
	public PolicyGate $gate;
	public QueryScopePlanner $planner;

	/** @param list<class-string>|null $disabled */
	public function __construct(
		public ServiceResolverInterface $services,
		public mixed $user = null,
		public bool $authorize = false,
		public ?array $disabled = [],
		public ?WriteValidatorInterface $validator = null,
		public bool $validateDraft = false,
		?BehaviorResolver $behaviors = null,
	) {
		$this->active = new WeakMap();
		$this->behaviors = $behaviors === null
			? new BehaviorResolver($services, $disabled)
			: $behaviors->derive($services, $disabled);
		$this->policies = new PolicyResolver($services);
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
		if ($this->behaviors->hasActiveRuntimeBehaviors($registry)) {
			return true;
		}
		if (isset($this->active[$registry])) {
			return $this->active[$registry];
		}
		// Registries are sealed before execution. A nested source can have its own scope.
		if ($registry->getMetadata(DefinitionMetadata::REGISTRY_BEHAVIORS, []) !== []) {
			return $this->active[$registry] = true;
		}
		foreach ($registry->getCollections() as $collection) {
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
