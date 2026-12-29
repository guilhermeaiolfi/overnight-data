<?php

declare(strict_types=1);

namespace ON\Data\Query\Schema;

use InvalidArgumentException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapping;
use ON\Data\Operation\Execution;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Join;
use ON\Data\Query\ProjectionMode;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Data\Schema\AbstractRelationNode;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\DeferredRelationNode;
use ON\Data\Schema\ExpressionNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationFieldRole;
use ON\Data\Schema\RepresentationNodeInterface;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\SelectionContext;
use ON\Data\Schema\SelectionInterface;
use ON\Data\Schema\ValueNodeInterface;
use stdClass;
use UnitEnum;

/**
 * Reopens a {@see RepresentationSchema} as a {@see SelectQuery} and applies
 * target DTO projections during {@see SelectQuery::to()}.
 *
 * @internal
 */
final class SchemaQueryBuilder
{
	public static function build(
		RepresentationSchema $schema,
		?QueryExecutorInterface $executor = null,
		?ConversionGateway $gateway = null,
		?ScopeContext $scopeContext = null,
		?Execution $execution = null,
		?UnitEnum $permission = null,
	): SelectQuery {
		$query = new SelectQuery($schema->getCollection(), $executor, $gateway, $scopeContext, $execution, $permission);
		self::applyLevel($query, $schema);

		return $query;
	}

	public static function applyTargetClassProjection(
		SelectQuery $query,
		string $class,
		?ConversionGateway $gateway = null,
	): void {
		if (! $query->canLoadRelations() || $class === stdClass::class) {
			return;
		}

		if (! $query->getSelections()->hasDefault() || count($query->getSelections()) !== 1 || $query->hasSelectedRelations()) {
			return;
		}

		if (! class_exists($class)) {
			return;
		}

		$resolvedGateway = $gateway ?? Mapping::getDefaultGateway();
		$manager = $resolvedGateway->getMapperManager();
		$reflection = $manager->properties($class)->reflection;
		if ($reflection->isAbstract() || $reflection->isEnum()) {
			return;
		}

		$compiler = new ClassRepresentationSchemaCompiler($resolvedGateway->createListItemTypeExtractor(), $manager);
		$schema = $compiler->compile($query->getCollection(), $reflection);
		if (! $schema instanceof RepresentationSchema) {
			return;
		}

		self::applyLevel($query, $schema);
	}

	private static function applyLevel(
		SelectQuery|RelationRef $level,
		RepresentationSchema $schema,
		bool $selectScalars = true,
	): void {
		$selections = [];
		$origin = $level instanceof RelationRef ? $level->getDefinition() : null;
		$resolved = $schema->isResolved() && $schema->getOrigin() === $origin && $schema->getCollection() === $level->getCollection();

		if (! $resolved && $selectScalars) {
			self::validateFields($level, $schema);
		}

		foreach ($schema->getNodes() as $path => $node) {
			if ($node instanceof AbstractRelationNode) {
				if (! $resolved && $path !== $node->getRelationName()) {
					throw new InvalidArgumentException(sprintf("Cannot reopen aliased relation '%s'.", $path));
				}
				if ($node->requiresQueryConstraints()) {
					throw new InvalidArgumentException(sprintf("Cannot reopen partial relation '%s' without its original constraints.", $path));
				}
				$childRef = $level->relation($node->getRelationName(), $path);
				if ($node instanceof DeferredRelationNode) {
					if ($node->shouldSkipWhenMissing()) {
						throw new InvalidArgumentException("Cannot reopen custom dynamic relation '{$path}'.");
					}
					$paths = $node->getDeferredPaths();
					if ($paths === []) {
						$childRef->load();
					} else {
						$childRef->select(...$paths);
					}

					continue;
				}
				if (! $node instanceof RelationNode) {
					continue;
				}
				$childSchema = $node->getRelatedSchema();

				if ($node->shouldSkipWhenMissing() || $childRef->getCollection() !== $childSchema->getCollection()) {
					throw new InvalidArgumentException(sprintf("Cannot reopen relation '%s' with custom source or missing-value rules.", $path));
				}
				$childRef->visible($node->isVisible());
				self::applyLevel($childRef, $childSchema, $node->hasScalarSelection());

				continue;
			}

			if (! $selectScalars) {
				continue;
			}

			self::appendNodeSelections($level, $node, $selections);
		}

		if ($selections !== []) {
			$level->getSelections()->clearDefault();
			$level->getSelections()->addAll($selections);
			if ($level instanceof RelationRef) {
				$level->load();
			}
		} elseif ($level instanceof RelationRef && $selectScalars) {
			$level->getSelections()->clear();
			$level->load();
		} elseif ($level instanceof SelectQuery) {
			if ($schema->getRelationNodes() === [] && ! $schema->isResolved()) {
				throw new InvalidArgumentException('Cannot reopen a schema without a public projection.');
			}
			$level->getSelections()->clear();
		}

		if ($resolved && $selectScalars && $schema->getExpressions() === []
			&& ! ($level instanceof RelationRef && $level->hasAliasedPath())) {
			$level->getSelections()->bindProjection($schema);
		}
	}

