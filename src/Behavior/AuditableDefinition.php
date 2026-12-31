<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\Definition\Collection\Collection;

final class AuditableDefinition extends BehaviorDefinition
{
	public const string LOG_COLLECTION = 'audit_logs';

	public function define(Collection $collection, array $options): void
	{
		if (! is_bool($options['failSilently'] ?? true)) {
			throw new InvalidArgumentException('Auditable failSilently must be a boolean.');
		}
		if ($collection->getName() === self::LOG_COLLECTION) {
			throw new InvalidArgumentException('The audit log cannot audit itself.');
		}

		$definitions = $collection->getDefinitions();
		if (! $definitions->hasCollection(self::LOG_COLLECTION)) {
			$definitions->collection(self::LOG_COLLECTION)->hidden(true)->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('collection', 'string')->end()
				->field('record_id', 'text')->nullable(true)->end()
				->field('action', 'string')->end()
				->field('actor_id', 'string')->nullable(true)->end()
				->field('created_at', 'datetime')->end();
		}
	}
}
