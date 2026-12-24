<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use function array_values;
use Closure;
use ON\Data\ORM\Planning\Attempt;
use Throwable;

/**
 * Despachante cooperativo de hooks:
 * - null/void encerra a participação (conta como progresso);
 * - Closure substitui a participação pela continuação no mesmo ponto com os mesmos argumentos;
 * - Reavalia pendentes enquanto houver progresso (conclusão, mudança no estado observado ou reportProgress());
 * - Sem progresso, oferece uma oportunidade com $attempt->isStalled() === true;
 *   se houver progresso, volta ao ciclo normal; se não houver, encerra sem loop improdutivo.
 */
final class HookDispatcher
{
	/**
	 * @param list<Closure> $handlers
	 * @param list<mixed> $args
	 * @param ?Closure(): string $stateFingerprint
	 */
	public static function dispatch(
		array $handlers,
		array $args,
		Attempt $attempt,
		?Closure $stateFingerprint = null,
	): void {
		self::run($handlers, $args, $attempt, $stateFingerprint);
	}

	/**
	 * Despacha observadores em rodadas cooperativas e recolhe as falhas em ordem de ocorrência.
	 *
	 * @internal
	 * @param list<Closure> $handlers
	 * @param list<mixed> $args
	 * @return list<Throwable>
	 */
	public static function dispatchObservers(array $handlers, array $args, Attempt $attempt): array
	{
		return self::run($handlers, $args, $attempt, collectErrors: true);
	}

	/**
	 * @param list<Closure> $handlers
	 * @param list<mixed> $args
	 * @param ?Closure(): string $stateFingerprint
	 * @return list<Throwable>
	 */
	private static function run(
		array $handlers,
		array $args,
		Attempt $attempt,
		?Closure $stateFingerprint = null,
		bool $collectErrors = false,
	): array {
		if ($handlers === []) {
			return [];
		}

		$errors = [];
		/** @var array<int, Closure> $pending */
		$pending = array_values($handlers);
		$stalledRound = false;

		try {
			while ($pending !== []) {
				$attempt->markStalled($stalledRound);
				$progressed = false;
				$nextPending = [];

				foreach ($pending as $idx => $handler) {
					$verBefore = $attempt->progressVersion();
					$fpBefore = $stateFingerprint !== null ? $stateFingerprint() : '';

					try {
						$result = $handler(...$args);
					} catch (Throwable $error) {
						if (! $collectErrors) {
							throw $error;
						}
						$errors[] = $error;
						$progressed = true;

						continue;
					}

					$verAfter = $attempt->progressVersion();
					$fpAfter = $stateFingerprint !== null ? $stateFingerprint() : '';

					if ($verAfter !== $verBefore || $fpAfter !== $fpBefore) {
						$progressed = true;
					}

					if ($result instanceof Closure) {
						$nextPending[$idx] = $result;
					} else {
						// Concluir a participação (void/null) conta como progresso.
						$progressed = true;
					}
				}

				$pending = $nextPending;
				if ($pending === []) {
					break;
				}

				if ($progressed) {
					$stalledRound = false;

					continue;
				}

				if (! $stalledRound) {
					$stalledRound = true;

					continue;
				}

				// Impasse confirmado sem progresso na rodada stalled: encerra o ponto.
				break;
			}
		} finally {
			$attempt->markStalled(false);
		}

		return $errors;
	}

	/**
	 * Executa handlers de limpeza (ex.: FinishHook::Finished) garantindo que todos rodem
	 * mesmo se algum lançar exceção, retornando eventuais erros secundários.
	 *
	 * @param list<Closure> $handlers
	 * @param list<mixed> $args
	 * @return list<Throwable>
	 */
	public static function dispatchBestEffort(array $handlers, array $args, Attempt $attempt): array
	{
		$errors = [];
		foreach ($handlers as $handler) {
			try {
				self::dispatch([$handler], $args, $attempt);
			} catch (Throwable $e) {
				$errors[] = $e;
			}
		}

		return $errors;
	}
}
