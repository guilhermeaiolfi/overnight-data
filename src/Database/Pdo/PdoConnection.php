<?php

declare(strict_types=1);

namespace ON\Data\Database\Pdo;

use BackedEnum;
use Closure;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use ON\Data\Database\ConnectionConfig;
use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Transaction\TransactionLifecycleInterface;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

final class PdoConnection implements ConnectionInterface, TransactionLifecycleInterface
{
	private readonly DatabaseFamily $family;

	private readonly ?string $serverVersion;

	/** @var array<int, mixed> */
	private readonly array $statementOptions;

	/** @var list<array{commit: list<Closure(): void>, rollback: list<Closure(): void>, indeterminate: list<Closure(): void>, rollbackOnly: bool, rollbackCause: ?Throwable}> */
	private array $transactionFrames = [];

	public function __construct(
		private readonly PDO $pdo,
		private readonly string $tablePrefix = '',
		private readonly ?bool $insertReturning = null,
	) {
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->setAttribute(PDO::ATTR_CASE, PDO::CASE_NATURAL);
		$driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

		if (in_array($driver, ['mysql', 'pgsql'], true)) {
			$pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
		}
		$this->statementOptions = $driver === 'sqlsrv' ? [PDO::ATTR_EMULATE_PREPARES => false] : [];

		try {
			$version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
		} catch (PDOException) {
			$version = null;
		}

		$this->serverVersion = is_string($version) ? $version : null;
		$this->family = $driver === 'mysql' && stripos($this->serverVersion ?? '', 'MariaDB') !== false
			? DatabaseFamily::MariaDB
			: DatabaseFamily::fromDriverType($driver);
	}

	public static function connect(ConnectionConfig $config): self
	{
		return new self(
			new PDO($config->dsn, $config->username, $config->password, $config->options),
			$config->tablePrefix,
			$config->insertReturning,
		);
	}

	public function family(): DatabaseFamily
	{
		return $this->family;
	}

	public function tablePrefix(): string
	{
		return $this->tablePrefix;
	}

	public function nativeDriver(): PDO
	{
		return $this->pdo;
	}

	/** @internal */
	public function serverVersion(): ?string
	{
		return $this->serverVersion;
	}

	/** @internal */
	public function insertReturningOverride(): ?bool
	{
		return $this->insertReturning;
	}

	public function fetchAll(string $sql, array $params = []): array
	{
		$statement = $this->prepareAndExecute($sql, $params);

		try {
			return $statement->fetchAll(PDO::FETCH_ASSOC);
		} finally {
			$statement->closeCursor();
		}
	}

	public function fetchOne(string $sql, array $params = []): ?array
	{
		foreach ($this->iterate($sql, $params) as $row) {
			return $row;
		}

		return null;
	}

