<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Support\ServiceResolverInterface;

/**
 * Maintains server-owned `created_by` and `updated_by` actor fields on inserts and updates.
 */
final class Blameable extends Behavior implements WriteBehaviorInterface
{
	use RegistersServerStamps;

	public function __construct(private readonly ActorId $actors)
	{
	}

	public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
	{
		$type = $options['type'] ?? 'int';
		if (! is_string($type) || trim($type) === '') {
			throw new InvalidArgumentException('Blameable type must be a non-empty string.');
		}

		$collection->field('created_by', $type)->nullable(true);
		$collection->field('updated_by', $type)->nullable(true);
	}

	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$this->registerStamps($hooks, $collection, 'created_by', 'updated_by', $this->stamps(...), $user, $runtime->getGateway());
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
