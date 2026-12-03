<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;

final class CommandValueResolver
{
	public function resolve(CommandInterface $command): bool
	{
		return $command instanceof RowCommand && $command->resolveValueRefs();
	}

	public function hasUnresolvedValueRefs(CommandInterface $command): bool
	{
		return $this->firstUnresolvedValueRef($command) !== null;
	}

	public function assertReady(CommandInterface $command): void
	{
		if (! $command instanceof RowCommand) {
			return;
		}
		$command->resolveValueRefs();
		$unresolved = $this->firstUnresolvedValueRef($command);

		if ($unresolved === null) {
			return;
		}

		[$slot, $field, ['record' => $source, 'field' => $sourceField]] = $unresolved;

		throw new InvalidCommandException(sprintf(
			"Cannot execute %s command: %s field '%s' references unresolved value '%s.%s' on record '%s'.",
			$command->operation,
			$slot,
			$field,
			$source->getCollection()->getName(),
			$sourceField,
			$source->getStateHash(),
		));
	}

	/**
	 * @return array{string, string, array{record: RecordState, field: string}}|null
	 */
	private function firstUnresolvedValueRef(CommandInterface $command): ?array
	{
		if (! $command instanceof RowCommand) {
			return null;
		}

		foreach ($command->getValueSlots() as $slot => $values) {
			foreach ($values as $field => $value) {
				if ($value instanceof ValueRef && ($sources = $value->getUnresolvedSources()) !== []) {
					return [$slot, (string) $field, $sources[0]];
				}
			}
		}

		return null;
	}
}
