<?php

declare(strict_types=1);

namespace ON\Data\Query;

use ON\Data\Query\Relation\RelationRef;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\ValueNodeInterface;

/** @internal Execution requirements of a routed selection. */
enum ProjectionMode
{
	case Sql;
	case Row;
	case Records;

	public static function forQuery(SelectQuery $query, bool $managed = false): self
	{
		if ($query->hasSelectedRelations()) {
			return self::Records;
		}

		$managed = $managed || $query->isWritable();
		foreach ($query->getSelections() as $item) {
			$expression = $item->getExpression();
			if ($expression instanceof ValueNodeInterface && ! self::isSql($expression)) {
				return $managed ? self::Records : self::Row;
			}
			if ($managed && ! $item->isDefault() && $item->getFieldRef()?->getSource() instanceof RelationRef) {
				return self::Records;
			}
		}

		if ($managed && $query->getFetchSchema()?->getFields(public: false)) {
			return self::Records;
		}

		return self::Sql;
	}

	public static function isSql(ValueNodeInterface $node): bool
	{
		if (! $node instanceof ObjectNode) {
			return ! $node instanceof ComputedNode;
		}
		foreach ($node->children as $child) {
			if (! self::isSql($child)) {
				return false;
			}
		}

		return $node->children !== [];
	}
}
