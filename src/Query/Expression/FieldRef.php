<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

use LogicException;
use ON\Data\Database\Exception\UnsupportedQueryException;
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
		private readonly ?RelationInterface $role = null,
	) {
	}

	public function getSource(): FieldSourceInterface
	{
		return $this->source;
	}

	/** The link supplying an exposed field within this occurrence. */
	public function getSourceRelation(): ?RelationInterface
	{
		return $this->role;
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
		return $this->field->getName();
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
		if ($this->role !== null && (! $source instanceof RelationRef || $source->field($this->getName())->getSourceRelation() !== $this->role)) {
			throw UnsupportedQueryException::forReason('An exposed field needs its own relation source.');
		}
		$sources->field($source, $this->getName(), $this->role);

		return $source === $this->source ? $this : $source->field($this->getName());
	}
}
