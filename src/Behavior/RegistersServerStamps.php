<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use ON\Data\Definition\Collection\CollectionInterface;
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
	): void {
		$hooks->on(CommandHook::Enrich, static function (Command $command) use ($createdField, $updatedField, $stamps, $user): void {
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
					$command->values->set($field, $values[$field], Origin::Behavior);
				}
			}
		});
	}
}
