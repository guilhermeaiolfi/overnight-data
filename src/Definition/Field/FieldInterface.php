<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Field\Generator\FieldGeneratorInterface;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\Mapper\StorageType;

/**
 * Read-only field definition contract.
 */
interface FieldInterface
{
	public function getName(): string;

	public function getAlias(): string;

	public function getGeneratedFromRelation(): ?string;

	public function getType(): string;

	public function getColumn(): string;

	public function isHidden(): bool;

	public function isPrimaryKey(): bool;

	public function isAutoIncrement(): bool;

	/**
	 * @return array{class: class-string<FieldGeneratorInterface>, arg: mixed, when: int}|null
	 */
	public function getGenerator(): ?array;

	public function hasGenerator(): bool;

	public function isDatabaseGenerated(): bool;

	public function isGeneratedWhen(int $when): bool;

	public function getGeneratorSequence(): ?string;

	public function isNullable(): bool;

	public function isUnique(): bool;

	public function isIndexed(): bool;

	public function getNumericPrecision(): ?int;

	public function getNumericScale(): ?int;

	public function isUnsigned(): bool;

	public function getDataType(): string|StorageType|null;

	public function getDefault(): mixed;

	public function hasDefault(): bool;

	public function castDefault(): bool;

	public function getDefaultValue(): mixed;

	public function getMaxLength(): int;

	public function isFilterable(): bool;

	public function isSearchable(): ?bool;

	public function getSensible(): bool;

	public function isRequired(): bool;

	public function hasTypecast(): bool;

	/**
	 * @return array<mixed>|string|null
	 */
	public function getTypecast(): array|string|null;

	public function getValidation(): ?string;

	/**
	 * @return array<string, string>
	 */
	public function getValidationMessages(): array;

	public function getDescription(): ?string;

	public function getMetadata(string $key, mixed $default = null): mixed;

	public function hasMetadata(string $key): bool;

	public function hasPlugin(string $class): bool;

	/**
	 * @template T of DefinitionPlugin
	 * @param class-string<T> $class
	 * @return T|null
	 */
	public function getPlugin(string $class): ?DefinitionPlugin;

	public function getParent(): DefinitionInterface;
}
