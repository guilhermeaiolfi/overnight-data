<?php

declare(strict_types=1);

namespace ON\Data\Query\Schema;

use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;

/** Bind a finite selection relative to one destination, stopping at the next dynamic step. */
final class DeferredSelection
{
	/** @param list<string> $paths */
	public static function bind(SelectQuery|RelationRef $level, array $paths): void
	{
		if ($paths === []) {
			return;
		}
		if ($level instanceof RelationRef && ! $level->hasFixedTarget()) {
			$level->select(...$paths);

			return;
		}

		$collection = $level->getCollection();
		$fields = [];
		$children = [];
		foreach ($paths as $path) {
			$parts = explode('.', $path, 2);
			$name = $parts[0];
			if (isset($parts[1]) && $collection->hasRelation($name)) {
				$children[$name][] = $parts[1];

				continue;
			}
			if (! isset($parts[1]) && ($collection->hasField($name)
				|| ($level instanceof RelationRef && $level->getRelationPath()->exposedField($name) !== null))) {
				$fields[] = $level instanceof RelationRef ? $name : $level->field($name);

				continue;
			}

			throw new RelationLoaderException("Cannot select '{$path}' on destination '{$collection->getName()}'.");
		}

		$level->getSelections()->clear();
		if ($fields !== []) {
			$level->select(...$fields);
		} elseif ($level instanceof RelationRef) {
			$level->load();
		}
		foreach ($children as $name => $suffixes) {
			self::bind($level->relation($name), $suffixes);
		}
	}
}
