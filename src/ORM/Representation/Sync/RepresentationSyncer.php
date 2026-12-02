<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Exception\SyncException;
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
		$states = $representations;
		$targetOwnerHashes = null;
		if ($representation !== null) {
			$state = $representations->get($representation);
			if (! $state instanceof RepresentationState) {
				throw new SyncException('Cannot synchronize an untracked representation object.');
			}

			$states = new WeakMap();
			$states[$representation] = $state;
			$targetOwnerHashes = [];
			foreach ($state->getUniqueRecords() as $record) {
				$targetOwnerHashes[$record->getStateHash()] = true;
			}
		}

		$operation = new RepresentationReader($this->gateway);
		$syncPlans = $this->scalarSynchronizer->sync($states, $operation);
		$relationChanges = [];
		foreach ($context->getRelations()->getChanged() as $change) {
			if ($targetOwnerHashes === null || isset($targetOwnerHashes[$change->getOwner()->getStateHash()])) {
				$relationChanges[] = $change;
			}
		}

		return new SyncResult($syncPlans, $relationChanges);
	}
}
