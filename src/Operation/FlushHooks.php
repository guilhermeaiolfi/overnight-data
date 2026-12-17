<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use Closure;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use Throwable;

/**
 * Coordinates registry and collection behavior persistence hooks across a single flush
 * using the explicit root {@see OperationContext} to preserve handler instance identity.
 */
final class FlushHooks
{
	private readonly OperationContext $context;

	/** @var array<int, array{handler: Behavior, registrations: array<string, array<string, mixed>>}> */
	private array $participating = [];

	/** @var list<array{handler: RegistryBehavior, options: array<string, mixed>}> */
	private array $registryParticipating = [];

	private bool $registryResolved = false;

	public function __construct(
		private readonly BehaviorResolver $behaviors,
		private readonly WriteScopePlan $plan,
	) {
		$this->context = $plan->context;
	}

	/** @param list<CollectionInterface> $collections */
	public function beforeFlush(Session $session, array $collections): void
	{
		foreach ($this->registryParticipants() as $participant) {
			$participant['handler']->beforeFlush($session, $this->context, $participant['options']);
		}

		/** @var array<int, array{handler: Behavior, registrations: array<string, array<string, mixed>>}> $participants */
		$participants = [];
		$this->registerCollection($participants, $this->context->collection);
		foreach ($collections as $collection) {
			$this->registerCollection($participants, $collection);
		}

		foreach ($participants as $id => $participant) {
			$this->participating[$id] ??= [
				'handler' => $participant['handler'],
				'registrations' => [],
			];
			$this->participating[$id]['registrations'] = array_replace(
				$this->participating[$id]['registrations'],
				$participant['registrations'],
			);
			$participant['handler']->beforeFlush($session, $this->context, $participant['registrations']);
		}
	}

	public function transformWrite(FlushDraft $draft, int $id): void
	{
		$effect = $draft->get($id);
		$this->registerCollection($this->participating, $effect->collection);
		if ($effect->operation !== RowEffectOperation::Insert) {
			foreach ($this->plan->forEffect($effect) as $scope) {
				$effect = $effect->where($scope->condition($effect->getFieldSource()));
				$draft->replace($id, $effect);
			}
		}
		foreach ($this->registryParticipants() as $participant) {
			if (! $draft->has($id)) {
				break;
			}
			$participant['handler']->transform($draft, $id, $this->context, $participant['options']);
		}
		foreach ($this->behaviors->forCollection($effect->collection, $this->context) as [$handler, $options]) {
			if (! $draft->has($id)) {
				break;
			}
			$handler->transform($draft, $id, $this->context, $options);
		}
	}

	/** @param Closure(?string, ?string): bool $belongs */
	public function afterCommit(FlushResult $result, Closure $belongs): void
	{
		$executed = $result->getExecutedWrites();
		$registryParticipants = $this->registryParticipants();
		/** @var array<int, array{handler: Behavior, registrations: array<string, array<string, mixed>>}> $participants */
		$participants = [];
		$applied = false;

		foreach ($executed as $write) {
			if (! $belongs($write->record?->getStateHash(), $write->relationOwnerHash) || ! $write->wasApplied()) {
				continue;
			}
			$applied = true;
			foreach ($registryParticipants as $participant) {
				$participant['handler']->afterCommit($write, $this->context, $participant['options']);
			}
			$collectionName = $write->collection->getName();
			foreach ($this->behaviors->forCollection($write->collection, $this->context) as [$handler, $options]) {
				$handler->afterCommit($write, $this->context, $options);
				$id = spl_object_id($handler);
				$participants[$id] ??= ['handler' => $handler, 'registrations' => []];
				$participants[$id]['registrations'][$collectionName] = $options;
			}
		}

		if (! $applied && $executed === []) {
			return;
		}

		foreach ($this->participating as $id => $participant) {
			$participants[$id] ??= ['handler' => $participant['handler'], 'registrations' => []];
			foreach ($participant['registrations'] as $collectionName => $options) {
				$participants[$id]['registrations'][$collectionName] ??= $options;
			}
		}

		if ($applied) {
			$this->registerCollection($participants, $this->context->collection);

			$changeSet = $result->getChangeSet();
			foreach ($changeSet->getRelationChanges() as $change) {
				if (! $belongs($change->getOwner()->getStateHash(), null)) {
					continue;
				}
				$this->registerCollection($participants, $change->getOwner()->getCollection());
			}
			foreach ($this->context->recordParents as $parentHash) {
				$parent = $changeSet->getRecord($parentHash);
				if ($parent !== null) {
					$this->registerCollection($participants, $parent->getCollection());
				}
			}
		}

		foreach ($registryParticipants as $participant) {
			$participant['handler']->afterFlushCommit($result, $this->context, $participant['options']);
		}
		foreach ($participants as $participant) {
			$participant['handler']->afterFlushCommit($result, $this->context, $participant['registrations']);
		}
	}

	public function afterRollback(Throwable $exception): void
	{
		foreach (array_reverse($this->participating) as $participant) {
			try {
				$participant['handler']->afterFlushRollback($exception, $this->context, $participant['registrations']);
			} catch (Throwable) {
				// Cleanup errors must never mask the primary flush failure.
			}
		}

		foreach (array_reverse($this->registryParticipating) as $participant) {
			try {
				$participant['handler']->afterFlushRollback($exception, $this->context, $participant['options']);
			} catch (Throwable) {
				// Cleanup errors must never mask the primary flush failure.
			}
		}
	}

	/**
	 * @return list<array{handler: RegistryBehavior, options: array<string, mixed>}>
	 */
	private function registryParticipants(): array
	{
		if (! $this->registryResolved) {
			$this->registryResolved = true;
			foreach ($this->behaviors->forRegistry($this->context->collection->getRegistry(), $this->context) as [$handler, $options]) {
				$this->registryParticipating[] = ['handler' => $handler, 'options' => $options];
			}
		}

		return $this->registryParticipating;
	}

	/**
	 * @param array<int, array{handler: Behavior, registrations: array<string, array<string, mixed>>}> $participants
	 */
	private function registerCollection(array &$participants, CollectionInterface $collection): void
	{
		$name = $collection->getName();
		foreach ($this->behaviors->forCollection($collection, $this->context) as [$handler, $options]) {
			$id = spl_object_id($handler);
			$participants[$id] ??= ['handler' => $handler, 'registrations' => []];
			$participants[$id]['registrations'][$name] ??= $options;
		}
	}
}
