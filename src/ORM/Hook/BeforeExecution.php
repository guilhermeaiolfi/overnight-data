<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use LogicException;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;

final class BeforeExecution
{
	use HookScope;
	use ProvisionalValues;

	private ?Closure $read = null;

	/** @internal Leitura opcional, disponível apenas durante a inspeção da escrita atual. */
	public static function inspect(array $handlers, Command $command, Attempt $attempt, Closure $read): void
	{
		$scope = new self($attempt);
		$scope->read = $read;

		try {
			$scope->invoke($handlers, $command);
		} finally {
			$scope->read = null;
		}
	}

	/**
	 * SELECT opcional na mesma transação. Uma observação não garante que o conjunto
	 * permanecerá igual até a escrita. Conferir as chaves retornadas antes de confirmar.
	 * @return list<array<string, mixed>> Nomes lógicos, valores do driver e chave primária.
	 */
	public function previousRows(string ...$fields): array
	{
		$this->active();
		if (! $this->read) {
			throw new LogicException('Previous rows require an UPDATE or DELETE with a transaction reader.');
		}

		return ($this->read)($fields);
	}
}
