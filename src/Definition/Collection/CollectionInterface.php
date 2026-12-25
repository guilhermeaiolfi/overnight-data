<?php

declare(strict_types=1);

namespace ON\Data\Definition\Collection;

use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Exception\PrimaryKeyNotDefinedException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;

/**
 * Read-only runtime collection contract exposed by {@see Registry}.
 */
interface CollectionInterface extends DefinitionInterface
{
	public function resolveMember(string $name): FieldInterface|RelationInterface|null;

	public function getTable(): string;

	public function getSource(): ?string;

	public function getDatabase(): string;

	public function isGenerated(): bool;

	public function isHidden(): bool;

	public function hasPrimaryKey(): bool;

	/**
	 * @return non-empty-list<string>
	 *
	 * @throws PrimaryKeyNotDefinedException
	 */
	public function getPrimaryKey(): array;

	/**
	 * @return non-empty-list<FieldInterface>
	 *
	 * @throws PrimaryKeyNotDefinedException
	 */
	public function getPrimaryKeyFields(): array;

	/**
	 * @return non-empty-list<string>
	 *
	 * @throws PrimaryKeyNotDefinedException
	 */
	public function getPrimaryKeyColumns(): array;

	/** @return list<list<string>> Logical keys, primary key first when present. */
	public function getUniqueKeys(): array;

	/** @return list<list<string>> Corresponding physical column tuples. */
	public function getUniqueKeyColumns(): array;

	public function isCompositePrimaryKey(): bool;

	/**
	 * @param array<string|int, mixed>|bool|float|int|Key|string $value
	 *
	 * @throws InvalidPrimaryKeyException
	 * @throws PrimaryKeyNotDefinedException
	 */
	public function getKey(Key|array|string|int|float|bool $value): Key;

	/**
	 * @param array<string, mixed> $record
	 *
	 * @throws InvalidPrimaryKeyException
	 * @throws PrimaryKeyNotDefinedException
	 */
	public function getKeyFromRecord(array $record): Key;

	/**
	 * @return list<string>
	 */
	public function getVisibleFields(): array;

	/**
	 * @return list<string>
	 */
	public function getVisibleColumns(): array;

	/** @return array<string, list<string>> Fields sharing a column, keyed by each name in the group. */
	public function getFieldAliases(): array;

	public function getFieldNameByColumn(string $columnName): ?string;

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public function mapRowFromColumns(array $row): array;

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public function mapVisibleRowFromColumns(array $row): array;

	public function getNote(): ?string;

	public function getDescription(): ?string;

	public function getParentCollection(): ?string;

	public function getFileDefinitionLocation(): ?string;

	/**
	 * @return list<array{name: ?string, fields: non-empty-list<string>, unique: bool}>
	 */
	public function getIndexes(): array;
}
