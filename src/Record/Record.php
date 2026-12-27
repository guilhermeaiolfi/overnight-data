<?php

declare(strict_types=1);

namespace ON\Data\Record;

use function array_key_exists;
use function array_replace;
use Closure;
use InvalidArgumentException;
use function is_int;
use function is_string;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use OutOfBoundsException;

/**
 * 1/5 — Record
 *
 * Identidade canônica estável de uma linha no modelo do banco durante toda a sessão (inclusive pivôs).
 * Guarda apenas campos confirmados parciais (ausente !== null) e flag deleted:
 * - Zero listas autoritativas de relações no Record;
 * - Zero referências a DTOs.
 *
 * Limite: nenhuma tentativa (Attempt) pode mutar Record antes do COMMIT confirmado;
 * resultados provisórios vivem na tentativa até a publicação pós-commit.
 */
final class Record
{
	/** @var array<string, mixed> */
	private array $confirmedValues = [];

	private bool $deleted = false;

	/**
	 * @param array<string, mixed> $initialFields
	 */
	public function __construct(
		public readonly CollectionInterface $collection,
		private ?Key $key = null,
		array $initialFields = [],
	) {
		if ($key !== null) {
			$this->confirmKey($key);
		}
		if ($initialFields !== []) {
			$this->confirmValues($initialFields);
		}
	}

	public function key(): ?Key
	{
		return $this->key;
	}

	public function hasKey(): bool
	{
		return $this->key !== null;
	}

	/** @return array<string, int|string>|null */
	public function primaryKeyMap(): ?array
	{
		return $this->key?->getValues();
	}

	/** Produz ValueRef para um campo deste registro (PK simples gera ValueRef::keyOf). */
	public function ref(string $field): ValueRef
	{
		if ($this->collection->hasPrimaryKey() && $this->collection->getPrimaryKey() === [$field]) {
			return ValueRef::keyOf($this);
		}

		return ValueRef::fieldOf($this, $field);
	}

	public function has(string $field): bool
	{
		return array_key_exists($field, $this->confirmedValues);
	}

	public function get(string $field): mixed
	{
		if (! array_key_exists($field, $this->confirmedValues)) {
			throw new OutOfBoundsException("Field '{$this->collection->getName()}.{$field}' is not loaded on Record.");
		}

		return $this->confirmedValues[$field];
	}

	/** @return array<string, mixed> */
	public function fields(): array
	{
		return $this->confirmedValues;
	}

	/** @internal Uma leitura abortada precisa restaurar a mesma instância canônica. */
	public function checkpoint(): Closure
	{
		$values = $this->confirmedValues;
		$key = $this->key;
		$deleted = $this->deleted;

		return function () use ($values, $key, $deleted): void {
			$this->deleted = $deleted;
			$this->confirmedValues = $values;
			$this->key = $key;
		};
	}

	/** @internal A ausência na recarga invalida a FK anterior sem afirmar que ela virou null. */
	public function forgetFields(array $fields): void
	{
		$primary = $this->collection->hasPrimaryKey() ? $this->collection->getPrimaryKey() : [];
		$aliases = $this->collection->getFieldAliases();
		foreach ($fields as $field) {
			$names = $aliases[$field] ?? [$field];
			if (array_intersect($names, $primary) === []) {
				foreach ($names as $name) {
					unset($this->confirmedValues[$name]);
				}
			}
		}
	}

	/**
	 * Returns an ordered list of scalar values for $fields if all fields are present and non-null.
	 *
	 * @param list<string> $fields
	 * @return list<int|string>|null
	 */
	public function scalarTuple(array $fields): ?array
	{
		return extractKeyTuple($fields, $this->confirmedValues);
	}

	public function isDeleted(): bool
	{
		return $this->deleted;
	}

	/** @internal Session identities use the same scalar domain as the unique indexes. */
	public static function assertSupportedKey(Key $key): void
	{
		foreach ($key->getValues() as $field => $value) {
			if (! is_int($value) && ! is_string($value)) {
				throw new InvalidArgumentException("Identity field '{$field}' must be an integer or string.");
			}
		}
	}

	/**
	 * Vincula a Key confirmada pós-commit (Reconciliation).
	 * Não substitui uma Key já confirmada por outra diferente.
	 */
	public function confirmKey(Key $key): void
	{
		if ($key->getCollection() !== $this->collection) {
			throw new InvalidArgumentException('Record key belongs to another collection.');
		}
		self::assertSupportedKey($key);
		if ($this->key !== null && ! $this->key->equals($key)) {
			throw new LogicException("Record already has a different confirmed Key on '{$this->collection->getName()}'.");
		}

		$expanded = expandFieldAliases($this->collection, $key->getValues());
		$merged = $this->confirmedValues === []
			? $expanded
			: array_replace($this->confirmedValues, $expanded);
		$this->key = $key;
		$this->confirmedValues = $merged;
	}

	/** @param array<string, mixed> $values */
	public function confirmValues(array $values): void
	{
		$expanded = expandFieldAliases($this->collection, $values);
		['fields' => $fields, 'key' => $key] = $this->prepareExpandedValues($expanded);
		$this->installPrepared($fields, $key);
	}

	/**
	 * Validate primary identity and prepare merged fields and key from already-expanded logical values.
	 *
	 * @internal
	 * @param array<string, mixed> $expandedValues
	 * @return array{fields: array<string, mixed>, key: ?Key}
	 */
	public function prepareExpandedValues(array $expandedValues): array
	{
		if ($this->key !== null) {
			foreach ($this->key->getValues() as $field => $expected) {
				if (array_key_exists($field, $expandedValues) && $expandedValues[$field] !== $expected) {
					throw new LogicException("Record already has a different confirmed Key on '{$this->collection->getName()}'.");
				}
			}
		}

		$merged = $this->confirmedValues === []
			? $expandedValues
			: ($expandedValues === [] ? $this->confirmedValues : array_replace($this->confirmedValues, $expandedValues));
		$key = $this->key;
		if ($key === null && $this->collection->hasPrimaryKey()) {
			$tuple = extractKeyTuple($this->collection->getPrimaryKey(), $merged);
			if ($tuple !== null) {
				$key = $this->collection->getKey($tuple);
			}
		}

		return ['fields' => $merged, 'key' => $key];
	}

	/**
	 * Install a validated candidate prepared by {@see self::prepareExpandedValues()}.
	 *
	 * @internal
	 * @param array<string, mixed> $fields
	 */
	public function installPrepared(array $fields, ?Key $key): void
	{
		$this->key = $key;
		$this->confirmedValues = $fields;
	}

	/** @internal */
	public function markDeleted(): void
	{
		$this->deleted = true;
	}
}
