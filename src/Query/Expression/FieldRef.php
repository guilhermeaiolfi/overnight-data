<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

use LogicException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;

final class FieldRef extends AbstractAggregateableExpression
{
	public function __construct(
		private readonly FieldSourceInterface $source,
		private readonly FieldInterface $field,
	) {
	}

	public function getSource(): FieldSourceInterface
	{
		return $this->source;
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
		$sources->field($source, $this->getName());

		return $source === $this->source ? $this : $source->field($this->getName());
	}
}
