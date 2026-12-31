<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use InvalidArgumentException;
use LogicException;
use ON\Data\Key;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\Record\Record;
use function sprintf;
use UnexpectedValueException;

/**
 * 4/5 — Outcome
 *
 * Immutable provisional result of executing a Command (discarded on rollback;
 * consumed in order during Reconciliation after confirmed COMMIT).
 *
 * - Requires a frozen Command and validates ExpectedAffectedRows using matchedRows when known.
 * - Distinguishes matchedRows (rows matching guards) from affectedRows (changed bytes,
 *   relevant on MySQL when UPDATE writes the same value).
 * - Carries returned rows on demand (pre-delete for physical DELETE; post-update for UPDATE/INSERT).
 */
final readonly class Outcome
{
	/** @var list<array<string, mixed>> */
	private array $rows;

	/** Actual INSERT result, including a row recovered on conflict. */
	public ?Record $insertResult;

	/**
	 * @param list<array<string, mixed>> $rows Rows returned by returning() or adapter readback.
	 */
	public function __construct(
		public Command $command,
		public int $affectedRows,
		public ?int $matchedRows = null,
		public ?Key $generatedKey = null,
		array $rows = [],
	) {
		if (! $command->isFrozen()) {
			throw new LogicException("Outcome requires a frozen Command on '{$command->getCollection()->getName()}'.");
		}

		if ($affectedRows < 0 || ($matchedRows !== null && $matchedRows < 0)) {
			throw new InvalidArgumentException('Outcome row counts cannot be negative.');
		}

		$effectiveCount = $matchedRows ?? $affectedRows;
		if (! $command->getExpectedRows()->accepts($effectiveCount)) {
			throw new UnexpectedValueException(sprintf(
				"%s command on '%s' violated ExpectedAffectedRows (%s): got %d.",
				$command->kind->value,
				$command->getCollection()->getName(),
				$command->getExpectedRows()->mode,
				$effectiveCount,
			));
		}
		$confirmed = [];
		foreach ($rows as $row) {
			$fields = [];
			foreach ($row as $field => $value) {
				Record::assertValue($field, $value);
				$fields[$field] = $value;
			}
			$confirmed[] = $fields;
		}
		$this->rows = $confirmed;
		$this->insertResult = $command->kind === ChangeOperation::Create && $this->applied()
			? new Record($command->getCollection(), $generatedKey, $confirmed[0] ?? [])
			: null;
	}

	/** Actual INSERT identity for explicit, generated and recovered keys. */
	public function getKey(): ?Key
	{
		return $this->insertResult?->getKey();
	}

	public function wasInserted(): bool
	{
		return $this->insertResult !== null && $this->affectedRows > 0;
	}

	public function wasRecovered(): bool
	{
		return $this->insertResult !== null && $this->affectedRows === 0;
	}

	/** @return list<array<string, mixed>> */
	public function getRows(): array
	{
		return $this->rows;
	}

	/**
	 * True when the command matched or applied to at least one row.
	 * Under ExpectedAffectedRows::zeroOrOne() or any(), zero rows returns false without error.
	 */
	public function applied(): bool
	{
		return ($this->matchedRows ?? $this->affectedRows) > 0;
	}

	/** True when an UPDATE matched its guards (matched > 0) but the database reported 0 changed bytes. */
	public function wasMatchedWithoutByteChange(): bool
	{
		return $this->matchedRows !== null && $this->matchedRows > 0 && $this->affectedRows === 0;
	}

	/** @return list<AffectedRecord> */
	public function getRecords(): array
	{
		return array_map(static fn (array $row): AffectedRecord => new AffectedRecord($row), $this->rows);
	}

	/** @return ?array<string, mixed> First returned row (useful for single-row commands). */
	public function getFirstRow(): ?array
	{
		return $this->rows[0] ?? null;
	}
}
