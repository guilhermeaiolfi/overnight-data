<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Field\Generator\FieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\GeneratorDefinitionArgInterface;
use ON\Data\Definition\Field\Generator\NowGenerator;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Mapper\StorageType;
use ON\Data\Mapper\StorageTypeKind;

trait SchemaTrait
{
	public static function schemaDefaults(): array
	{
		return [
			'nullable' => false,
			'hidden' => false,
			'unique' => false,
			'indexed' => false,
			'max_length' => 255,
			'numeric_precision' => null,
			'numeric_scale' => null,
			'unsigned' => false,
			'default' => null,
			'has_default' => false,
			'castDefault' => false,
			'data_type' => null,
			'auto_increment' => false,
			'generator' => null,
			'filterable' => true,
		];
	}

	public function numericPrecision(?int $numeric_precision): self
	{
		if ($numeric_precision !== null && $numeric_precision < 0) {
			throw new InvalidArgumentException('Numeric precision must be non-negative.');
		}

		$this->set('numeric_precision', $numeric_precision);

		return $this;
	}

	public function getNumericPrecision(): ?int
	{
		$value = $this->get('numeric_precision');

		return $value === null ? null : (int) $value;
	}

	public function numericScale(?int $numeric_scale): self
	{
		if ($numeric_scale !== null && $numeric_scale < 0) {
			throw new InvalidArgumentException('Numeric scale must be non-negative.');
		}

		$this->set('numeric_scale', $numeric_scale);

		return $this;
	}

	public function getNumericScale(): ?int
	{
		$value = $this->get('numeric_scale');

		return $value === null ? null : (int) $value;
	}

	public function decimal(int $precision, int $scale = 0): self
	{
		if ($precision < 1) {
			throw new InvalidArgumentException('Decimal precision must be at least 1.');
		}

		if ($scale < 0) {
			throw new InvalidArgumentException('Numeric scale must be non-negative.');
		}

		if ($scale > $precision) {
			throw new InvalidArgumentException('Decimal scale cannot exceed precision.');
		}

		$this->set('numeric_precision', $precision);
		$this->set('numeric_scale', $scale);

		return $this;
	}

	public function unsigned(bool $unsigned = true): self
	{
		$this->set('unsigned', $unsigned);

		return $this;
	}

	public function isUnsigned(): bool
	{
		return (bool) $this->get('unsigned');
	}

	public function autoIncrement(bool $auto_increment): self
	{
		$this->set('auto_increment', $auto_increment);

		if ($auto_increment) {
			return $this->generator(DatabaseGenerator::class, null, When::INSERT);
		}

		$config = $this->getGenerator();
		if ($config !== null && is_a($config['class'], DatabaseGenerator::class, true)) {
			$this->set('generator', null);
		}

		return $this;
	}

	public function isAutoIncrement(): bool
	{
		if ((bool) $this->get('auto_increment')) {
			return true;
		}

		return $this->isDatabaseGenerated() && $this->isGeneratedWhen(When::INSERT);
	}

	/**
	 * Declare how this field's value is produced.
	 *
	 * Definitions stay array-backed: instances are flattened to class + arg.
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
	): self {
		if ($generator instanceof FieldGeneratorInterface) {
			$class = $generator::class;
			if ($arg === null) {
				if (! $generator instanceof GeneratorDefinitionArgInterface) {
					throw new InvalidArgumentException(sprintf(
						'Generator instance "%s" must implement %s (or pass an explicit $arg) so definitions can be stored as arrays.',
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

		$this->set('generator', [
			'class' => $class,
			'arg' => $arg,
			'when' => $when,
		]);
		$this->set('auto_increment', is_a($class, DatabaseGenerator::class, true));

		return $this;
	}

	/**
	 * @return array{class: class-string<FieldGeneratorInterface>, arg: mixed, when: int}|null
	 */
	public function getGenerator(): ?array
	{
		$config = $this->get('generator');
		if (! is_array($config)) {
			return null;
		}

		$class = $config['class'] ?? null;
		$when = $config['when'] ?? null;
		if (! is_string($class) || $class === '' || ! is_int($when) || $when <= 0) {
			return null;
		}

		/** @var class-string<FieldGeneratorInterface> $class */
		return [
			'class' => $class,
			'arg' => $config['arg'] ?? null,
			'when' => $when,
		];
	}

	public function hasGenerator(): bool
	{
		return $this->getGenerator() !== null;
	}

