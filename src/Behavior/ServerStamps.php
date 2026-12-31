<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\Origin;

/** @internal */
trait ServerStamps
{
	private function applyStamps(Command $command, Enrichment $scope, string $createdField, string $updatedField): void
	{
		if ($command->kind === ChangeOperation::Delete) {
			return;
		}

		$collection = $command->getCollection();
		$gateway = $scope->getRuntime()->getGateway();
		$values = $this->stamps(
			$command->kind === ChangeOperation::Create,
			array_key_exists($createdField, $command->getAuthorizedValues())
				|| $command->values->has($createdField),
			$scope->getUser(),
		);
		foreach ([$createdField, $updatedField] as $field) {
			if (array_key_exists($field, $values)) {
				$command->values->set($field, $gateway->to(
					PhpRepresentation::class,
					$values[$field],
					StorageRepresentation::class,
					LeafNodeResolution::fromField($collection->getFields()->get($field)),
				), Origin::Behavior);
			}
		}
	}
}
