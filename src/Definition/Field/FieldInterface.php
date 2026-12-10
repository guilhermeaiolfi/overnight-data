<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Field\Generator\FieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Mapper\StorageType;

interface FieldInterface
{
	public function getName(): string;

	public function alias(string $alias): self;

	public function getAlias(): string;

	public function setGeneratedFromRelation(?string $name): self;

	public function getGeneratedFromRelation(): ?string;

	public function type(string $type): self;

	public function getType(): string;

	public function column(string $column): self;

	public function getColumn(): string;

	public function hidden(bool $hidden): self;

	public function isHidden(): bool;

	public function isPrimaryKey(): bool;

	public function autoIncrement(bool $autoIncrement): self;

	public function isAutoIncrement(): bool;

	/**
	 * @param class-string<FieldGeneratorInterface>|FieldGeneratorInterface $generator
	 * @param int|null $when Bitmask of {@see When} flags
	 */
	public function generator(
		string|FieldGeneratorInterface $generator,
		mixed $arg = null,
		?int $when = null,
	): self;

	/**
	 * @return array{class: class-string<FieldGeneratorInterface>, arg: mixed, when: int}|null
	 */
	public function getGenerator(): ?array;

	public function hasGenerator(): bool;

	public function isDatabaseGenerated(): bool;

	public function isGeneratedWhen(int $when): bool;

	public function getGeneratorSequence(): ?string;

	public function nullable(bool $nullable): self;

	public function isNullable(): bool;

	public function unique(bool $unique): self;

	public function isUnique(): bool;

	public function indexed(bool $indexed): self;

	public function isIndexed(): bool;

	public function numericPrecision(?int $numericPrecision): self;

	public function getNumericPrecision(): ?int;

	public function numericScale(?int $numericScale): self;

	public function getNumericScale(): ?int;

	public function decimal(int $precision, int $scale = 0): self;

	public function unsigned(bool $unsigned = true): self;

	public function isUnsigned(): bool;

	public function dataType(string|StorageType|null $dataType): self;

	public function getDataType(): string|StorageType|null;

	public function default(mixed $default, bool $castDefault = true): self;

	public function getDefault(): mixed;

	public function hasDefault(): bool;

	public function castDefault(): bool;

	public function defaultValue(mixed $defaultValue): self;

	public function getDefaultValue(): mixed;

	public function maxLength(int $maxLength): self;

	public function getMaxLength(): int;

	public function filterable(bool $filterable = true): self;

	public function isFilterable(): bool;

	public function searchable(bool $searchable = true): self;

	public function isSearchable(): ?bool;

	public function sensible(bool $sensible): self;

	public function getSensible(): bool;

	public function required(bool $required): self;

	public function isRequired(): bool;

	public function hasTypecast(): bool;

	/**
	 * @param array<mixed>|string|null $typecast
	 */
	public function typecast(array|string|null $typecast): self;

	/**
	 * @return array<mixed>|string|null
	 */
	public function getTypecast(): array|string|null;

	/**
	 * Set validation rules (pipe-delimited string, e.g. 'required|email|max:255').
	 *
	 * @param array<string, string> $messages Custom messages keyed by rule shorthand
	 *                                        (e.g. 'required'), field name, field:rule, or rule.*
	 */
	public function validation(?string $rules, array $messages = []): self;

	public function getValidation(): ?string;

	/**
	 * @return array<string, string>
	 */
	public function getValidationMessages(): array;

	public function description(?string $description): self;

	public function getDescription(): ?string;

	public function metadata(string $key, mixed $value = null): mixed;

	public function getParent(): DefinitionInterface;

	public function end(): DefinitionInterface;
}
