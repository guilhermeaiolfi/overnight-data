<?php

declare(strict_types=1);

namespace ON\Data\Query\Schema;

use InvalidArgumentException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapping;
use ON\Data\Operation\Execution;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\Join;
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
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationSchema;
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

		$groups = $schema->getGroupedPaths();
		foreach ($schema->getBindings() as $path => $node) {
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

			if (! $selectScalars || ($node instanceof FieldNode && $node->isImplicit())) {
				continue;
			}
			if ($node instanceof ObjectNode) {
				if ($node->children === []) {
					$selections[] = self::objectAt($groups[$path] ?? [$path], new ObjectSelection([]));
				}

				continue;
			}
			if ($node instanceof ComputedNode) {
				$selections[] = isset($groups[$path]) ? self::objectAt($groups[$path], $node) : $node;

				continue;
			}
			if ($node instanceof FieldNode) {
				$fieldRef = self::schemaFieldRef($level, $node);
				$selections[] = match (true) {
					isset($groups[$path]) => $fieldRef->as($path),
					$path === $fieldRef->getSelectionKey() => $fieldRef,
					default => AliasedExpression::label($fieldRef, $path),
				};

				continue;
			}
			if ($node instanceof ExpressionNode) {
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

				$selections[] = ! isset($groups[$path]) && str_contains($path, '.')
					? AliasedExpression::label($expression, $path)
					: $expression->as($path);
			}
		}

		if ($selections !== []) {
			$level->select(...$selections);
		} elseif ($level instanceof RelationRef && $selectScalars) {
			$level->getSelections()->clear();
			$level->load();
		} elseif ($level instanceof SelectQuery) {
			if ($schema->getRelationNodes() === []) {
				throw new InvalidArgumentException('Cannot reopen a schema without a public projection.');
			}
			$level->getSelections()->clear();
		}

		if ($resolved && $selectScalars && $schema->getExpressions() === []
			&& ! ($level instanceof RelationRef && $level->hasAliasedPath())) {
			$level->getSelections()->bindProjection($schema);
		}
	}

	/** @param non-empty-list<string> $segments */
	private static function objectAt(array $segments, ObjectSelection|ComputedNode $leaf): ObjectSelection
	{
		for ($i = count($segments) - 1; $i >= 1; --$i) {
			$leaf = new ObjectSelection([$segments[$i] => $leaf]);
		}

		return $leaf instanceof ObjectSelection ? $leaf->named($segments[0]) : new ObjectSelection($segments[0], $leaf);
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
		foreach ($schema->getPublicFields() as $field) {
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