	/**
	 * Convert one resolved value node into query selection items without rebuilding wrappers.
	 *
	 * @internal
	 * @param list<ValueExpressionInterface|AliasedExpression|ValueNodeInterface|AbstractRelationNode> $selections
	 */
	private static function appendNodeSelections(
		SelectQuery|RelationRef $level,
		ValueNodeInterface $node,
		array &$selections,
		bool $grouped = false,
	): void {
		if ($node instanceof FieldNode) {
			if ($node->isPublic()) {
				$selections[] = self::fieldNodeToSelection($level, $node, $grouped);
			}

			return;
		}

		if ($node instanceof ComputedNode) {
			$selections[] = $node;

			return;
		}

		if ($node instanceof ExpressionNode) {
			$selections[] = self::reopenExpression($level, $node, $grouped);

			return;
		}

		if (! $node instanceof ObjectNode) {
			return;
		}

		// Preserve field-only groups as editable dotted aliases; emit assembly-requiring groups directly.
		if (ProjectionMode::isSql($node)) {
			foreach ($node->children as $child) {
				self::appendNodeSelections($level, $child, $selections, grouped: true);
			}

			return;
		}

		if (! self::containsExpression($node)) {
			$selections[] = $node;

			return;
		}

		foreach ($node->children as $name => $child) {
			self::appendMixedObjectChild($level, $child, [$node->getPath(), $name], $selections);
		}
	}

