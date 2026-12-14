<?php

declare(strict_types=1);

namespace ON\Data\Database\Pdo;

use BackedEnum;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use ON\Data\Database\ConnectionConfig;
use ON\Data\Database\ConnectionInterface;
use ON\Data\Database\DatabaseFamily;
use ON\Data\Transaction\TransactionLifecycleInterface;
use ON\Data\Transaction\TransactionScopeInterface;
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

	/** @var list<PdoTransactionFrame> */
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

	public function currentTransaction(): ?TransactionScopeInterface
	{
		if ($this->transactionFrames === []) {
			return null;
		}

		if (! $this->pdo->inTransaction()) {
			$this->invalidateFrames();

			return null;
		}

		return $this->transactionFrames[array_key_last($this->transactionFrames)];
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

		$rootFrame = new PdoTransactionFrame();
		$this->transactionFrames[] = $rootFrame;

		try {
			$result = $callback();

			if (! $this->pdo->inTransaction()) {
				$this->invalidateFrames();

				throw new RuntimeException('Database transaction ended unexpectedly before commit.');
			}

			if ($rootFrame->isRollbackOnly()) {
				throw new RuntimeException(
					'Database transaction was marked rollback-only and cannot be committed.',
					previous: $rootFrame->getRollbackCause(),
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
					$this->drainFramesIndeterminate($frames);

					throw new RuntimeException(
						'Transaction rollback failed: ' . $rollbackError->getMessage(),
						previous: $error,
					);
				}

				$this->drainFramesRollback($frames);
			} else {
				$this->drainFramesIndeterminate($frames);
			}

			throw $error;
		}

		$this->detachAllFrames();
		$rootFrame->drainCommit();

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
		if ($managed && $this->transactionFrames[0]->isRollbackOnly()) {
			throw new RuntimeException(
				'Cannot start a nested savepoint because the enclosing transaction is marked rollback-only.',
				previous: $this->transactionFrames[0]->getRollbackCause(),
			);
		}

		$name = 'ondata_' . bin2hex(random_bytes(10));
		$sqlServer = $this->family === DatabaseFamily::SqlServer;
		$this->execTransactionSql(($sqlServer ? 'SAVE TRANSACTION ' : 'SAVEPOINT ') . $name);

		$childFrame = null;
		if ($managed) {
			$childFrame = new PdoTransactionFrame();
			$this->transactionFrames[] = $childFrame;
		}

		try {
			$result = $callback();

			if (! $this->pdo->inTransaction()) {
				$this->invalidateFrames();

				throw new RuntimeException('Database transaction ended unexpectedly inside a nested savepoint.');
			}

			if ($childFrame !== null && $childFrame->isRollbackOnly()) {
				throw new RuntimeException(
					'Nested savepoint was marked rollback-only and cannot be released.',
					previous: $childFrame->getRollbackCause(),
				);
			}

			if (! $sqlServer) {
				$this->execTransactionSql('RELEASE SAVEPOINT ' . $name);
			}
		} catch (Throwable $error) {
			if ($childFrame !== null) {
				$this->popFrame($childFrame);
			}

			if ($this->pdo->inTransaction()) {
				try {
					$this->execTransactionSql(($sqlServer ? 'ROLLBACK TRANSACTION ' : 'ROLLBACK TO SAVEPOINT ') . $name);
					if (! $sqlServer) {
						$this->execTransactionSql('RELEASE SAVEPOINT ' . $name);
					}
				} catch (Throwable $cleanup) {
					if ($this->transactionFrames !== []) {
						$this->transactionFrames[0]->markRollbackOnly($cleanup);
					}
					$childFrame?->drainIndeterminate();

					throw new RuntimeException('Savepoint rollback failed: ' . $cleanup->getMessage(), previous: $error);
				}

				$childFrame?->drainRollback();
			} else {
				$childFrame?->drainIndeterminate();
				$this->invalidateFrames();
			}

			throw $error;
		}

		if ($childFrame !== null) {
			$this->popFrame($childFrame);
			$parent = $this->transactionFrames[array_key_last($this->transactionFrames)] ?? null;
			if ($parent instanceof PdoTransactionFrame) {
				$childFrame->promoteInto($parent);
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
	 * @return list<PdoTransactionFrame>
	 */
	private function detachAllFrames(): array
	{
		$frames = $this->transactionFrames;
		$this->transactionFrames = [];

		return $frames;
	}

	private function popFrame(PdoTransactionFrame $frame): void
	{
		$lastKey = array_key_last($this->transactionFrames);
		if ($lastKey !== null && $this->transactionFrames[$lastKey] === $frame) {
			array_pop($this->transactionFrames);

			return;
		}

		$this->transactionFrames = array_values(array_filter(
			$this->transactionFrames,
			static fn (PdoTransactionFrame $candidate): bool => $candidate !== $frame,
		));
	}

	private function invalidateFrames(): void
	{
		$frames = $this->detachAllFrames();
		if ($frames === []) {
			return;
		}

		$this->drainFramesIndeterminate($frames);
	}

	/**
	 * @param list<PdoTransactionFrame> $frames
	 */
	private function drainFramesRollback(array $frames): void
	{
		$firstError = null;

		foreach (array_reverse($frames) as $frame) {
			try {
				$frame->drainRollback();
			} catch (Throwable $error) {
				$firstError ??= $error;
			}
		}

		if ($firstError !== null) {
			throw $firstError;
		}
	}

	/**
	 * @param list<PdoTransactionFrame> $frames
	 */
	private function drainFramesIndeterminate(array $frames): void
	{
		$firstError = null;

		foreach (array_reverse($frames) as $frame) {
			try {
				$frame->drainIndeterminate();
			} catch (Throwable $error) {
				$firstError ??= $error;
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
