<?php

declare(strict_types=1);

namespace ON\Data\Query\Schema;

use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Selection\SelectionItem;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;

/** @internal Resolve public aliases on a snapshot before authorization and load planning. */
final class ProjectionAliases
{
	public static function needsRouting(SelectQuery|RelationRef $level): bool
	{
		foreach ($level->getSelections()->dottedAliases() as [$name]) {
			if (self::hasRelation($level, $name)) {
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

	public static function targetsRelation(SelectQuery|RelationRef $level, SelectionItem $item): bool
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

	/** @param list<SelectionItem> $items */
	public static function apply(SelectQuery|RelationRef $target, array $items, SourceMap $sources): void
	{
		foreach ($items as $item) {
			$level = $target;
			$alias = $tail = $item->getSelectionKey();
			$field = $item->getFieldRef()?->rebind($sources->withoutFieldInspection());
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
			$level->getSelections()->addItem($item->withExpression($field->rebind($sources)->as($tail)));
		}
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
