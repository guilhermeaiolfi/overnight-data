<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\ValueRef;

final class CommandPlanner
{
	public function __construct(
		private readonly FieldGeneratorApplier $fieldGenerators = new FieldGeneratorApplier(),
	) {
	}

	public function plan(RecordState $record, ?ExpectedAffectedRows $deleteExpectation = null): ?CommandInterface
	{
		$record->resolveValueRefs();

		if ($record->isNew()) {
			$this->fieldGenerators->apply($record, When::INSERT);
			$values = $this->valuesForInsert($record);

			return new InsertCommand($record->getCollection(), $values);
		}

		if ($record->isClean()) {
			return null;
		}

		if ($record->isDirty()) {
			return $this->planDirty($record);
		}

		if ($record->isRemoved()) {
			$identity = $this->writeIdentity($record);
			if ($identity !== []) {
				return new DeleteCommand($record->getCollection(), $identity, $deleteExpectation);
			}

			return null;
		}

		return null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function valuesForInsert(RecordState $record): array
	{
		$values = $record->getValues();
		$collection = $record->getCollection();

		foreach ($collection->getFields() as $field) {
			if (! $field->isDatabaseGenerated() || ! $field->isGeneratedWhen(When::INSERT)) {
				continue;
			}

			$fieldName = $field->getName();
			if (array_key_exists($fieldName, $values) && $values[$fieldName] === null) {
				unset($values[$fieldName]);
			}
		}

		return $values;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function valuesForUpdate(RecordState $record): array
	{
		$changes = $record->getDirtyValues();
		$collection = $record->getCollection();

		foreach ($collection->getFields() as $field) {
			if (! $field->isDatabaseGenerated() || ! $field->isGeneratedWhen(When::UPDATE)) {
				continue;
			}

			unset($changes[$field->getName()]);
		}

		return $changes;
	}

	private function planDirty(RecordState $record): ?UpdateCommand
	{
		$this->fieldGenerators->apply($record, When::UPDATE);
		$changes = $this->valuesForUpdate($record);

		if ($changes === []) {
			return null;
		}

		$identity = $this->writeIdentity($record);
		if ($identity === []) {
			throw new InvalidCommandException(sprintf(
				"Dirty record for collection '%s' cannot be planned without a key.",
				$record->getCollection()->getName(),
			));
		}

		return new UpdateCommand($record->getCollection(), $identity, $changes);
	}

	/** @return array<string, mixed> */
	private function writeIdentity(RecordState $record): array
	{
		return array_map(
			static fn (mixed $value): mixed => $value instanceof ValueRef && $value->isResolved() ? $value->resolve() : $value,
			$record->getWriteIdentity(),
		);
	}
}
