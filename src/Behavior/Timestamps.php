<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Policy\Exception\AccessDeniedException;

/**
 * Maintains server-owned `created_at` and `updated_at` datetime fields on inserts and updates.
 */
final class Timestamps extends Behavior
{
	public function __construct(private readonly Clock $clock)
	{
	}

	public function define(Collection $collection, array $options): void
	{
		$collection->field('created_at', 'datetime');
		$collection->field('updated_at', 'datetime');
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		if ($effect->operation === RowEffectOperation::Delete) {
			return;
		}

		$now = $this->clock->now();
		$values = ['updated_at' => $now];
		if ($effect->operation === RowEffectOperation::Insert) {
			$values['created_at'] = $now;
		} elseif (array_key_exists('created_at', $effect->values)) {
			throw AccessDeniedException::forUser($context->user);
		}

		$draft->replace($id, $effect->withValues($values));
	}
}
