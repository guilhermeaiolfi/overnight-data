<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use WeakMap;

/** @internal Prepares scalar publication using only values confirmed by this flush. */
final class ScalarReconciliation
{
	/** @var list<array{object, RepresentationState, string, mixed, mixed, ?RepresentationPath}> */
	private array $updates = [];

	/** @param WeakMap<object, array<string, mixed>> $observations */
	public function __construct(
		private readonly ConversionGateway $gateway,
		private readonly WeakMap $observations,
	) {
	}

	public function observeAdmitted(RepresentationStateStore $states): void
	{
		$reader = new RepresentationReader($this->gateway);
		foreach ($states as $object => $state) {
			if (! isset($this->observations[$object])) {
				$this->observations[$object] = $reader->readFields(
					$object,
					array_map(static fn ($field) => $field->getPath(), $state->getWritableFields()),
				);
			}
		}
	}

	/** @param list<ExecutedWrite> $writes */
	public function prepare(RepresentationStateStore $states, array $writes): void
	{
		$confirmed = $generated = [];
		foreach ($writes as $write) {
			$hash = $write->record?->getStateHash();
			if ($hash === null) {
				continue;
			}
			if (! $write->wasApplied() || $write->removesRecord) {
				unset($confirmed[$hash], $generated[$hash]);

				continue;
			}
			$confirmed[$hash] = array_replace($confirmed[$hash] ?? [], $write->values);
			$generated[$hash] = array_replace($generated[$hash] ?? [], $write->generatedValues);
		}
		if ($confirmed === []) {
			return;
		}

		$reader = new RepresentationReader($this->gateway);
		foreach ($states as $object => $state) {
			$observed = $this->observations[$object] ?? [];
			foreach ($state->getWritableFields() as $field) {
				$record = $state->getRecordForField($field);
				$hash = $record->getStateHash();
				$name = $field->getFieldName();
				if (! $field->isPublic() || ! array_key_exists($name, $confirmed[$hash] ?? [])) {
					continue;
				}
				$path = $field->getPath();
				$backfill = ! array_key_exists($path, $observed);
				if ($backfill && (! array_key_exists($name, $generated[$hash]) || $field->getCollection()->getField($name)?->isHidden())) {
					continue;
				}
				$value = $confirmed[$hash][$name];
				// A matching representation only needs its baseline advanced.
				$destination = $value;
				$slot = null;
				if ($backfill || $observed[$path] !== $value) {
					$slot = RepresentationPath::find($object, $path, $backfill);
					if ($slot === null) {
						continue;
					}
					$destination = $slot->convert($value);
					if ((! $backfill && $observed[$path] === $destination)
						|| ! $this->unchanged($observed, $reader->readFields($object, [$path]), $path)) {
						$slot = null;
					} else {
						$slot->assertWritable();
					}
				}
				$this->updates[] = [$object, $state, $path, $value, $destination, $slot];
			}
		}
	}

	public function publish(): void
	{
		$reader = new RepresentationReader($this->gateway);
		foreach ($this->updates as [$object, $state, $path, $value, $destination, $slot]) {
			if ($slot !== null && $this->unchanged($this->observations[$object] ?? [], $reader->readFields($object, [$path]), $path)) {
				// A nested owner can be replaced during commit without changing the leaf value.
				if (str_contains($path, '.')) {
					$slot = RepresentationPath::find($object, $path, ! array_key_exists($path, $this->observations[$object]));
					$slot?->assertWritable();
					$destination = $slot === null ? $value : $slot->convert($value);
				}
				$slot?->write($destination);
			}

			// A later local edit is measured against the committed value on the next sync.
			$state->acceptConfirmedValue($path, $destination, $value);
		}
	}

	/**
	 * @param array<string, mixed> $observed
	 * @param array<string, mixed> $current
	 */
	private function unchanged(array $observed, array $current, string $path): bool
	{
		return array_key_exists($path, $observed) === array_key_exists($path, $current)
			&& ($observed[$path] ?? null) === ($current[$path] ?? null);
	}
}
