<?php

declare(strict_types=1);

namespace ON\Data\Query\Expression;

use LogicException;
use ON\Data\Query\Exception\UnknownQueryMemberException;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SourceMap;

/** A relative path waiting for its parent's destination. Never a SQL expression. */
final class DeferredRef implements SelectionExpressionInterface
{
	/** @var array<string, self> */
	private array $children = [];

	public function __construct(private readonly RelationRef $source, private readonly string $path)
	{
	}

	public function getSource(): RelationRef
	{
		return $this->source;
	}

	public function __get(string $name): self
	{
		if ($name === '' || str_contains($name, '.')) {
			throw UnknownQueryMemberException::forDefinition($name, $this->source->getName());
		}

		return $this->children[$name] ??= new self($this->source, $this->path . '.' . $name);
	}

	public function getSelectionKey(): string
	{
		return $this->path;
	}

	public function rebind(SourceMap $sources): self
	{
		$target = $sources->remap($this->source);
		$ref = $target instanceof RelationRef ? $target->resolvePath($this->path) : null;

		return $ref instanceof self ? $ref : throw new LogicException('A deferred path requires a row-dependent parent.');
	}
}
