<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Policy\Exception\AccessDeniedException;

/**
 * Maintains server-owned `created_by` and `updated_by` actor fields on inserts and updates.
 */
final class Blameable extends Behavior
{
	public function __construct(private readonly ActorId $actors)
	{
	}

	public function define(Collection $collection, array $options): void
	{
		$type = $options['type'] ?? 'int';
		if (! is_string($type) || trim($type) === '') {
			throw new InvalidArgumentException('Blameable type must be a non-empty string.');
		}

		$collection->field('created_by', $type)->nullable(true);
		$collection->field('updated_by', $type)->nullable(true);
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		if ($effect->operation === RowEffectOperation::Delete) {
			return;
		}

		$actor = $this->actors->resolve($context->user);
		$values = ['updated_by' => $actor];
		if ($effect->operation === RowEffectOperation::Insert) {
			$values['created_by'] = $actor;
		} elseif (array_key_exists('created_by', $effect->values)) {
			throw AccessDeniedException::forUser($context->user);
		}

		$draft->replace($id, $effect->withValues($values));
	}
}
