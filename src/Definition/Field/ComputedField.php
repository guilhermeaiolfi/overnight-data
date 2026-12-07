<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use Closure;
use LogicException;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Internal\DefinitionFactory;

/** @internal */
final class ComputedField extends Field
{
	/** @var Closure(): array<string, mixed> */
	private Closure $readDefinition;

	/** @param Closure(): array<string, mixed> $readDefinition */
	public static function fromSource(DefinitionInterface $owner, string $name, Closure $readDefinition): self
	{
		$slot = [];
		$field = DefinitionFactory::create($owner, $name, $slot, self::class, FieldInterface::class, 'field');
		assert($field instanceof self);
		$field->readDefinition = $readDefinition;

		return $field;
	}

	protected function readItems(): array
	{
		return ($this->readDefinition)();
	}

	public function set(array|int|string $keys, mixed $value = null): static
	{
		throw new LogicException(sprintf("Field '%s' is defined by its source mapping.", $this->getName()));
	}

	public function delete(array|int|string $keys): static
	{
		throw new LogicException(sprintf("Field '%s' is defined by its source mapping.", $this->getName()));
	}
}
