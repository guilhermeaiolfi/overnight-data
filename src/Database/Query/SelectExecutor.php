<?php

declare(strict_types=1);

namespace ON\Data\Database\Query;

use function array_map;
use ON\Data\Database\DatabaseRepresentation;
use ON\Data\Database\Exception\QueryExecutionException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Database\WriteReadback;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Query\Exception\RecursiveScopeException;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Database\Database;
use Throwable;

/** Executes the physical statement and converts its declared result columns. */
final class SelectExecutor implements QueryExecutorInterface
{
	private readonly ConversionGateway $gateway;

	public function __construct(
		private readonly Database $database,
		?ConversionGateway $gateway = null,
	) {
		$this->gateway = $gateway ?? ConversionGateway::createDefault();
	}

	public function fetchAll(SelectQuery $query): array
	{
		try {
			[$builder, $columnMap] = (new SelectTranslator($this->database, $this->gateway))->translate($query);

			return array_map(
				fn (array $row): array => $this->mapRow($row, $columnMap),
				$builder->fetchAll(),
			);
		} catch (UnsupportedQueryException|RecursiveScopeException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw QueryExecutionException::forQuery($query, $e);
		}
	}

	/**
	 * @internal Read a base table during write validation, preserving exact storage keys.
	 * @param list<string> $storageAliases
	 * @return list<array<string, mixed>>
	 */
	public function fetchForVerification(SelectQuery $query, WriteReadback $readback, array $storageAliases = []): array
	{
		[$builder, $columnMap] = (new SelectTranslator($this->database, $this->gateway))->translate($query);
		foreach ($columnMap as $index => $column) {
			if (in_array($column['logical'], $storageAliases, true)) {
				$columnMap[$index]['field'] = null;
			}
		}

		return array_map(
			fn (array $row): array => $this->mapRow($row, $columnMap),
			$readback->fetch($builder),
		);
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		try {
			[$builder, $columnMap] = (new SelectTranslator($this->database, $this->gateway))->translate($query, maxRows: 1);
			$row = $builder->fetchOne();

			return $row === null ? null : $this->mapRow($row, $columnMap);
		} catch (UnsupportedQueryException|RecursiveScopeException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw QueryExecutionException::forQuery($query, $e);
		}
	}

	public function iterate(SelectQuery $query): iterable
	{
		try {
			[$builder, $columnMap] = (new SelectTranslator($this->database, $this->gateway))->translate($query);

			foreach ($builder->iterate() as $row) {
				yield $this->mapRow($row, $columnMap);
			}
		} catch (UnsupportedQueryException|RecursiveScopeException $e) {
			throw $e;
		} catch (Throwable $e) {
			throw QueryExecutionException::forQuery($query, $e);
		}
	}

	/**
	 * @param array<string, mixed> $row
	 * @param list<array{backend: string, logical: string, field: ?FieldInterface}> $columnMap
	 * @return array<string, mixed>
	 */
	private function mapRow(array $row, array $columnMap): array
	{
		$mapped = [];
		foreach ($columnMap as $col) {
			$value = $row[$col['backend']] ?? null;
			$field = $col['field'];
			if ($value !== null && $field !== null) {
				$value = $this->gateway->to(DatabaseRepresentation::class, $value, StorageRepresentation::class, LeafNodeResolution::fromField($field));
				Record::assertValue($field->getName(), $value);
			}
			$mapped[$col['logical']] = $value;
		}

		return $mapped;
	}
}
