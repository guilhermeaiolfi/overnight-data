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
	public function numericPrecision(?int $numeric_precision): static
	{
		$this->assertMutable();

		if ($numeric_precision !== null && $numeric_precision < 0) {
			throw new InvalidArgumentException('Numeric precision must be non-negative.');
		}

		return $this->set('numeric_precision', $numeric_precision);
	}

	public function getNumericPrecision(): ?int
	{
		return $this->getNullableInt('numeric_precision');
	}

	public function numericScale(?int $numeric_scale): static
	{
		$this->assertMutable();

		if ($numeric_scale !== null && $numeric_scale < 0) {
			throw new InvalidArgumentException('Numeric scale must be non-negative.');
		}

		return $this->set('numeric_scale', $numeric_scale);
	}

	public function getNumericScale(): ?int
	{
		return $this->getNullableInt('numeric_scale');
	}

	public function decimal(int $precision, int $scale = 0): static
	{
		$this->assertMutable();

		if ($precision < 1) {
			throw new InvalidArgumentException('Decimal precision must be at least 1.');
		}

		if ($scale < 0) {
			throw new InvalidArgumentException('Numeric scale must be non-negative.');
		}

		if ($scale > $precision) {
			throw new InvalidArgumentException('Decimal scale cannot exceed precision.');
		}

		return $this->setMany([
			'numeric_precision' => $precision,
			'numeric_scale' => $scale,
		]);
	}

	public function unsigned(bool $unsigned = true): static
	{
		return $this->set('unsigned', $unsigned);
	}

	public function isUnsigned(): bool
	{
		return $this->getBool('unsigned');
	}

	public function autoIncrement(bool $auto_increment): static
	{
		$this->assertMutable();

		if ($auto_increment) {
			return $this->generator(DatabaseGenerator::class, null, When::INSERT);
		}

		$config = $this->getGenerator();
		if ($config !== null && is_a($config['class'], DatabaseGenerator::class, true)) {
			return $this->setMany([
				'auto_increment' => false,
				'generator' => null,
			]);
		}

		return $this->set('auto_increment', false);
	}

	public function isAutoIncrement(): bool
	{
		if ($this->getBool('auto_increment')) {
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
	): static {
		$this->assertMutable();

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

		return $this->setMany([
			'generator' => [
				'class' => $class,
				'arg' => $arg,
				'when' => $when,
			],
			'auto_increment' => is_a($class, DatabaseGenerator::class, true),
		]);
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

		return $this->getBool('auto_increment');
	}

	public function isGeneratedWhen(int $when): bool
	{
		$config = $this->getGenerator();
		if ($config !== null) {
			return When::includes($config['when'], $when);
		}

		return $this->getBool('auto_increment') && $when === When::INSERT;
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

	public function filterable(bool $filterable = true): static
	{
		return $this->set('filterable', $filterable);
	}

	public function isFilterable(): bool
	{
		return $this->getBool('filterable', true);
	}

	public function dataType(string|StorageType|null $data_type): static
	{
		if ($data_type instanceof StorageType) {
			return $this->set('data_type', [
				'__storage_type' => [
					'kind' => $data_type->kind->value,
					'length' => $data_type->length,
					'precision' => $data_type->precision,
					'scale' => $data_type->scale,
					'unsigned' => $data_type->unsigned,
				],
			]);
		}

		return $this->set('data_type', $data_type);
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

	public function default(mixed $default, bool $castDefault = true): static
	{
		$this->assertMutable();
		$stored = $default instanceof SqlDefault ? $default->toArray() : $default;

		return $this->setMany([
			'default' => $stored,
			'castDefault' => $castDefault,
		]);
	}

	public function getDefault(): mixed
	{
		$value = $this->get('default');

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
		return $this->has('default');
	}

	public function castDefault(): bool
	{
		return $this->getBool('castDefault');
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
		return $this->set('max_length', $max_length);
	}

	public function getMaxLength(): int
	{
		return $this->getInt('max_length', 255);
	}

	public function nullable(bool $nullable): static
	{
		return $this->set('nullable', $nullable);
	}

	public function isNullable(): bool
	{
		return $this->getBool('nullable');
	}

	public function hidden(bool $hidden): static
	{
		return $this->set('hidden', $hidden);
	}

	public function isHidden(): bool
	{
		return $this->getBool('hidden');
	}

	public function unique(bool $unique): static
	{
		return $this->set('unique', $unique);
	}

	public function isUnique(): bool
	{
		return $this->getBool('unique');
	}

	public function indexed(bool $indexed): static
	{
		return $this->set('indexed', $indexed);
	}

	public function isIndexed(): bool
	{
		return $this->getBool('indexed');
	}
}
