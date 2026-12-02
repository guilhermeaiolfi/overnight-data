<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\SessionContext;
use WeakMap;

final class RepresentationSyncer
{
	public function __construct(
		private ?ScalarRepresentationSynchronizer $scalarSynchronizer = null,
		private readonly ?ConversionGateway $gateway = null,
	) {
		$this->scalarSynchronizer ??= new ScalarRepresentationSynchronizer($gateway);
	}

	public function sync(
		SessionContext $context,
		?object $representation = null,
	): SyncResult {
		$representations = $context->getRepresentations();
		$relations = $context->getRelations();
		$states = $representations;
		$targetState = null;
		if ($representation !== null) {
			$targetState = $representations->get($representation);
			if (! $targetState instanceof RepresentationState) {
				throw new SyncException('Cannot synchronize an untracked representation object.');
			}

			$states = new WeakMap();
			$states[$representation] = $targetState;
		}

		$operation = new RepresentationReader($this->gateway);
		$syncPlans = $this->scalarSynchronizer->sync($states, $operation);
		$relationChanges = $relations->getChanged();
		if ($targetState !== null) {
			$ownerHashes = [];
			foreach ($targetState->getUniqueRecords() as $record) {
				$ownerHashes[$record->getStateHash()] = true;
			}
			$relationChanges = array_values(array_filter(
				$relationChanges,
				static fn (RelationStateInterface $change): bool => isset($ownerHashes[$change->getOwner()->getStateHash()]),
			));
		}

		return new SyncResult($syncPlans, $relationChanges);
	}
}
