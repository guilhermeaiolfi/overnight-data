<?php

declare(strict_types=1);

namespace ON\Data\Query\Schema;

use InvalidArgumentException;
use ON\Data\Mapper\Support\ArrayPathExpander;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\DeferredRef;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Join;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\LoadBranch;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\AbstractRelationNode;
use ON\Data\Schema\DeferredRelationNode;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\ExpressionNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\ProjectionSelection;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\SchemaFields;

/**
 * Compiles a SelectQuery selection graph into a structural RepresentationSchema
 * (result shape: public paths plus implicit source identities).
 *
 * Keeps the selection lists editable. Origins supply structural keys before loaders
 * add strategy-specific requirements via {@see LoadBranch::requireFields()}.
 * Hidden source primary keys are Implicit
 * fields; non-root identities use a source-qualified path (`company.id`).
 */
final class QueryRepresentationSchemaCompiler
{
	public function compile(SelectQuery $query): RepresentationSchema
	{
		return $this->compileLevel($query->projectionSource());
	}

	private function compileLevel(SelectQuery|RelationRef $level): RepresentationSchema
	{
		$selections = $level->getSelections();
		$resolved = $selections->resolvedProjection();
		$schema = $resolved ?? $this->compileScalars($level);
		$children = [];
		foreach ($level->getRelationRefs() as $child) {
			$name = $child->getName();
			if (($schema->getBindings()[$name] ?? null) instanceof ObjectNode) {
				throw new InvalidSchemaException("Presentation group '{$name}' conflicts with relation '{$name}'.");
			}
			if ($child->hasSelectedSubtree()) {
				$children[] = $this->compileRelation($level, $child, $resolved);
			}
		}

		if ($resolved !== null && $resolved->getRelationNodes() === $children) {
			return $resolved;
		}

		if ($resolved !== null) {
			$schema = $resolved->copyScalarSelections();
		}
		$hidden = [];
		foreach ($children as $node) {
			$schema->addRelation($node);
			if (! $node->isVisible() && $node instanceof RelationNode) {
				$hidden[] = $node;
			}
		}

		// A hidden level promotes its visible children into the parent's output.
		// Reserve those names once, even when there are no matching records.
		$promoted = [];
		while ($hidden !== []) {
			foreach (array_pop($hidden)->getRelatedSchema()->getRelationNodes() as $child) {
				if (! $child->isVisible() && $child instanceof RelationNode) {
					$hidden[] = $child;

					continue;
				}
				$name = $child->getPath();
				$existing = $schema->getBindings()[$name] ?? null;
				$visible = $existing instanceof AbstractRelationNode ? $existing->isVisible() : $existing !== null;
				if (isset($promoted[$name]) || $visible) {
					throw RelationSelectionException::ambiguousPromotion(implode('.', $level->getPath()) ?: 'root', $name);
				}
				$promoted[$name] = true;
			}
		}
		$schema->finishProjection();
		$selections->bindProjection($schema);

		return $schema;
	}

	private function compileRelation(
		SelectQuery|RelationRef $level,
		RelationRef $child,
		?RepresentationSchema $resolved,
	): AbstractRelationNode {
		$name = $child->getName();
		$origin = $level instanceof RelationRef ? $level->getDefinition() : null;
		if ($child->getRelationPath()->destination === null) {
			$deferred = $this->deferredPaths($child);
			$node = $resolved?->hasDeferredRelation($name) ? $resolved->getDeferredRelation($name) : null;
			if ($node !== null
				&& $node->getDefinition() === $child->getDefinition()
				&& $node->isVisible() === $child->isVisible()
				&& $node->requiresQueryConstraints() === $child->hasMembershipConstraints()
				&& $node->getDeferredPaths() === $deferred) {
				return $node;
			}

			return new DeferredRelationNode(
				$name,
				$level->getCollection(),
				$child->getDefinition()->getName(),
				$deferred,
				requiresQueryConstraints: $child->hasMembershipConstraints(),
				visible: $child->isVisible(),
				origin: $origin,
			);
		}

		$relatedSchema = $this->compileLevel($child);
		$node = $resolved?->hasRelation($name) ? $resolved->getRelation($name) : null;
		if ($node !== null
			&& $node->getDefinition() === $child->getDefinition()
			&& $node->isVisible() === $child->isVisible()
			&& $node->hasScalarSelection() === $child->isSelected()
			&& $node->requiresQueryConstraints() === $child->hasMembershipConstraints()
			&& $node->getRelatedSchema() === $relatedSchema) {
			return $node;
		}

		return new RelationNode(
			$name,
			$level->getCollection(),
			$child->getDefinition()->getName(),
			$relatedSchema,
			requiresQueryConstraints: $child->hasMembershipConstraints(),
			visible: $child->isVisible(),
			hasScalarSelection: $child->isSelected(),
			origin: $origin,
		);
	}

