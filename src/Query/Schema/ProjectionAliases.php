<?php

declare(strict_types=1);

namespace ON\Data\Query\Schema;

use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Selection\SelectionItem;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\AbstractRelationNode;
use ON\Data\Schema\DeferredRelationNode;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\ValueNodeInterface;

/** @internal Apply relation contributions and relation-targeted aliases on a prepared copy before authorization and compilation. */
final class ProjectionAliases
{
	public static function needsRouting(SelectQuery|RelationRef $level): bool
	{
		foreach ($level->getSelections()->getAll() as $item) {
			if ($item->getExpression() instanceof AbstractRelationNode || self::targetsRelation($level, $item)) {
				return true;
			}
		}
		foreach ($level->getRelationRefs() as $child) {
			if (self::needsRouting($child)) {
				return true;
			}
		}

		return false;
	}

	public static function resolve(SelectQuery|RelationRef $level): void
	{
		$selections = $level->getSelections();
		$contributions = [];
		$routed = [];
		$kept = [];

		foreach ($selections->getAll() as $item) {
			if ($item->getExpression() instanceof AbstractRelationNode) {
				$contributions[] = $item;
			} elseif (self::targetsRelation($level, $item)) {
				$routed[] = $item;
			} else {
				$kept[] = $item;
			}
		}

		if ($contributions !== [] || $routed !== []) {
			$selections->clear();
			foreach ($kept as $item) {
				$selections->addItem($item);
			}
			foreach ($contributions as $item) {
				self::applyContribution($level, $item);
			}
			// Re-check kept items that may now target a newly contributed relation alias.
			if ($contributions !== [] && $kept !== []) {
				$rechecked = [];
				$remaining = [];
				foreach ($selections->getAll() as $item) {
					if (self::targetsRelation($level, $item)) {
						$rechecked[] = $item;
					} else {
						$remaining[] = $item;
					}
				}
				if ($rechecked !== []) {
					$selections->clear();
					foreach ($remaining as $item) {
						$selections->addItem($item);
					}
					array_push($routed, ...$rechecked);
				}
			}
			foreach ($routed as $item) {
				self::routeItem($level, $item);
			}
		}

		foreach ($level->getRelationRefs() as $child) {
			self::resolve($child);
		}
	}

	private static function applyContribution(SelectQuery|RelationRef $level, SelectionItem $item): void
	{
		$node = $item->getExpression();
		assert($node instanceof AbstractRelationNode);

		$path = $node->getPath();
		$relationName = $node->getRelationName();
		$existing = $level->findRelationRef($path);
		if ($existing !== null) {
			if ($existing->getDefinition() !== $node->getDefinition()) {
				throw new InvalidSchemaException("Relation contribution '{$path}' conflicts with relation '{$existing->getDefinition()->getName()}'.");
			}
			$child = $existing;
		} else {
			$child = $level->relation($relationName, $path);
		}

		$tags = $item->getTagSet();
		$meta = $item->getMeta();

		if ($node instanceof DeferredRelationNode) {
			$paths = $node->getDeferredPaths();
			if ($paths === []) {
				if (! $child->isSelected()) {
					$child->load();
				}

				return;
			}

			$child->getSelections()->clearDefault();
			$deferredItems = [];
			foreach ($paths as $deferredPath) {
				$resolved = $child->resolvePath($deferredPath);
				if ($resolved instanceof RelationRef) {
					throw new RelationLoaderException("Dynamic relation '{$child->getName()}' requires field paths or its default selection.");
				}
				$deferredItems[] = $resolved;
			}
			$child->getSelections()->addAll($deferredItems, $tags, $meta);
			$child->load();

			return;
		}

		if (! $node instanceof RelationNode) {
			return;
		}

		$child->getSelections()->clearDefault();
		$childSelections = [];
		foreach ($node->getRelatedSchema()->getNodes() as $childNode) {
			if ($childNode instanceof AbstractRelationNode) {
				$childSelections[] = $childNode;

				continue;
			}
			if ($childNode instanceof ValueNodeInterface) {
				SchemaQueryBuilder::appendNodeSelections($child, $childNode, $childSelections);
			}
		}

		if ($childSelections !== []) {
			$child->getSelections()->addAll($childSelections, $tags, $meta);
		}
		$child->load();
	}

	private static function targetsRelation(SelectQuery|RelationRef $level, SelectionItem $item): bool
	{
		$expression = $item->getExpression();
		if (! $expression instanceof AliasedExpression || ! $expression->isPath()) {
			return false;
		}

		return self::hasRelation($level, explode('.', $expression->getAlias(), 2)[0]);
	}

	private static function hasRelation(SelectQuery|RelationRef $level, string $name): bool
	{
		if ($level->findRelationRef($name) !== null) {
			return true;
		}
		$owner = $level instanceof RelationRef ? $level->getDefinition() : $level->getCollection();
		$member = $owner->resolveMember($name);

		return $member instanceof ResolvedMember && $member->member instanceof RelationInterface;
	}

	private static function routeItem(SelectQuery|RelationRef $target, SelectionItem $item): void
	{
		$level = $target;
		$alias = $tail = $item->getSelectionKey();
		$field = $item->getFieldRef();
		do {
			[$name, $tail] = explode('.', $tail, 2);
			$child = $level->findRelationRef($name) ?? $level->relation($name);
			if ($field instanceof FieldRef && $field->getSource() === $level) {
				$field = self::relatedKey($child, $field);
			}
			$source = $field instanceof FieldRef ? $field->getSource() : null;
			if (! $source instanceof RelationRef || ($source !== $child && ! $source->isUnder($child))) {
				throw new RelationSelectionException("Selection '{$alias}' conflicts with relation '{$name}'. Select a field of that relation or its foreign key.");
			}
			$child->getSelections()->clearDefault();
			$child->load();
			$level = $child;
		} while (str_contains($tail, '.') && self::hasRelation($level, explode('.', $tail, 2)[0]));

		assert($field instanceof FieldRef);
		$level->getSelections()->addItem($item->withExpression($field->as($tail)));
	}

	private static function relatedKey(RelationRef $child, FieldRef $field): ?FieldRef
	{
		$path = $child->getRelationPath();
		$link = count($path->steps) === 1 ? $path->fixedStep() : null;
		if ($link === null || $link->cardinality->isMany() || $link->referenceSide !== ReferenceSide::SOURCE) {
			return null;
		}
		foreach ($link->keys->getPairs() as $pair) {
			if ($pair['left'] === $field->getName()) {
				return $child->field($pair['right']);
			}
		}

		return null;
	}
}
