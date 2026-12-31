<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\Definition\Collection\Collection;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Planning\Command;
use ON\Data\Policy\Exception\AccessDeniedException;

/**
 * Maintains server-owned `created_at` and `updated_at` datetime fields on inserts and updates.
 */
final class Timestamps extends Behavior
{
	use AppliesToCollections;

	use ServerStamps;

	public function __construct(private readonly Clock $clock)
	{
	}

	private static function defineCollection(Collection $collection, array $options): void
	{
		$collection->field('created_at', 'datetime');
		$collection->field('updated_at', 'datetime');
	}

	#[On(CommandHook::Enrich)]
	public function enrich(Command $command, Enrichment $scope): void
	{
		$this->applyStamps($command, $scope, 'created_at', 'updated_at');
	}

	/** @return array<string, mixed> */
	private function stamps(bool $insert, bool $hasCreated, mixed $user): array
	{
		if (! $insert && $hasCreated) {
			throw AccessDeniedException::forUser($user);
		}

		$value = $this->clock->now();
		$values = ['updated_at' => $value];
		if ($insert) {
			$values['created_at'] = $value;
		}

		return $values;
	}
}
