<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Support\ServiceResolverInterface;

/**
 * Maintains server-owned `created_at` and `updated_at` datetime fields on inserts and updates.
 */
final class Timestamps extends Behavior implements WriteBehaviorInterface
{
	use RegistersServerStamps;

	public function __construct(private readonly Clock $clock)
	{
	}

	public static function define(Collection $collection, array $options, ServiceResolverInterface $services): void
	{
		$collection->field('created_at', 'datetime');
		$collection->field('updated_at', 'datetime');
	}

	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$this->registerStamps($hooks, $collection, 'created_at', 'updated_at', $this->stamps(...), $user, $runtime->getGateway());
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
