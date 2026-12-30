<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\Origin;

/** @internal */
trait RegistersServerStamps
{
	/**
	 * @param Closure(bool, bool, mixed): array<string, mixed> $stamps
	 */
	private function registerStamps(
		HooksInterface $hooks,
		CollectionInterface $collection,
		string $createdField,
		string $updatedField,
		Closure $stamps,
		mixed $user,
		ConversionGateway $gateway,
	): void {
		$hooks->on(CommandHook::Enrich, static function (Command $command) use ($createdField, $updatedField, $stamps, $user, $collection, $gateway): void {
			if ($command->kind === ChangeOperation::Delete) {
				return;
			}

			$values = $stamps(
				$command->kind === ChangeOperation::Create,
				array_key_exists($createdField, $command->getAuthorizedValues())
					|| $command->values->has($createdField),
				$user,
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
		});
	}
}
