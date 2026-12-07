<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Record\RecordSnapshot;

/**
 * Lowers record lifecycle and dirty field changes in a ChangeSet into RowEffects.
 *
 * @internal
 */
final class RecordPersistencePlanner
{
	/**
	 * @return iterable<RowEffect>
	 */
	public function plan(RecordSnapshot $record): iterable
	{
		if ($record->isNew()) {
			yield RowEffect::insert($record, $record->getValues());

			return;
		}

		if ($record->isClean()) {
			return;
		}

		if ($record->isDirty()) {
			$dirty = $record->getDirtyValues();
			if ($dirty !== []) {
				yield RowEffect::update($record, $dirty);
			}

			return;
		}

		if ($record->isRemoved() && $record->hasKey()) {
			yield RowEffect::delete($record);
		}
	}
}
