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
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

final class PdoConnection implements ConnectionInterface
{
	private readonly DatabaseFamily $family;

	private readonly ?string $serverVersion;

	/** @var array<int, mixed> */
	private readonly array $statementOptions;

	private bool $rollbackOnly = false;

	private ?Throwable $rollbackCause = null;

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

	public function transaction(callable $callback): mixed
	{
		if ($this->pdo->inTransaction()) {
			return $this->withinSavepoint($callback);
		}

		$this->rollbackOnly = false;
		$this->rollbackCause = null;

		if (! $this->pdo->beginTransaction()) {
			throw new RuntimeException('Failed to start database transaction.');
		}

		try {
			$result = $callback();

			if (! $this->pdo->inTransaction()) {
				throw new RuntimeException('Database transaction ended unexpectedly before commit.');
			}

			if ($this->rollbackOnly) {
				throw new RuntimeException(
					'Database transaction was marked rollback-only and cannot be committed.',
					previous: $this->rollbackCause,
				);
			}

			if (! $this->pdo->commit()) {
				throw new RuntimeException('Database transaction commit failed.');
			}

			return $result;
		} catch (Throwable $error) {
			if ($this->pdo->inTransaction()) {
				try {
					if (! $this->pdo->rollBack()) {
						throw new RuntimeException('PDO::rollBack() returned false.');
					}
				} catch (Throwable $rollbackError) {
					throw new RuntimeException(
						'Transaction rollback failed: ' . $rollbackError->getMessage(),
						previous: $error,
					);
				}
			}

			throw $error;
		} finally {
			$this->rollbackOnly = false;
			$this->rollbackCause = null;
		}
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

		if ($this->rollbackOnly) {
			throw new RuntimeException(
				'Cannot start a nested savepoint because the enclosing transaction is marked rollback-only.',
				previous: $this->rollbackCause,
			);
		}

		$name = 'ondata_' . bin2hex(random_bytes(10));
		$sqlServer = $this->family === DatabaseFamily::SqlServer;
		$this->execTransactionSql(($sqlServer ? 'SAVE TRANSACTION ' : 'SAVEPOINT ') . $name);

		try {
			$result = $callback();

			if (! $this->pdo->inTransaction()) {
				throw new RuntimeException('Database transaction ended unexpectedly inside a nested savepoint.');
			}

			if ($this->rollbackOnly) {
				throw new RuntimeException(
					'Nested savepoint was marked rollback-only and cannot be released.',
					previous: $this->rollbackCause,
				);
			}

			if (! $sqlServer) {
				$this->execTransactionSql('RELEASE SAVEPOINT ' . $name);
			}

			return $result;
		} catch (Throwable $error) {
			if ($this->pdo->inTransaction()) {
				try {
					$this->execTransactionSql(($sqlServer ? 'ROLLBACK TRANSACTION ' : 'ROLLBACK TO SAVEPOINT ') . $name);
					if (! $sqlServer) {
						$this->execTransactionSql('RELEASE SAVEPOINT ' . $name);
					}
				} catch (Throwable $cleanup) {
					$this->rollbackOnly = true;
					$this->rollbackCause ??= $cleanup;

					throw new RuntimeException('Savepoint rollback failed: ' . $cleanup->getMessage(), previous: $error);
				}
			} else {
				$this->rollbackOnly = false;
				$this->rollbackCause = null;
			}

			throw $error;
		}
	}

	private function execTransactionSql(string $sql): void
	{
		if ($this->pdo->exec($sql) === false) {
			throw new RuntimeException('Failed to execute transaction statement: ' . $sql);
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
