<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Field\Generator\FieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;

/**
 * Structurally read-only schema state and getters shared by {@see Field} and mutable field subclasses.
 */
trait SchemaTrait
{
	protected bool $nullable = false;

	protected bool $hidden = false;

	protected bool $unique = false;

	protected bool $indexed = false;

	protected int $maxLength = 255;

	protected ?int $numericPrecision = null;

	protected ?int $numericScale = null;

	protected bool $unsigned = false;

	protected mixed $default = null;

	protected bool $hasDefault = false;

	protected bool $castDefault = false;

	protected string|StorageType|null $dataType = null;

	protected bool $autoIncrement = false;

	/** @var array{class: class-string<FieldGeneratorInterface>, arg: mixed, when: int}|null */
	protected ?array $generator = null;

	protected bool $filterable = true;

	/**
	 * @return array<string, mixed>
	 */
	protected function exportSchemaState(): array
	{
		return [
			'nullable' => $this->nullable,
			'hidden' => $this->hidden,
			'unique' => $this->unique,
			'indexed' => $this->indexed,
			'max_length' => $this->maxLength,
			'numeric_precision' => $this->numericPrecision,
			'numeric_scale' => $this->numericScale,
			'unsigned' => $this->unsigned,
			'default' => $this->default instanceof SqlDefault ? $this->default->toArray() : $this->default,
			'has_default' => $this->hasDefault,
			'castDefault' => $this->castDefault,
			'data_type' => $this->dataType instanceof StorageType
				? [
					'__storage_type' => [
						'kind' => $this->dataType->kind->value,
						'length' => $this->dataType->length,
						'precision' => $this->dataType->precision,
						'scale' => $this->dataType->scale,
						'unsigned' => $this->dataType->unsigned,
					],
				]
				: $this->dataType,
			'auto_increment' => $this->autoIncrement,
			'generator' => $this->generator,
			'filterable' => $this->filterable,
		];
	}

	/**
	 * @param array<string, mixed> $state
	 */
	protected function hydrateSchemaState(array $state): void
	{
		$this->nullable = (bool) ($state['nullable'] ?? false);
		$this->hidden = (bool) ($state['hidden'] ?? false);
		$this->unique = (bool) ($state['unique'] ?? false);
		$this->indexed = (bool) ($state['indexed'] ?? false);
		$this->maxLength = isset($state['max_length']) ? (int) $state['max_length'] : 255;
		$this->numericPrecision = isset($state['numeric_precision']) ? (int) $state['numeric_precision'] : null;
		$this->numericScale = isset($state['numeric_scale']) ? (int) $state['numeric_scale'] : null;
		$this->unsigned = (bool) ($state['unsigned'] ?? false);
		$this->filterable = array_key_exists('filterable', $state) && $state['filterable'] !== null ? (bool) $state['filterable'] : true;
		$this->castDefault = (bool) ($state['castDefault'] ?? false);

		$hasDefaultFlag = (bool) ($state['has_default'] ?? false);
		$rawDefault = $hasDefaultFlag
			? ($state['default'] ?? null)
			: ($state['default'] ?? $state['default_value'] ?? null);
		$this->hasDefault = $hasDefaultFlag
			|| array_key_exists('default', $state) && $state['default'] !== null
			|| array_key_exists('default_value', $state) && $state['default_value'] !== null;

		if (is_array($rawDefault)) {
			$sqlDefault = SqlDefault::fromArray($rawDefault);
			$this->default = $sqlDefault ?? PlainData::sanitizeArray($rawDefault, 'field.default');
		} else {
			$this->default = PlainData::sanitize($rawDefault, 'field.default');
		}

		$rawDataType = $state['data_type'] ?? null;
		if (is_array($rawDataType) && isset($rawDataType['__storage_type']) && is_array($rawDataType['__storage_type'])) {
			$raw = $rawDataType['__storage_type'];
			$kind = $raw['kind'] ?? null;
			$this->dataType = is_string($kind)
				? new StorageType(
					kind: StorageTypeKind::from($kind),
					length: isset($raw['length']) ? (int) $raw['length'] : null,
					precision: isset($raw['precision']) ? (int) $raw['precision'] : null,
					scale: isset($raw['scale']) ? (int) $raw['scale'] : null,
					unsigned: (bool) ($raw['unsigned'] ?? false),
				)
				: null;
		} elseif (is_string($rawDataType)) {
			$this->dataType = $rawDataType;
		} else {
			$this->dataType = null;
		}

		$this->autoIncrement = (bool) ($state['auto_increment'] ?? false);

		$rawGenerator = $state['generator'] ?? null;
		if (is_array($rawGenerator)) {
			$class = $rawGenerator['class'] ?? null;
			$when = $rawGenerator['when'] ?? null;
			if (is_string($class) && $class !== '' && is_int($when) && $when > 0) {
				/** @var class-string<FieldGeneratorInterface> $class */
				$this->generator = [
					'class' => $class,
					'arg' => PlainData::sanitize($rawGenerator['arg'] ?? null, 'field.generator.arg'),
					'when' => $when,
				];
			} else {
				$this->generator = null;
			}
		} else {
			$this->generator = null;
		}
	}

	public function getNumericPrecision(): ?int
	{
		return $this->numericPrecision;
	}

	public function getNumericScale(): ?int
	{
		return $this->numericScale;
	}

	public function isUnsigned(): bool
	{
		return $this->unsigned;
	}

	public function isAutoIncrement(): bool
	{
		if ($this->autoIncrement) {
			return true;
		}

		return $this->isDatabaseGenerated() && $this->isGeneratedWhen(When::INSERT);
	}

	/**
	 * @return array{class: class-string<FieldGeneratorInterface>, arg: mixed, when: int}|null
	 */
	public function getGenerator(): ?array
	{
		return $this->generator;
	}

	public function hasGenerator(): bool
	{
		return $this->generator !== null;
	}

	public function isDatabaseGenerated(): bool
	{
		if ($this->generator !== null) {
			return is_a($this->generator['class'], DatabaseGenerator::class, true);
		}

		return $this->autoIncrement;
	}

	public function isGeneratedWhen(int $when): bool
	{
		if ($this->generator !== null) {
			return When::includes($this->generator['when'], $when);
		}

		return $this->autoIncrement && $when === When::INSERT;
	}

	public function getGeneratorSequence(): ?string
	{
		if ($this->generator === null || ! is_a($this->generator['class'], DatabaseGenerator::class, true)) {
			return null;
		}

		return DatabaseGenerator::sequenceFromArgument($this->generator['arg']);
	}

	public function isPrimaryKey(): bool
	{
		$parent = $this->owner();

		return $parent instanceof Collection
			&& $parent->hasPrimaryKey()
			&& in_array($this->getName(), $parent->getPrimaryKey(), true);
	}

	public function isFilterable(): bool
	{
		return $this->filterable;
	}

	public function getDataType(): string|StorageType|null
	{
		return $this->dataType;
	}

	public function getDefault(): mixed
	{
		return $this->default;
	}

	public function hasDefault(): bool
	{
		return $this->hasDefault;
	}

	public function castDefault(): bool
	{
		return $this->castDefault;
	}

	public function getDefaultValue(): mixed
	{
		return $this->getDefault();
	}

	public function getMaxLength(): int
	{
		return $this->maxLength;
	}

	public function isNullable(): bool
	{
		return $this->nullable;
	}

	public function isHidden(): bool
	{
		return $this->hidden;
	}

	public function isUnique(): bool
	{
		return $this->unique;
	}

	public function isIndexed(): bool
	{
		return $this->indexed;
	}
}
