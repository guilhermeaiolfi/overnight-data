<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Behavior\BehaviorInterface;
use ON\Data\ORM\Execution\Outcome;

/**
 * Registro de hooks por coleção (delega para o HookRegistry da sessão/escopo).
 */
final class CollectionHooks implements HooksInterface
{
	public function __construct(
		private readonly HookRegistry $registry,
		private readonly string $collectionName,
	) {
	}

	/** @param Closure(Outcome, AfterExecution): mixed $handler */
	public function afterDelete(Closure $handler): DeleteHook
	{
		return $this->registry->addDeleteHook($this->collectionName, $handler);
	}

	public function on(HookPointInterface $point, Closure $handler): static
	{
		$this->registry->addCollectionHandler($this->collectionName, $point, $handler);

		return $this;
	}

	public function use(BehaviorInterface $behavior): static
	{
		$behavior->register($this);

		return $this;
	}
}