	private function compileScalars(SelectQuery|RelationRef $level): RepresentationSchema
	{
		$collection = $level->getCollection();
		$relation = $level instanceof RelationRef ? $level->getDefinition() : null;
		$schema = new RepresentationSchema($collection, origin: $relation);

		if ($level instanceof RelationRef && $level->hasAliasedPath()) {
			$schema->markReadOnly();
		}

		foreach ($level->getSelections()->getAll() as $selection) {
			$selection->assertSource($level);
			$expression = $selection->getExpression();

			if ($expression instanceof ProjectionSelection) {
				$schema->addSelection($expression);

				continue;
			}

			if ($expression instanceof StarExpression) {
				if ($expression->getSource() === $level) {
					foreach (SchemaFields::defaultFields($collection, $relation) as $field) {
						$this->insertField($schema, $field);
					}
				}

				continue;
			}

			$path = $selection->getSelectionKey();
			$segments = $expression instanceof AliasedExpression && $expression->isPath()
				? ArrayPathExpander::parseSegments($path)
				: null;
			$ref = $selection->getFieldRef();
			// Manual joins have no record path. Their values are read-only expressions.
			if ($ref !== null && ! $ref->getSource() instanceof Join) {
				$this->insertField($schema, $this->fieldFromFieldRef($schema, $level, $ref, $path), $segments);

				continue;
			}

			$value = $expression instanceof AliasedExpression ? $expression->getExpression() : $expression;
			if ($value instanceof ValueExpressionInterface && $path !== '') {
				$schema->insert(new ExpressionNode($path, $value, $level), $segments);
			}
		}

		return $schema;
	}

	/** @return list<string> */
	private function deferredPaths(RelationRef $relation): array
	{
		$items = $relation->getSelections()->getAll();
		$only = count($items) === 1 ? $items[0]->getExpression() : null;
		if ($only instanceof StarExpression && $only->getSource() === $relation) {
			return [];
		}
		$paths = [];
		foreach ($items as $item) {
			$selection = $item->getExpression();
			if (! $selection instanceof DeferredRef || $selection->getSource() !== $relation) {
				throw new RelationLoaderException("Dynamic relation '{$relation->getName()}' requires field paths or its default selection.");
			}
			$paths[] = $selection->getSelectionKey();
		}

		return $paths;
	}

	/** @param non-empty-list<string>|null $segments */
	private function insertField(RepresentationSchema $schema, FieldNode $field, ?array $segments = null): void
	{
		if ($segments === null && ! isset($schema->getGroupedPaths()[$field->getPath()])) {
			$existing = $schema->getBindings()[$field->getPath()] ?? null;
			if ($existing instanceof FieldNode
				&& $existing->getCollection() === $field->getCollection()
				&& $existing->getSourcePath() === $field->getSourcePath()
				&& $existing->getFieldName() === $field->getFieldName()) {
				return;
			}
		}

		$schema->insert($field, $segments);
	}

	private function fieldFromFieldRef(
		RepresentationSchema $schema,
		SelectQuery|RelationRef $level,
		FieldRef $fieldRef,
		string $publicPath,
	): FieldNode {
		$source = $fieldRef->getSource();
		if (! $source instanceof QuerySourceInterface) {
			throw new InvalidArgumentException('Projection field sources must be query sources.');
		}
		if ($source !== $level && (! $source instanceof RelationRef || ! $source->isUnder($level))) {
			throw new InvalidSchemaException('Cannot resolve projection source because it does not belong to this query level.');
		}

		if ($source instanceof RelationRef && $source->hasAliasedPath()) {
			$schema->markReadOnly();
		}

		return self::bindReference($level, $fieldRef, $publicPath);
	}

	/** @internal Bind a field on its own query level, including when verifying a reopened selection. */
	public static function bindReference(SelectQuery|RelationRef $level, FieldRef $fieldRef, string $publicPath): FieldNode
	{
		$references = [];
		for ($cursor = $fieldRef->getSource(); $cursor instanceof RelationRef && $cursor !== $level; $cursor = $cursor->getParentRelation()) {
			array_unshift($references, [$cursor->getDefinition(), $cursor->getName()]);
		}

		$origin = $level instanceof RelationRef ? $level->getDefinition() : null;

		return SchemaFields::bindField($level->getCollection(), $origin, $fieldRef->getField(), $publicPath, $references);
	}
}
