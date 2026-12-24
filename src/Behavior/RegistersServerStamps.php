<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Hooks;
use ON\Data\ORM\Planning\Command;
use function ON\Data\ORM\Support\collectionFieldColumn;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\Origin;

/** @internal */
trait RegistersServerStamps
{
	/**
	 * @param Closure(bool, bool, mixed): array<string, mixed> $stamps
	 */
	private function registerStamps(
		Hooks $hooks,
		CollectionInterface $collection,
		string $createdField,
		string $updatedField,
		Closure $stamps,
		mixed $user,
	): void {
		$createdColumn = collectionFieldColumn($collection, $createdField);
		$updatedColumn = collectionFieldColumn($collection, $updatedField);

		$hooks->on(CommandHook::Enrich, static function (Command $command) use ($createdField, $createdColumn, $updatedField, $updatedColumn, $stamps, $user): void {
			if ($command->kind === ChangeOperation::Delete) {
				return;
			}

			$values = $stamps(
				$command->kind === ChangeOperation::Create,
				array_key_exists($createdColumn, $command->authorizedValues())
					|| $command->values->has($createdColumn) || $command->values->has($createdField),
				$user,
			);
			foreach ([$createdField => $createdColumn, $updatedField => $updatedColumn] as $field => $column) {
				if (array_key_exists($field, $values)) {
					if ($field !== $column && $command->values->has($field)) {
						$command->values->set($field, $values[$field], Origin::Behavior);
					}
					$command->values->set($column, $values[$field], Origin::Behavior);
				}
			}
		});
	}
}
