<?php

declare(strict_types=1);

namespace ON\Data\Definition\Collection;

use Closure;
use LogicException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Field\FieldMap;
use ON\Data\Definition\Registry;

/** @internal A collection whose fields form a composite key derived from its definition sources. */
final class ComputedCollection extends Collection
{
	/**
	 * @param Closure(): array<int|string, non-empty-list<FieldInterface>> $readSources
	 */
	public static function fromSources(Registry $registry, string $name, Closure $readSources): self
	{
		$definition = self::defaultDefinition($name);
		$collection = self::fromDefinition($registry, $name, $definition);
		$collection->fields = FieldMap::computed($collection, static function () use ($name, $readSources): array {
			$fields = [];
			foreach ($readSources() as $field => $sources) {
				$type = $sources[0]->getType();
				foreach ($sources as $source) {
					if ($source->getType() !== $type) {
						throw new InvalidDefinitionDataException(sprintf("Computed collection '%s' has conflicting types for field '%s'.", $name, $field));
					}
				}

				$fields[$field] = Field::createDefinition(['type' => $type]);
			}

			return $fields;
		});

		return $collection;
	}

	protected function readItems(): array
	{
		$fields = $this->getFields()->getDefinitions();

		return array_replace(parent::readItems(), ['fields' => $fields, 'primaryKey' => array_map('strval', array_keys($fields))]);
	}

	public function primaryKey(string ...$fieldNames): Collection
	{
		throw new LogicException(sprintf("The key of computed collection '%s' is defined by its source mapping.", $this->getName()));
	}
}
