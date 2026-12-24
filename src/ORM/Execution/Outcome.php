<?php

declare(strict_types=1);

namespace ON\Data\ORM\Execution;

use InvalidArgumentException;
use LogicException;
use ON\Data\Key;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use function sprintf;
use UnexpectedValueException;

/**
 * 4/5 — Outcome
 *
 * Resultado provisório imutável da execução de um Command (descartado em rollback;
 * consumido em ordem na Reconciliation após COMMIT confirmado).
 *
 * - Exige Command congelado e valida ExpectedAffectedRows usando matchedRows quando conhecido.
 * - Distingue matchedRows (linhas que casaram os guards) de affectedRows (bytes alterados,
 *   relevante no MySQL quando UPDATE repete o mesmo valor).
 * - Carrega rows retornadas sob demanda (pré-delete em DELETE físico; pós-update em UPDATE/INSERT).
 */
final readonly class Outcome
{
	/**
	 * @param list<array<string, mixed>> $rows Linhas retornadas por returning() ou readback do adaptador.
	 */
	public function __construct(
		public Command $command,
		public int $affectedRows,
		public ?int $matchedRows = null,
		public ?Key $generatedKey = null,
		public array $rows = [],
	) {
		if (! $command->isFrozen()) {
			throw new LogicException("Outcome requires a frozen Command on '{$command->collection()->getName()}'.");
		}

		if ($affectedRows < 0 || ($matchedRows !== null && $matchedRows < 0)) {
			throw new InvalidArgumentException('Outcome row counts cannot be negative.');
		}

		$effectiveCount = $matchedRows ?? $affectedRows;
		if (! $command->expectedRows()->accepts($effectiveCount)) {
			throw new UnexpectedValueException(sprintf(
				"%s command on '%s' violated ExpectedAffectedRows (%s): got %d.",
				$command->kind->value,
				$command->collection()->getName(),
				$command->expectedRows()->mode,
				$effectiveCount,
			));
		}
	}

	/**
	 * True quando o comando efetivamente casou/aplicou sobre ao menos uma linha.
	 * Sob ExpectedAffectedRows::zeroOrOne() ou any(), zero linhas retorna false sem erro.
	 */
	public function applied(): bool
	{
		return ($this->matchedRows ?? $this->affectedRows) > 0;
	}

	/** True quando um UPDATE casou os guards (matched > 0), mas o banco reportou 0 bytes alterados. */
	public function wasMatchedWithoutByteChange(): bool
	{
		return $this->matchedRows !== null && $this->matchedRows > 0 && $this->affectedRows === 0;
	}

	/** @return list<AffectedRecord> */
	public function records(): array
	{
		$collection = $this->command->collection();

		return array_map(static fn (array $row): AffectedRecord => new AffectedRecord($collection->mapRowFromColumns($row)), $this->rows);
	}

	/** @return ?array<string, mixed> Primeira linha retornada (útil em comandos individuais). */
	public function firstRow(): ?array
	{
		return $this->rows[0] ?? null;
	}
}
