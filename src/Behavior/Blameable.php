<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Planning\Command;
use ON\Data\Policy\Exception\AccessDeniedException;

/**
 * Maintains server-owned `created_by` and `updated_by` actor fields on inserts and updates.
 */
final class Blameable extends Behavior
{
	use AppliesToCollections;

	use ServerStamps;

	public function __construct(private readonly ActorId $actors)
	{
	}

	private static function defineCollection(Collection $collection, array $options): void
	{
		$type = $options['type'] ?? 'int';
		if (! is_string($type) || trim($type) === '') {
			throw new InvalidArgumentException('Blameable type must be a non-empty string.');
		}

		$collection->field('created_by', $type)->nullable(true);
		$collection->field('updated_by', $type)->nullable(true);
	}

	#[On(CommandHook::Enrich)]
	public function enrich(Command $command, Enrichment $scope): void
	{
		$this->applyStamps($command, $scope, 'created_by', 'updated_by');
	}

	/** @return array<string, mixed> */
	private function stamps(bool $insert, bool $hasCreated, mixed $user): array
	{
		if (! $insert && $hasCreated) {
			throw AccessDeniedException::forUser($user);
		}

		$value = $this->actors->resolve($user);
		$values = ['updated_by' => $value];
		if ($insert) {
			$values['created_by'] = $value;
		}

		return $values;
	}
}
