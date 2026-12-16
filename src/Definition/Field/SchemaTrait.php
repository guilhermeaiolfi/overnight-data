<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use InvalidArgumentException;
use ON\Data\Definition\Collection\AbstractCollection;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Field\Generator\FieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\GeneratorDefinitionArgInterface;
use ON\Data\Definition\Field\Generator\NowGenerator;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;

trait SchemaTrait
{
	private bool $nullable = false;

	private bool $hidden = false;

	private bool $unique = false;

	private bool $indexed = false;

	private int $maxLength = 255;

	private ?int $numericPrecision = null;

	private ?int $numericScale = null;

	private bool $unsigned = false;

	private mixed $default = null;

	private bool $hasDefault = false;

	private bool $castDefault = false;

	private string|StorageType|null $dataType = null;

	private bool $autoIncrement = false;

	/** @var array{class: class-string<FieldGeneratorInterface>, arg: mixed, when: int}|null */
	private ?array $generator = null;

	private bool $filterable = true;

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

	public function numericPrecision(?int $numeric_precision): static
	{
		$this->assertMutable('numericPrecision');

		if ($numeric_precision !== null && $numeric_precision < 0) {
			throw new InvalidArgumentException('Numeric precision must be non-negative.');
		}

		$this->numericPrecision = $numeric_precision;

		return $this;
	}

	public function getNumericPrecision(): ?int
	{
		return $this->numericPrecision;
	}

	public function numericScale(?int $numeric_scale): static
	{
		$this->assertMutable('numericScale');

		if ($numeric_scale !== null && $numeric_scale < 0) {
			throw new InvalidArgumentException('Numeric scale must be non-negative.');
		}

		$this->numericScale = $numeric_scale;

		return $this;
	}

	public function getNumericScale(): ?int
	{
		return $this->numericScale;
	}

	public function decimal(int $precision, int $scale = 0): static
	{
		$this->assertMutable('decimal');

		if ($precision < 1) {
			throw new InvalidArgumentException('Decimal precision must be at least 1.');
		}

		if ($scale < 0) {
			throw new InvalidArgumentException('Numeric scale must be non-negative.');
		}

		if ($scale > $precision) {
			throw new InvalidArgumentException('Decimal scale cannot exceed precision.');
		}

		$this->numericPrecision = $precision;
		$this->numericScale = $scale;

		return $this;
	}

	public function unsigned(bool $unsigned = true): static
	{
		$this->assertMutable('unsigned');
		$this->unsigned = $unsigned;

		return $this;
	}

	public function isUnsigned(): bool
	{
		return $this->unsigned;
	}

	public function autoIncrement(bool $auto_increment): static
	{
		$this->assertMutable('autoIncrement');
		$this->autoIncrement = $auto_increment;

		if ($auto_increment) {
			return $this->generator(DatabaseGenerator::class, null, When::INSERT);
		}

		if ($this->generator !== null && is_a($this->generator['class'], DatabaseGenerator::class, true)) {
			$this->generator = null;
		}

		return $this;
	}

	public function isAutoIncrement(): bool
	{
		if ($this->autoIncrement) {
			return true;
		}

		return $this->isDatabaseGenerated() && $this->isGeneratedWhen(When::INSERT);
	}

	/**
	 * Declare how this field's value is produced.
	 *
	 * Definitions stay serializable as plain data: instances are flattened to class + arg.
	 * `$arg` may be a scalar, list (constructor args), or associative config array.
	 *
	 * @param class-string<FieldGeneratorInterface>|FieldGeneratorInterface $generator
	 *        Use {@see DatabaseGenerator} for DB-owned values (optional $arg = sequence name).
	 *        Use {@see UuidGenerator}, {@see NowGenerator}, or another {@see PhpFieldGeneratorInterface} for PHP values.
	 * @param int|null $when Bitmask of {@see When} flags; defaults to {@see When::INSERT}
	 */
	public function generator(
		string|FieldGeneratorInterface $generator,
		mixed $arg = null,
		?int $when = null,
	): static {
		$this->assertMutable('generator');

		if ($generator instanceof FieldGeneratorInterface) {
			$class = $generator::class;
			if ($arg === null) {
				if (! $generator instanceof GeneratorDefinitionArgInterface) {
					throw new InvalidArgumentException(sprintf(
						'Generator instance "%s" must implement %s (or pass an explicit $arg) so definitions can be serialized.',
						$class,
						GeneratorDefinitionArgInterface::class,
					));
				}

				$arg = $generator->getDefinitionArg();
			}
		} else {
			$class = trim($generator);
		}

		if ($class === '' || ! is_a($class, FieldGeneratorInterface::class, true)) {
			throw new InvalidArgumentException(sprintf(
				'Field generator must be a class implementing %s.',
				FieldGeneratorInterface::class,
			));
		}

		$when ??= When::INSERT;
		if ($when <= 0) {
			throw new InvalidArgumentException('Field generator $when must be a positive When bitmask.');
		}

		$sanitizedArg = PlainData::sanitize($arg, 'field.generator.arg');

		/** @var class-string<FieldGeneratorInterface> $class */
		$this->generator = [
			'class' => $class,
			'arg' => $sanitizedArg,
			'when' => $when,
		];
		$this->autoIncrement = is_a($class, DatabaseGenerator::class, true);

		return $this;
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

		return $parent instanceof AbstractCollection
			&& $parent->hasPrimaryKey()
			&& in_array($this->getName(), $parent->getPrimaryKey(), true);
	}

	public function filterable(bool $filterable = true): static
	{
		$this->assertMutable('filterable');
		$this->filterable = $filterable;

		return $this;
	}

	public function isFilterable(): bool
	{
		return $this->filterable;
	}

	public function dataType(string|StorageType|null $data_type): static
	{
		$this->assertMutable('dataType');
		$this->dataType = $data_type;

		return $this;
	}

	public function getDataType(): string|StorageType|null
	{
		return $this->dataType;
	}

	public function default(mixed $default, bool $castDefault = true): static
	{
		$this->assertMutable('default');
		$this->default = $default instanceof SqlDefault
			? $default
			: PlainData::sanitize($default, 'field.default');
		$this->hasDefault = true;
		$this->castDefault = $castDefault;

		return $this;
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

	public function defaultValue(mixed $default_value): static
	{
		return $this->default($default_value, false);
	}

	public function getDefaultValue(): mixed
	{
		return $this->getDefault();
	}

	public function maxLength(int $max_length): static
	{
		$this->assertMutable('maxLength');
		$this->maxLength = $max_length;

		return $this;
	}

	public function getMaxLength(): int
	{
		return $this->maxLength;
	}

	public function nullable(bool $nullable): static
	{
		$this->assertMutable('nullable');
		$this->nullable = $nullable;

		return $this;
	}

	public function isNullable(): bool
	{
		return $this->nullable;
	}

	public function hidden(bool $hidden): static
	{
		$this->assertMutable('hidden');
		$this->hidden = $hidden;

		return $this;
	}

	public function isHidden(): bool
	{
		return $this->hidden;
	}

	public function unique(bool $unique): static
	{
		$this->assertMutable('unique');
		$this->unique = $unique;

		return $this;
	}

	public function isUnique(): bool
	{
		return $this->unique;
	}

	public function indexed(bool $indexed): static
	{
		$this->assertMutable('indexed');
		$this->indexed = $indexed;

		return $this;
	}

	public function isIndexed(): bool
	{
		return $this->indexed;
	}
}
