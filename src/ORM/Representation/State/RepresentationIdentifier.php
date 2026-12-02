<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\State;

use ON\Data\Key;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Representation\Sync\RepresentationReader;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationSchema;

/** Attaches supplied schemas and object graphs as clean existing references. */
final class RepresentationIdentifier
{
	public function attach(
		object $representation,
		RepresentationSchema $schema,
		Key $key,
		SessionContext $session,
		?RepresentationReader $reader = null,
	): void {
		if ($schema->getCollectionName() !== $key->getCollection()->getName()) {
			throw new StateException('Cannot identify representation with a schema for a different collection.');
		}

		$session->atomic(function () use ($representation, $schema, $key, $session, $reader): void {
			$visited = [];
			$this->attachObject($representation, $schema, $key, $session, $visited, $reader ?? new RepresentationReader());
		});
	}

	/** @param array<int, true> $visited */
	private function attachObject(
		object $representation,
		RepresentationSchema $schema,
		?Key $rootKey,
		SessionContext $session,
		array &$visited,
		RepresentationReader $operation,
	): void {
		$id = spl_object_id($representation);
		if (isset($visited[$id])) {
			return;
		}
		$visited[$id] = true;
		$reader = $operation->withObject($representation);

		$state = $session->getRepresentations()->get($representation);
		if ($state === null) {
			if ($schema->getSources() === [] && $schema->getRelations() === []) {
				throw new StateException('Cannot identify representation with an empty schema.');
			}
			$records = CleanSourceBinder::bind(
				$session->getRecords(),
				$schema,
				$reader->readPath(...),
				$rootKey,
				static fn (Key $boundKey): string => sprintf(
					"Cannot identify representation for collection '%s' because key '%s' is already tracked as removed.",
					$boundKey->getCollection()->getName(),
					$boundKey->getDebugString(),
				),
			);
			$state = RepresentationState::fromRecords($schema, $records);
			$session->attachRepresentation($representation, $state);
		}

		foreach ($state->getSchema()->getRelations() as $relation) {
			foreach ($reader->readRelatedObjects($relation, $this->relationError(...)) as $child) {
				$this->attachObject($child, $relation->getRelatedSchema(), null, $session, $visited, $operation);
			}
		}
	}

	private function relationError(string $message): StateException
	{
		return new StateException(rtrim($message, '.') . ' during graph identification.');
	}
}
