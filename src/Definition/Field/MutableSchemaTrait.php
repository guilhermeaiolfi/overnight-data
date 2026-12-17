<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use InvalidArgumentException;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Field\Generator\FieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\GeneratorDefinitionArgInterface;
use ON\Data\Definition\Field\Generator\NowGenerator;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Mapper\StorageType;

/**
 * Mutable schema setters shared by {@see MutableField} and custom mutable field subclasses.
 */
trait MutableSchemaTrait
{
	public function numericPrecision(?int $numeric_precision): static
	{
		if ($numeric_precision !== null && $numeric_precision < 0) {
			throw new InvalidArgumentException('Numeric precision must be non-negative.');
		}

		$this->numericPrecision = $numeric_precision;

		return $this;
	}

	public function numericScale(?int $numeric_scale): static
	{
		if ($numeric_scale !== null && $numeric_scale < 0) {
			throw new InvalidArgumentException('Numeric scale must be non-negative.');
		}

		$this->numericScale = $numeric_scale;

		return $this;
	}

	public function decimal(int $precision, int $scale = 0): static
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

		$this->numericPrecision = $precision;
		$this->numericScale = $scale;

		return $this;
	}

	public function unsigned(bool $unsigned = true): static
	{
		$this->unsigned = $unsigned;

		return $this;
	}

	public function autoIncrement(bool $auto_increment): static
	{
		$this->autoIncrement = $auto_increment;

		if ($auto_increment) {
			return $this->generator(DatabaseGenerator::class, null, When::INSERT);
		}

		if ($this->generator !== null && is_a($this->generator['class'], DatabaseGenerator::class, true)) {
			$this->generator = null;
		}

		return $this;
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

	public function filterable(bool $filterable = true): static
	{
		$this->filterable = $filterable;

		return $this;
	}

	public function dataType(string|StorageType|null $data_type): static
	{
		$this->dataType = $data_type;

		return $this;
	}

	public function default(mixed $default, bool $castDefault = true): static
	{
		$this->default = $default instanceof SqlDefault
			? $default
			: PlainData::sanitize($default, 'field.default');
		$this->hasDefault = true;
		$this->castDefault = $castDefault;

		return $this;
	}

	public function defaultValue(mixed $default_value): static
	{
		return $this->default($default_value, false);
	}

	public function maxLength(int $max_length): static
	{
		$this->maxLength = $max_length;

		return $this;
	}

	public function nullable(bool $nullable): static
	{
		$this->nullable = $nullable;

		return $this;
	}

	public function hidden(bool $hidden): static
	{
		$this->hidden = $hidden;

		return $this;
	}

	public function unique(bool $unique): static
	{
		$this->unique = $unique;

		return $this;
	}

	public function indexed(bool $indexed): static
	{
		$this->indexed = $indexed;

		return $this;
	}
}
