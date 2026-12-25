<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Schema\Exception\InvalidSchemaException;

/** A row-dependent relation whose target schema resolves per encountered destination at fetch time. */
final class DeferredRelationNode extends AbstractRelationNode
{
	/** @var list<string> */
	private readonly array $deferredPaths;

	/** @param list<string> $deferredPaths */
	public function __construct(
		string $path,
		CollectionInterface $ownerCollection,
		string $relationName,
		array $deferredPaths = [],
		bool $skipWhenMissing = false,
		bool $requiresQueryConstraints = false,
		bool $visible = true,
		?RelationInterface $origin = null,
	) {
		parent::__construct($path, $ownerCollection, $relationName, $skipWhenMissing, $requiresQueryConstraints, $visible, $origin);

		if ($this->getRelationPath()->destination !== null) {
			throw new InvalidSchemaException("Relation '{$path}' has a fixed destination and requires RelationNode.");
		}

		$normalized = [];
		foreach ($deferredPaths as $key => $field) {
			if (! is_int($key) || ! is_string($field) || $field === '') {
				throw new InvalidSchemaException("Row-dependent relation '{$path}' requires a list of logical field paths.");
			}
			$normalized[] = $field;
		}
		$this->deferredPaths = $normalized;
	}

	/** @return list<string> Paths relative to the resolved destination. Empty selects its defaults. */
	public function getDeferredPaths(): array
	{
		return $this->deferredPaths;
	}
}
