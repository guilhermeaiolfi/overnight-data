<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Behavior\Behavior;

/**
 * Registro de hooks por coleção (delega para o HookRegistry da sessão/escopo).
 */
final class CollectionHooks implements Hooks
{
	public function __construct(
		private readonly HookRegistry $registry,
		private readonly string $collectionName,
	) {
	}

	public function on(HookPoint $point, Closure $handler): static
	{
		$this->registry->addCollectionHandler($this->collectionName, $point, $handler);

		return $this;
	}

	public function use(Behavior $behavior): static
	{
		$behavior->register($this);

		return $this;
	}
}