	public function isDatabaseGenerated(): bool
	{
		$config = $this->getGenerator();
		if ($config !== null) {
			return is_a($config['class'], DatabaseGenerator::class, true);
		}

		// Legacy definitions that only set auto_increment.
		return (bool) $this->get('auto_increment');
	}

	public function isGeneratedWhen(int $when): bool
	{
		$config = $this->getGenerator();
		if ($config !== null) {
			return When::includes($config['when'], $when);
		}

		return (bool) $this->get('auto_increment') && $when === When::INSERT;
	}

	public function getGeneratorSequence(): ?string
	{
		$config = $this->getGenerator();
		if ($config === null || ! is_a($config['class'], DatabaseGenerator::class, true)) {
			return null;
		}

		return DatabaseGenerator::sequenceFromArgument($config['arg']);
	}

	public function isPrimaryKey(): bool
	{
		$parent = $this->getParent();

		return $parent instanceof CollectionInterface
			&& $parent->hasPrimaryKey()
			&& in_array($this->getName(), $parent->getPrimaryKey(), true);
	}

	public function filterable(bool $filterable = true): self
	{
		$this->set('filterable', $filterable);

		return $this;
	}

	public function isFilterable(): bool
	{
		return (bool) $this->get('filterable');
	}

	public function dataType(string|StorageType|null $data_type): self
	{
		if ($data_type instanceof StorageType) {
			$this->set('data_type', [
				'__storage_type' => [
					'kind' => $data_type->kind->value,
					'length' => $data_type->length,
					'precision' => $data_type->precision,
					'scale' => $data_type->scale,
					'unsigned' => $data_type->unsigned,
				],
			]);

			return $this;
		}

		$this->set('data_type', $data_type);

		return $this;
	}

	public function getDataType(): string|StorageType|null
	{
		$value = $this->get('data_type');
		if (is_array($value) && isset($value['__storage_type']) && is_array($value['__storage_type'])) {
			$raw = $value['__storage_type'];
			$kind = $raw['kind'] ?? null;
			if (! is_string($kind)) {
				return null;
			}

			return new StorageType(
				kind: StorageTypeKind::from($kind),
				length: isset($raw['length']) ? (int) $raw['length'] : null,
				precision: isset($raw['precision']) ? (int) $raw['precision'] : null,
				scale: isset($raw['scale']) ? (int) $raw['scale'] : null,
				unsigned: (bool) ($raw['unsigned'] ?? false),
			);
		}

		return is_string($value) ? $value : null;
	}

	public function default(mixed $default, bool $castDefault = true): self
	{
		$stored = $default instanceof SqlDefault ? $default->toArray() : $default;
		$this->set('default', $stored);
		$this->set('has_default', true);
		$this->set('castDefault', $castDefault);
		if (array_key_exists('default_value', $this->items)) {
			unset($this->items['default_value']);
		}

		return $this;
	}

	public function getDefault(): mixed
	{
		$value = (bool) $this->get('has_default')
			? $this->get('default')
			: ($this->get('default') ?? $this->get('default_value'));

		if (is_array($value)) {
			$sqlDefault = SqlDefault::fromArray($value);
			if ($sqlDefault !== null) {
				return $sqlDefault;
			}
		}

		return $value;
	}

	public function hasDefault(): bool
	{
		return (bool) $this->get('has_default')
			|| $this->get('default') !== null
			|| $this->get('default_value') !== null;
	}

	public function castDefault(): bool
	{
		return (bool) $this->get('castDefault');
	}

	public function defaultValue(mixed $default_value): self
	{
		return $this->default($default_value, false);
	}

	public function getDefaultValue(): mixed
	{
		return $this->getDefault();
	}

	public function maxLength(int $max_length): self
	{
		$this->set('max_length', $max_length);

		return $this;
	}

	public function getMaxLength(): int
	{
		return (int) $this->get('max_length');
	}

	public function nullable(bool $nullable): self
	{
		$this->set('nullable', $nullable);

		return $this;
	}

	public function isNullable(): bool
	{
		return (bool) $this->get('nullable');
	}

	public function hidden(bool $hidden): self
	{
		$this->set('hidden', $hidden);

		return $this;
	}

	public function isHidden(): bool
	{
		return (bool) $this->get('hidden');
	}

	public function unique(bool $unique): self
	{
		$this->set('unique', $unique);

		return $this;
	}

	public function isUnique(): bool
	{
		return (bool) $this->get('unique');
	}

	public function indexed(bool $indexed): self
	{
		$this->set('indexed', $indexed);

		return $this;
	}

	public function isIndexed(): bool
	{
		return (bool) $this->get('indexed');
	}
}
