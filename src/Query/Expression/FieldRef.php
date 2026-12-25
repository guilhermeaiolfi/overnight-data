<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

use LogicException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;

final class FieldRef extends AbstractAggregateableExpression
{
	public function __construct(
		private readonly FieldSourceInterface $source,
		private readonly FieldInterface $field,
		private readonly ?RelationInterface $exposedBy = null,
	) {
	}

	public function getSource(): FieldSourceInterface
	{
		return $this->source;
	}

	/** The link supplying an exposed field within this occurrence. */
	public function getSourceRelation(): ?RelationInterface
	{
		return $this->exposedBy;
	}

	public function getQuery(): SelectQuery
	{
		if ($this->source instanceof QuerySourceInterface) {
			return $this->source->getQuery();
		}

		throw new LogicException('FieldRef is not bound to a SelectQuery source.');
	}

	public function getField(): FieldInterface
	{
		return $this->field;
	}

	public function getName(): string
	{
		return $this->getField()->getName();
	}

	public function getSelectionKey(): string
	{
		return implode('.', $this->getPath());
	}

	/**
	 * @return list<string>
	 */
	public function getPath(): array
	{
		return [
			...$this->source->getPath(),
			$this->getName(),
		];
	}

	public function rebind(SourceMap $sources): self|SourceFieldExpression
	{
		if (! $this->source instanceof QuerySourceInterface) {
			return $this;
		}

		$source = $sources->remap($this->source);
		$exposed = $this->exposedBy;
		if ($exposed !== null && ($item = $sources->intermediate($this->source, $exposed)) !== null) {
			$field = $item->field($this->getName());
			if (! $field instanceof self || $field->getField() !== $this->field) {
				throw UnsupportedQueryException::forReason('The mapped source does not own the exposed field.');
			}

			return $field;
		}
		if ($exposed !== null && (! $source instanceof RelationRef || $source->field($this->getName())->getSourceRelation() !== $exposed)) {
			throw UnsupportedQueryException::forReason('An exposed field needs its own relation source.');
		}
		$owner = null;
		if ($exposed !== null) {
			$parent = $this->field->getParent();
			$owner = $parent instanceof CollectionInterface ? $parent : null;
		}
		$sources->field($source, $this->getName(), $owner);

		return $source === $this->source ? $this : $source->field($this->getName());
	}
}
