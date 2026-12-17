<?php

declare(strict_types=1);

namespace ON\Data\Query;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\RuntimeDefinition;
use ON\Data\Query\Exception\UnknownQueryFieldException;
use ON\Data\Query\Expression\FieldRef;

final class CollectionFieldSource implements FieldSourceInterface
{
	/** @var array<string, FieldRef> */
	private array $fieldRefs = [];

	public function __construct(
		private readonly CollectionInterface $collection,
	) {
		RuntimeDefinition::assertBuilt($collection, 'CollectionFieldSource');
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	/**
	 * @return list<string>
	 */
	public function getPath(): array
	{
		return [];
	}

	public function field(string $name): FieldRef
	{
		$name = trim($name);
		if ($name === '') {
			throw new InvalidArgumentException('CollectionFieldSource::field() requires a non-empty field name.');
		}

		if (isset($this->fieldRefs[$name])) {
			return $this->fieldRefs[$name];
		}

		$field = $this->collection->getField($name);
		if (! $field instanceof FieldInterface) {
			throw UnknownQueryFieldException::forDefinition($name, $this->collection->getName());
		}

		return $this->fieldRefs[$name] = new FieldRef($this, $field);
	}

	public function __get(string $name): FieldRef
	{
		return $this->field($name);
	}
}
