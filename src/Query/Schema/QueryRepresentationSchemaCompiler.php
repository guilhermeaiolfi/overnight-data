<?php

declare(strict_types=1);

namespace ON\Data\Query\Schema;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\StarExpression;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Join;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\LoadBranch;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Selection\SelectionItem;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationExpressionSchema;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\SchemaFields;

/**
 * Compiles a SelectQuery selection graph into a structural RepresentationSchema
 * (result shape: public paths plus implicit source identities).
 *
 * Does not mutate the query. Origins supply structural keys before loaders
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
		$collection = $level->getCollection();
		$schema = new RepresentationSchema($collection);
		$relationPath = $level instanceof RelationRef ? $level->getRelationPath() : null;

		if ($level instanceof RelationRef && $level->hasAliasedPath()) {
			$schema->markReadOnly();
		}

		foreach ($level->getSelections()->getAll() as $selection) {
			$expression = $selection->getExpression();

			if ($expression instanceof FieldNode) {
				$schema->addField($expression->bind($collection, $relationPath, $expression->getPath()));

				continue;
			}

			if ($expression instanceof ObjectNode) {
				$schema->addObject($expression, $relationPath);

				continue;
			}

			if ($expression instanceof ComputedNode) {
				$schema->addComputed($expression);

				continue;
			}

			if ($expression instanceof StarExpression) {
				if ($expression->getSource() === $level) {
					$this->addFields($schema, SchemaFields::defaultFields($collection));
				}

				continue;
			}

			$publicPath = $selection->getSelectionKey();
			$inner = $expression instanceof AliasedExpression
				? $expression->getExpression()
				: $expression;

			if ($expression instanceof AliasedExpression) {
				$publicPath = $expression->getAlias();
			}

			if ($inner instanceof FieldRef) {
				$field = $this->fieldFromFieldRef($schema, $level, $inner, $publicPath, $forWrite);
				if ($field instanceof RepresentationFieldSchema) {
					$this->addFields($schema, [$field]);
				}

				continue;
			}

			$compiledExpression = $this->expressionFromSelection($level, $selection);
			if ($compiledExpression instanceof RepresentationExpressionSchema) {
				$this->addExpressions($schema, [$compiledExpression]);
			}
		}

		SchemaFields::assemblePrimaryKeyFields($schema, $collection);
		SchemaFields::assembleFlatSourcePrimaryKeys($schema);

		foreach ($level->getRelationRefs() as $child) {
			if (! $child->hasSelectedSubtree()) {
				continue;
			}

			if ($forWrite && $child->getAlias() !== null) {
				throw RelationSelectionException::aliasRequiresReadOnlyQuery($child);
			}

			if (! $child->hasFixedTarget()) {
				if ($forWrite) {
					throw new InvalidSchemaException("Relation '{$child->getName()}' has a row-dependent target and is read-only.");
				}
				$schema->markReadOnly();
			}
			$relatedSchema = $child->hasFixedTarget() ? $this->compileLevel($child, $forWrite) : null;
			$schema->addRelation(new RepresentationRelationSchema(
				$child->getName(),
				$collection,
				$child->getDefinition()->getName(),
				$relatedSchema,
				loadKnowledge: $relatedSchema === null ? RelationLoadKnowledge::Unknown : $this->loadKnowledgeFor($child),
				visible: $child->isVisible(),
				hasScalarSelection: $child->isSelected(),
				relationPath: $child->getRelationPath(),
				deferredPaths: $relatedSchema === null ? $this->deferredPaths($child) : [],
			));
		}

		$schema->seal();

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
			if (! $selection instanceof FieldNode || $selection->getFieldPath() !== $selection->getPath()) {
				throw new RelationLoaderException("Dynamic relation '{$relation->getName()}' requires field paths or its default selection.");
			}
			$paths[] = $selection->getPath();
		}

		return $paths;
	}

	/**
	 * Query relation selections are Full when they load the association as defined.
	 * Any relation-level where / limit / offset means a subset -> Partial.
	 * Order and field lists do not affect membership completeness.
	 */
	private function loadKnowledgeFor(RelationRef $relation): RelationLoadKnowledge
	{
		if (
			$relation->getConditions() !== []
			|| $relation->getLimit() !== null
			|| $relation->hasOffset()
			|| $relation->getQuery()->getScopeContext()->restrictsRelation($relation->getDefinition())
		) {
			return RelationLoadKnowledge::Partial;
		}

		return RelationLoadKnowledge::Full;
	}

	/**
	 * @param list<RepresentationFieldSchema> $fields
	 */
	private function addFields(RepresentationSchema $schema, array $fields): void
	{
		foreach ($fields as $field) {
			if (($schema->getNodes()[$field->getPath()] ?? null) instanceof RepresentationFieldSchema) {
				continue;
			}

			$schema->addField($field);
		}
	}

	/**
	 * @param list<RepresentationExpressionSchema> $expressions
	 */
	private function addExpressions(RepresentationSchema $schema, array $expressions): void
	{
		foreach ($expressions as $expression) {
			$existing = $schema->getNodes()[$expression->getPath()] ?? null;
			if ($existing instanceof RepresentationExpressionSchema || $existing instanceof RepresentationFieldSchema) {
				continue;
			}

			$schema->addExpression($expression);
		}
	}

	private function fieldFromFieldRef(
		RepresentationSchema $schema,
		SelectQuery|RelationRef $level,
		FieldRef $fieldRef,
		string $publicPath,
		bool $forWrite,
	): ?RepresentationFieldSchema {
		$source = $fieldRef->getSource();
		if ($source instanceof Join) {
			return null;
		}

		[$collection, $sourcePath] = $this->resolveFieldSource($level, $source);

		if ($source instanceof RelationRef && $source->hasAliasedPath()) {
			if ($forWrite) {
				throw RelationSelectionException::aliasRequiresReadOnlyQuery($source);
			}
			$schema->markReadOnly();
		}

		return new RepresentationFieldSchema(
			$publicPath,
			$collection,
			$fieldRef->getName(),
			writable: true,
			sourcePath: $sourcePath,
		);
	}

	private function expressionFromSelection(
		SelectQuery|RelationRef $level,
		SelectionItem $selection,
	): ?RepresentationExpressionSchema {
		$expression = $selection->getExpression();
		$publicPath = $selection->getSelectionKey();

		if ($expression instanceof AliasedExpression) {
			$publicPath = $expression->getAlias();
			$expression = $expression->getExpression();
		}

		if (! $expression instanceof ValueExpressionInterface || $publicPath === '') {
			return null;
		}

		return new RepresentationExpressionSchema($publicPath, $expression, $level);
	}

	/**
	 * @return array{0: CollectionInterface, 1: list<string>}
	 */
	private function resolveFieldSource(SelectQuery|RelationRef $level, object $source): array
	{
		if (! $source instanceof QuerySourceInterface) {
			throw new InvalidArgumentException('Projection field sources must be query sources.');
		}

		if ($source === $level) {
			return [$level->getCollection(), []];
		}

		if ($source instanceof RelationRef && $source->isUnder($level)) {
			return [$source->getCollection(), $source->relativeTo($level)];
		}

		throw new InvalidSchemaException('Cannot resolve projection source because it does not belong to this query level.');
	}
}
