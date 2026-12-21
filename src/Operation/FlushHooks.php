<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushPlan;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Session;
use Throwable;

/**
 * @internal One set of participants per flush. Row callbacks use their own
 * operation, while batch callbacks receive the first participating context.
 */
final class FlushHooks
{
	/** @var array<int, array{RegistryBehavior, OperationContext, array<string, mixed>}> */
	private array $registry = [];
	/** @var array<int, array{Behavior, OperationContext, array<string, array<string, mixed>>}> */
	private array $collections = [];
	/** @var array<int, list<array{Behavior|RegistryBehavior, array<string, mixed>}>> */
	private array $rows = [];
	/** @var array<int, true> */
	private array $started = [];

	public function __construct(private readonly BehaviorResolver $behaviors)
	{
	}

	/** @param iterable<CollectionInterface> $collections */
	public function register(OperationContext $context, iterable $collections): void
	{
		foreach ($collections as $collection) {
			$this->handlers($context, $collection);
		}
	}

	public function hasParticipants(): bool
	{
		return $this->registry !== [] || $this->collections !== [];
	}

	public function beforeFlush(Session $session): void
	{
		foreach ($this->registry + $this->collections as $id => [$handler, $context, $options]) {
			$this->started[$id] = true;
			$handler->beforeFlush($session, $context, $options);
		}
	}

	public function planOperation(FlushPlan $plan, RecordSnapshot $record, OperationContext $context): void
	{
		foreach ($this->handlers($context, $record->getCollection()) as [$handler, $options]) {
			$this->started[spl_object_id($handler)] = true;
			$handler->planOperation($plan, $record, $context, $options);
		}
	}

	public function transformWrite(FlushPlan $plan, int $id, OperationContext $context): void
	{
		$collection = $plan->get($id)->collection;
		foreach ($this->handlers($context, $collection) as [$handler, $options]) {
			if (! $plan->has($id)) {
				break;
			}
			$this->started[spl_object_id($handler)] = true;
			$handler->transform($plan, $id, $context, $options);
		}
	}

	public function beforeWrite(ExecutedWrite $write, OperationContext $context): void
	{
		foreach ($this->handlers($context, $write->collection) as [$handler, $options]) {
			$this->started[spl_object_id($handler)] = true;
			$handler->beforeCommit($write, $context, $options);
		}
	}

	public function afterWrite(ExecutedWrite $write, OperationContext $context): void
	{
		foreach ($this->handlers($context, $write->collection) as [$handler, $options]) {
			$handler->afterCommit($write, $context, $options);
		}
	}

	public function afterCommit(FlushResult $result): void
	{
		// A transformer may have removed every write after handlers staged resources.
		foreach ($this->registry + $this->collections as [$handler, $context, $options]) {
			$handler->afterFlushCommit($result, $context, $options);
		}
	}

	public function afterRollback(Throwable $exception): void
	{
		$participants = $this->registry + $this->collections;
		foreach (array_reverse(array_keys($this->started)) as $id) {
			[$handler, $context, $options] = $participants[$id];

			try {
				$handler->afterFlushRollback($exception, $context, $options);
			} catch (Throwable) {
				// Cleanup errors must never mask the primary flush failure.
			}
		}
	}

	/** @return list<array{Behavior|RegistryBehavior, array<string, mixed>}> */
	private function handlers(OperationContext $context, CollectionInterface $collection): array
	{
		$key = spl_object_id($collection);
		if (isset($this->rows[$key])) {
			return $this->rows[$key];
		}
		$registry = $this->behaviors->forRegistry($collection->getRegistry(), $context);
		$handlers = $this->behaviors->forCollection($collection, $context);
		foreach ($registry as [$handler, $options]) {
			$this->registry[spl_object_id($handler)] ??= [$handler, $context, $options];
		}
		foreach ($handlers as [$handler, $options]) {
			$id = spl_object_id($handler);
			$this->collections[$id] ??= [$handler, $context, []];
			$this->collections[$id][2][$collection->getName()] = $options;
		}

		return $this->rows[$key] = [...$registry, ...$handlers];
	}
}
