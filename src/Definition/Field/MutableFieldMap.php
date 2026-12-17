<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use ON\Data\Definition\Collection\MutableCollection;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Internal\DefinitionFactory;

/**
 * Mutable authoring field map owned by {@see MutableCollection}.
 */
final class MutableFieldMap extends FieldMap
{
	/**
	 * @param class-string<FieldInterface> $class
	 */
	public function createOrReturn(string $name, string $class, ?string $type = null): FieldInterface
	{
		if ($this->parent->hasRelation($name)) {
			throw new DefinitionNameConflictException(
				sprintf(
					"Definition '%s' member name '%s' is already used by a relation. Field and relation member names must be unique within a collection.",
					$this->parent->getName(),
					$name
				)
			);
		}

		if ($this->has($name)) {
			$field = $this->get($name);
			if ($field::class !== $class) {
				throw new InvalidDefinitionClassException(
					sprintf("Cannot redefine field '%s' with class '%s'; stored class is '%s'.", $name, $class, $field::class)
				);
			}

			return $field;
		}

		$field = DefinitionFactory::createAuthoring($this->parent, $name, $class, FieldInterface::class, 'field');
		if ($type !== null && method_exists($field, 'type')) {
			$field->type($type);
		}

		$this->fields[$name] = $field;

		return $field;
	}

	protected function restoreField(string $name, array $entry): FieldInterface
	{
		return DefinitionFactory::restoreAuthoring($this->parent, $name, $entry, FieldInterface::class, 'field');
	}
}