	private static function containsExpression(ObjectNode $node): bool
	{
		foreach ($node->getDescendants() as $child) {
			if ($child instanceof ExpressionNode) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param non-empty-list<string> $segments
	 * @param list<ValueExpressionInterface|AliasedExpression|ValueNodeInterface|AbstractRelationNode> $selections
	 */
	private static function appendMixedObjectChild(
		SelectQuery|RelationRef $level,
		ValueNodeInterface $child,
		array $segments,
		array &$selections,
	): void {
		if ($child instanceof ExpressionNode) {
			$selections[] = self::reopenExpression($level, $child, grouped: true);

			return;
		}
		if ($child instanceof FieldNode) {
			if ($child->isPublic()) {
				$selections[] = self::fieldNodeToSelection($level, $child, grouped: true);
			}

			return;
		}
		if ($child instanceof ObjectNode && self::containsExpression($child)) {
			foreach ($child->children as $name => $grandChild) {
				self::appendMixedObjectChild($level, $grandChild, [...$segments, $name], $selections);
			}

			return;
		}

		$wrapped = $child;
		for ($i = count($segments) - 1; $i >= 1; --$i) {
			$parentPath = implode('.', array_slice($segments, 0, $i));
			$wrapped = new ObjectNode($parentPath, [$segments[$i] => $wrapped]);
		}
		$selections[] = $wrapped;
	}

	private static function reopenExpression(
		SelectQuery|RelationRef $level,
		ExpressionNode $node,
		bool $grouped,
	): AliasedExpression {
		$path = $node->getPath();
		$expression = $node->getExpression();
		if ($expression instanceof AliasedExpression) {
			$expression = $expression->getExpression();
		}
		if ($expression instanceof FieldRef && $expression->getSource() instanceof Join) {
			throw new InvalidArgumentException("Cannot reopen '{$path}' without its original manual join.");
		}
		if (! $expression instanceof ValueExpressionInterface) {
			throw new InvalidArgumentException(sprintf("Cannot reopen '%s' as a query expression.", $path));
		}

		$origin = $node->getOriginSource();
		if ($origin instanceof QuerySourceInterface) {
			$sources = SourceMap::of($origin, $level);
			if ($origin instanceof RelationRef && $level instanceof RelationRef && $origin->getPath() === $level->getPath()) {
				$sources = $sources->with($origin->getQuery(), $level->getQuery());
			}
			$expression = $expression->rebind($sources);
		}

		return $grouped ? AliasedExpression::grouped($expression, $path) : AliasedExpression::label($expression, $path);
	}

	/**
	 * Bind application requests on their own level. Keep objects intact until
	 * routing so a later relation alias cannot silently take over a group.
	 *
	 * @return list<ValueExpressionInterface|AliasedExpression|ValueNodeInterface|AbstractRelationNode>
	 */
	public static function compileSelection(SelectQuery|RelationRef $level, SelectionInterface $request, ?string $alias): array
	{
		if ($level instanceof SelectQuery && $level->isDerivedSource()) {
			throw new InvalidArgumentException('Derived query sources do not support composable selections.');
		}
		$origin = $level instanceof RelationRef ? $level->getDefinition() : null;
		if ($origin !== null && $origin->getRelationPath()->destination === null) {
			throw new RelationLoaderException("Dynamic relation '{$origin->getName()}' requires field paths or its default selection.");
		}

		$context = new SelectionContext($level->getCollection(), $origin, as: $alias);

		return self::selectionItems($level, $context->compileSelection($request));
	}

	/**
	 * @param array<array-key, RepresentationNodeInterface> $nodes
	 * @return list<FieldRef|AliasedExpression|ValueNodeInterface|AbstractRelationNode>
	 */
	public static function selectionItems(SelectQuery|RelationRef $level, array $nodes): array
	{
		$items = [];
		foreach ($nodes as $node) {
			if ($node instanceof FieldNode) {
				$items[] = self::fieldNodeToSelection($level, $node);
			} elseif ($node instanceof ValueNodeInterface || $node instanceof AbstractRelationNode) {
				$items[] = $node;
			}
		}

		return $items;
	}

	/** @internal Convert a bound FieldNode to the matching query-level FieldRef or alias. */
	public static function fieldNodeToSelection(
		SelectQuery|RelationRef $level,
		FieldNode $field,
		bool $grouped = false,
	): FieldRef|AliasedExpression {
		$fieldRef = self::schemaFieldRef($level, $field);
		$path = $field->getPath();

		return match (true) {
			$grouped => AliasedExpression::grouped($fieldRef, $path),
			$level instanceof RelationRef && $fieldRef->getSource() === $level && $path === $fieldRef->getName() => $fieldRef->as($path),
			$path === $fieldRef->getSelectionKey() => $fieldRef,
			default => AliasedExpression::label($fieldRef, $path),
		};
	}

	/** @internal */
	public static function schemaFieldRef(SelectQuery|RelationRef $level, FieldNode $field): FieldRef
	{
		$target = $level;
		$links = $field->getSourceLinks();
		$offset = $level instanceof RelationRef ? count($level->getRelationPath()->resultLinks()) : 0;
		foreach ($field->getSelectionPath() ?? [] as $segment) {
			$link = $links[$offset] ?? null;
			$target = $target->relation($link?->getName() ?? $segment, $segment);
			$offset += $link === null ? 1 : count($link->getRelationPath()->steps);
		}
		$ref = $target->field($field->getFieldName());
		if (! $ref instanceof FieldRef) {
			throw new InvalidArgumentException("Cannot reopen field '{$field->getPath()}'.");
		}

		return $ref;
	}

	private static function validateFields(SelectQuery|RelationRef $level, RepresentationSchema $schema): void
	{
		foreach ($schema->getFields(RepresentationFieldRole::Public) as $field) {
			$ref = self::schemaFieldRef($level, $field);
			$mapped = QueryRepresentationSchemaCompiler::bindReference($level, $ref, $field->getPath());
			if ($mapped->getCollection() !== $field->getCollection()
				|| $mapped->getSourcePath() !== $field->getSourcePath()
				|| $mapped->getFieldName() !== $field->getFieldName()
				|| $mapped->isWritable() !== $field->isWritable()
				|| $mapped->shouldSkipWhenMissing() !== $field->shouldSkipWhenMissing()) {
				throw new InvalidArgumentException("Cannot reopen modified relation field '{$field->getPath()}'.");
			}
		}
	}
}
