<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use ON\Data\Record\ReadBatch;
use RuntimeException;

/**
 * In-memory record holder for one loaded row during fetch assembly.
 *
 * Keeps scalar values separate from attached child relations so field names
 * never collide with relation container names and shared targets (e.g. BelongsTo
 * or M2M) can be referenced by multiple parents without PHP `&` references.
 *
 * @phpstan-type ChildValue ResultRecord|ResultOccurrence|list<ResultRecord|ResultOccurrence>|null
 */
final class ResultRecord
{
	public function __construct(
		private array $values,
		public readonly ?array $projection = null,
		private ?ReadBatch $batch = null,
		public readonly int $slot = 0,
	) {
	}

	/** @internal Keep projection-only columns local to this placement. */
	public function mergeProjection(array $extras): void
	{
		self::mergeValues($this->values, $extras);
	}

	/** @internal */
	public static function mergeValues(array &$known, array $extras): void
	{
		foreach ($extras as $field => $value) {
			if (array_key_exists($field, $known) && $known[$field] !== $value && ! (is_object($value) && is_object($known[$field]) && $known[$field] == $value)) {
				throw new RuntimeException("Fetched projections disagree on '{$field}'.");
			}
			$known[$field] = $value;
		}
	}

	/** @return array<string, mixed> */
	public function fields(): array
	{
		return $this->batch?->fields($this->slot) ?? $this->values;
	}

	public function values(): array
	{
		if ($this->batch === null) {
			return $this->values;
		}
		$fields = $this->batch->fields($this->slot);

		return $this->values === [] ? $fields : $fields + $this->values;
	}
}