	public function iterate(string $sql, array $params = []): iterable
	{
		$statement = $this->prepareAndExecute($sql, $params);

		try {
			while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
				yield $row;
			}
		} finally {
			$statement->closeCursor();
		}
	}

	public function execute(string $sql, array $params = []): int
	{
		$statement = $this->prepareAndExecute($sql, $params);

		try {
			return $statement->rowCount();
		} finally {
			$statement->closeCursor();
		}
	}

	public function lastInsertId(?string $sequence = null): string|false
	{
		return $this->pdo->lastInsertId($sequence);
	}

	public function isInTransaction(): bool
	{
		return $this->pdo->inTransaction();
	}

	public function transactionDepth(): int
	{
		if ($this->transactionFrames === []) {
			return 0;
		}

		if (! $this->pdo->inTransaction()) {
			$this->invalidateFrames();

			return 0;
		}

		return count($this->transactionFrames);
	}

	public function onTransactionComplete(
		Closure $onCommit,
		?Closure $onRollback = null,
		?Closure $onIndeterminate = null,
	): void {
		if ($this->transactionDepth() === 0) {
			throw new RuntimeException('Cannot register transaction completion callbacks without an active managed transaction.');
		}

		$topIndex = array_key_last($this->transactionFrames);
		assert($topIndex !== null);

		$this->transactionFrames[$topIndex]['commit'][] = $onCommit;
		if ($onRollback !== null) {
			$this->transactionFrames[$topIndex]['rollback'][] = $onRollback;
		}
		if ($onIndeterminate !== null) {
			$this->transactionFrames[$topIndex]['indeterminate'][] = $onIndeterminate;
		}
	}

	public function transaction(callable $callback): mixed
	{
		if ($this->pdo->inTransaction()) {
			return $this->withinSavepoint($callback);
		}

		if ($this->transactionFrames !== []) {
			$this->invalidateFrames();
		}

		if (! $this->pdo->beginTransaction()) {
			throw new RuntimeException('Failed to start database transaction.');
		}

		$this->transactionFrames[] = self::emptyFrame();

		try {
			$result = $callback();

			if (! $this->pdo->inTransaction()) {
				$this->invalidateFrames();

				throw new RuntimeException('Database transaction ended unexpectedly before commit.');
			}

			if ($this->transactionFrames[0]['rollbackOnly']) {
				throw new RuntimeException(
					'Database transaction was marked rollback-only and cannot be committed.',
					previous: $this->transactionFrames[0]['rollbackCause'],
				);
			}

			if (! $this->pdo->commit()) {
				throw new RuntimeException('Database transaction commit failed.');
			}
		} catch (Throwable $error) {
			$frames = $this->detachAllFrames();

			if ($this->pdo->inTransaction()) {
				try {
					if (! $this->pdo->rollBack()) {
						throw new RuntimeException('PDO::rollBack() returned false.');
					}
				} catch (Throwable $rollbackError) {
					$this->drainFrames($frames, 'indeterminate');

					throw new RuntimeException(
						'Transaction rollback failed: ' . $rollbackError->getMessage(),
						previous: $error,
					);
				}

				$this->drainFrames($frames, 'rollback');
			} else {
				$this->drainFrames($frames, 'indeterminate');
			}

			throw $error;
		}

		$frames = $this->detachAllFrames();
		$this->drainFrames($frames, 'commit');

		return $result;
	}

	/**
	 * @template T
	 * @param callable(): T $callback
	 * @return T
	 */
	private function withinSavepoint(callable $callback): mixed
	{
		if ($this->family === DatabaseFamily::Other) {
			throw new RuntimeException("Nested savepoints are not supported for database family 'other'.");
		}

		$managed = $this->transactionFrames !== [];
		if ($managed && $this->transactionFrames[0]['rollbackOnly']) {
			throw new RuntimeException(
				'Cannot start a nested savepoint because the enclosing transaction is marked rollback-only.',
				previous: $this->transactionFrames[0]['rollbackCause'],
			);
		}

		$name = 'ondata_' . bin2hex(random_bytes(10));
		$sqlServer = $this->family === DatabaseFamily::SqlServer;
		$this->execTransactionSql(($sqlServer ? 'SAVE TRANSACTION ' : 'SAVEPOINT ') . $name);

		$childIndex = null;
		if ($managed) {
			$this->transactionFrames[] = self::emptyFrame();
			$childIndex = array_key_last($this->transactionFrames);
		}

		try {
			$result = $callback();

			if (! $this->pdo->inTransaction()) {
				$this->invalidateFrames();

				throw new RuntimeException('Database transaction ended unexpectedly inside a nested savepoint.');
			}

			if ($childIndex !== null && ($this->transactionFrames[$childIndex]['rollbackOnly'] ?? false)) {
				throw new RuntimeException(
					'Nested savepoint was marked rollback-only and cannot be released.',
					previous: $this->transactionFrames[$childIndex]['rollbackCause'],
				);
			}

			if (! $sqlServer) {
				$this->execTransactionSql('RELEASE SAVEPOINT ' . $name);
			}
		} catch (Throwable $error) {
			$childFrame = $childIndex !== null ? $this->popFrameAt($childIndex) : null;

			if ($this->pdo->inTransaction()) {
				try {
					$this->execTransactionSql(($sqlServer ? 'ROLLBACK TRANSACTION ' : 'ROLLBACK TO SAVEPOINT ') . $name);
					if (! $sqlServer) {
						$this->execTransactionSql('RELEASE SAVEPOINT ' . $name);
					}
				} catch (Throwable $cleanup) {
					if ($this->transactionFrames !== [] && ! $this->transactionFrames[0]['rollbackOnly']) {
						$this->transactionFrames[0]['rollbackOnly'] = true;
						$this->transactionFrames[0]['rollbackCause'] = $cleanup;
					}
					if ($childFrame !== null) {
						$this->drainFrames([$childFrame], 'indeterminate');
					}

					throw new RuntimeException('Savepoint rollback failed: ' . $cleanup->getMessage(), previous: $error);
				}

				if ($childFrame !== null) {
					$this->drainFrames([$childFrame], 'rollback');
				}
			} else {
				if ($childFrame !== null) {
					$this->drainFrames([$childFrame], 'indeterminate');
				}
				$this->invalidateFrames();
			}

			throw $error;
		}

		if ($childIndex !== null) {
			$childFrame = $this->popFrameAt($childIndex);
			if ($childFrame !== null) {
				$this->promoteFrame($childFrame);
			}
		}

		return $result;
	}

	private function execTransactionSql(string $sql): void
	{
		if ($this->pdo->exec($sql) === false) {
			throw new RuntimeException('Failed to execute transaction statement: ' . $sql);
		}
	}

	/**
	 * @return array{commit: list<Closure(): void>, rollback: list<Closure(): void>, indeterminate: list<Closure(): void>, rollbackOnly: bool, rollbackCause: ?Throwable}
	 */
	private static function emptyFrame(): array
	{
		return [
			'commit' => [],
			'rollback' => [],
			'indeterminate' => [],
			'rollbackOnly' => false,
			'rollbackCause' => null,
		];
	}

	/**
	 * @return list<array{commit: list<Closure(): void>, rollback: list<Closure(): void>, indeterminate: list<Closure(): void>, rollbackOnly: bool, rollbackCause: ?Throwable}>
	 */
	private function detachAllFrames(): array
	{
		$frames = $this->transactionFrames;
		$this->transactionFrames = [];

		return $frames;
	}

	/**
	 * @return array{commit: list<Closure(): void>, rollback: list<Closure(): void>, indeterminate: list<Closure(): void>, rollbackOnly: bool, rollbackCause: ?Throwable}|null
	 */
	private function popFrameAt(int $index): ?array
	{
		if (! isset($this->transactionFrames[$index])) {
			return null;
		}

		$frame = $this->transactionFrames[$index];
		unset($this->transactionFrames[$index]);
		$this->transactionFrames = array_values($this->transactionFrames);

		return $frame;
	}

	/**
	 * @param array{commit: list<Closure(): void>, rollback: list<Closure(): void>, indeterminate: list<Closure(): void>, rollbackOnly: bool, rollbackCause: ?Throwable} $child
	 */
	private function promoteFrame(array $child): void
	{
		$parentIndex = array_key_last($this->transactionFrames);
		if ($parentIndex === null) {
			return;
		}

		foreach ($child['commit'] as $callback) {
			$this->transactionFrames[$parentIndex]['commit'][] = $callback;
		}
		foreach ($child['rollback'] as $callback) {
			$this->transactionFrames[$parentIndex]['rollback'][] = $callback;
		}
		foreach ($child['indeterminate'] as $callback) {
			$this->transactionFrames[$parentIndex]['indeterminate'][] = $callback;
		}
	}

	private function invalidateFrames(): void
	{
		$frames = $this->detachAllFrames();
		if ($frames === []) {
			return;
		}

		$this->drainFrames($frames, 'indeterminate');
	}

	/**
	 * @param list<array{commit: list<Closure(): void>, rollback: list<Closure(): void>, indeterminate: list<Closure(): void>, rollbackOnly: bool, rollbackCause: ?Throwable}> $frames
	 * @param 'commit'|'rollback'|'indeterminate' $outcome
	 */
	private function drainFrames(array $frames, string $outcome): void
	{
		$firstError = null;
		$orderedFrames = $outcome === 'commit' ? $frames : array_reverse($frames);

		foreach ($orderedFrames as $frame) {
			$callbacks = $outcome === 'commit'
				? $frame['commit']
				: array_reverse($frame[$outcome]);

			foreach ($callbacks as $callback) {
				try {
					$callback();
				} catch (Throwable $error) {
					$firstError ??= $error;
				}
			}
		}

		if ($firstError !== null) {
			throw $firstError;
		}
	}

	/** @param list<mixed> $params */
	private function prepareAndExecute(string $sql, array $params): PDOStatement
	{
		$statement = $this->pdo->prepare($sql, $this->statementOptions);
		foreach ($params as $index => $value) {
			$value = match (true) {
				$value instanceof BackedEnum => $value->value,
				$value instanceof DateTimeInterface => DateTimeImmutable::createFromInterface($value)
					->setTimezone(new DateTimeZone('UTC'))
					->format('Y-m-d H:i:s'),
				default => $value,
			};
			$type = match (true) {
				$value === null => PDO::PARAM_NULL,
				is_bool($value) => PDO::PARAM_BOOL,
				is_int($value) => PDO::PARAM_INT,
				is_string($value), is_float($value) => PDO::PARAM_STR,
				is_resource($value) => PDO::PARAM_LOB,
				default => throw new InvalidArgumentException('Unsupported SQL parameter type: ' . get_debug_type($value)),
			};
			$statement->bindValue($index + 1, $value, $type);
		}

		$statement->execute();

		return $statement;
	}
}
