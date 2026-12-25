<?php

declare(strict_types=1);

namespace ON\Data\Query\Schema;

use InvalidArgumentException;
use ON\Data\Database\Exception\UnsupportedQueryException;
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
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\ExpressionNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ProjectionSelection;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationNode;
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
	public function compile(SelectQuery $query, bool $forWrite = true): RepresentationSchema
	{
		return $this->compileLevel($query, $forWrite);
	}

	private function compileLevel(SelectQuery|RelationRef $level, bool $forWrite): RepresentationSchema
	{
		$selections = $level->getSelections();
		$resolved = $selections->resolvedProjection();
		$children = [];
		foreach ($level->getRelationRefs() as $child) {
			if ($child->hasSelectedSubtree()) {
				$children[] = $this->compileRelation($level, $child, $resolved, $forWrite);
			}
		}

		if ($resolved !== null && $resolved->getRelations() === $children) {
			return $resolved;
		}

		$schema = $resolved?->copyScalarSelections() ?? $this->compileScalars($level, $forWrite);
		foreach ($children as $node) {
			$schema->addRelation($node);
		}
		$schema->finishProjection();
		if ($forWrite) {
			$selections->bindProjection($schema);
		}

		return $schema;
	}

	private function compileRelation(
		SelectQuery|RelationRef $level,
		RelationRef $child,
		?RepresentationSchema $resolved,
		bool $forWrite,
	): RelationNode {
		if ($forWrite && $child->getAlias() !== null) {
			throw RelationSelectionException::aliasRequiresReadOnlyQuery($child);
		}

		$relatedSchema = null;
		$deferred = [];
		if ($child->getRelationPath()->destination !== null) {
			$relatedSchema = $this->compileLevel($child, $forWrite);
		} else {
			if ($forWrite) {
				throw new InvalidSchemaException("Relation '{$child->getName()}' has a row-dependent target and is read-only.");
			}
			$deferred = $this->deferredPaths($child);
		}

		$name = $child->getName();
		$node = $resolved?->hasRelation($name) ? $resolved->getRelation($name) : null;
		if ($node !== null
			&& $node->getDefinition() === $child->getDefinition()
			&& $node->isVisible() === $child->isVisible()
			&& $node->hasScalarSelection() === $child->isSelected()
			&& $node->requiresQueryConstraints() === $child->hasMembershipConstraints()
			&& $node->getDeferredPaths() === $deferred
			&& ($node->hasFixedSchema() ? $node->getRelatedSchema() : null) === $relatedSchema) {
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
			deferredPaths: $deferred,
			origin: $level instanceof RelationRef ? $level->getDefinition() : null,
		);
	}

	private function compileScalars(SelectQuery|RelationRef $level, bool $forWrite): RepresentationSchema
	{
		$collection = $level->getCollection();
		$relation = $level instanceof RelationRef ? $level->getDefinition() : null;
		$schema = new RepresentationSchema($collection, origin: $relation);

		if ($level instanceof RelationRef && $level->hasAliasedPath()) {
			$schema->markReadOnly();
		}

		foreach ($level->getSelections()->getAll() as $selection) {
			$expression = $selection->getExpression();

			if ($expression instanceof ProjectionSelection) {
				$schema->addSelection($expression);

				continue;
			}

			if ($expression instanceof StarExpression) {
				if ($expression->getSource() === $level) {
					$this->addFields($schema, SchemaFields::defaultFields($collection, $relation));
				}

				continue;
			}

			$path = $selection->getSelectionKey();
			$ref = $selection->getFieldRef();
			if ($ref !== null) {
				$field = $this->fieldFromFieldRef($schema, $level, $ref, $path, $forWrite);
				if ($field !== null) {
					$this->addFields($schema, [$field]);
				}

				continue;
			}

			$value = $expression instanceof AliasedExpression ? $expression->getExpression() : $expression;
			$existing = $this->directBinding($schema, $path);
			if ($value instanceof ValueExpressionInterface && $path !== '' && ! $existing instanceof ExpressionNode && ! $existing instanceof FieldNode) {
				$schema->addExpression(new ExpressionNode($path, $value, $level));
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

	/**
	 * @param list<FieldNode> $fields
	 */
	private function addFields(RepresentationSchema $schema, array $fields): void
	{
		foreach ($fields as $field) {
			if ($this->directBinding($schema, $field->getPath()) instanceof FieldNode) {
				continue;
			}

			$schema->addField($field);
		}
	}

	/** A literal alias that collides with a grouped child must reach duplicate-path validation. */
	private function directBinding(RepresentationSchema $schema, string $path): ?RepresentationNode
	{
		return isset($schema->getGroupedPaths()[$path]) ? null : ($schema->getBindings()[$path] ?? null);
	}

	private function fieldFromFieldRef(
		RepresentationSchema $schema,
		SelectQuery|RelationRef $level,
		FieldRef $fieldRef,
		string $publicPath,
		bool $forWrite,
	): ?FieldNode {
		$source = $fieldRef->getSource();
		if ($fieldRef->getSourceRelation() !== null && (! $level instanceof RelationRef || $source !== $level)) {
			throw UnsupportedQueryException::forReason('An exposed field must be selected on its own relation.');
		}
		if ($source instanceof Join) {
			return null;
		}
		if (! $source instanceof QuerySourceInterface) {
			throw new InvalidArgumentException('Projection field sources must be query sources.');
		}
		if ($source !== $level && (! $source instanceof RelationRef || ! $source->isUnder($level))) {
			throw new InvalidSchemaException('Cannot resolve projection source because it does not belong to this query level.');
		}

		if ($source instanceof RelationRef && $source->hasAliasedPath()) {
			if ($forWrite) {
				throw RelationSelectionException::aliasRequiresReadOnlyQuery($source);
			}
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
