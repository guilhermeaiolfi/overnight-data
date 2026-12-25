<?php

declare(strict_types=1);

namespace ON\Data\Query\Schema;

use InvalidArgumentException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapping;
use ON\Data\Operation\Execution;
use ON\Data\Query\Expression\AliasedExpression;
use ON\Data\Query\Expression\FieldRef;
use ON\Data\Query\Expression\ValueExpressionInterface;
use ON\Data\Query\QuerySourceInterface;
use ON\Data\Query\Relation\RelationRef;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use ON\Data\Query\SourceMap;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\SchemaFields;
use ReflectionClass;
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

		if (! $query->getSelections()->hasDefault() || $query->hasSelectedRelations()) {
			return;
		}

		if (! class_exists($class)) {
			return;
		}

		$reflection = new ReflectionClass($class);
		if ($reflection->isAbstract() || $reflection->isEnum()) {
			return;
		}

		$resolvedGateway = $gateway ?? Mapping::getDefaultGateway();
		$compiler = new ClassRepresentationSchemaCompiler($resolvedGateway->createListItemTypeExtractor());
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

		foreach ($schema->getNodes() as $node) {
			$path = $node->getPath();
			if ($selectScalars && ($node instanceof ComputedNode || $node instanceof ObjectNode)) {
				$selections[] = $node instanceof ObjectNode ? self::objectSelection($level, $node, $path) : $node;

				continue;
			}

			if ($selectScalars && $node instanceof FieldNode) {
				$field = $node;

				if ($field->isImplicit()) {
					continue;
				}

				$fieldRef = self::schemaFieldRef($level, $field);
				$selections[] = ($field->getSourcePath() === [] && $path === $field->getFieldName() && $level instanceof SelectQuery)
					? $fieldRef
					: $fieldRef->as($path);

				continue;
			}

			if ($selectScalars && $schema->hasExpression($path)) {
				$expressionSchema = $schema->getExpression($path);
				$expression = $expressionSchema->getExpression();

				if ($expression instanceof AliasedExpression) {
					$expression = $expression->getExpression();
				}

				if (! $expression instanceof ValueExpressionInterface) {
					throw new InvalidArgumentException(sprintf("Cannot reopen '%s' as a query expression.", $path));
				}

				$origin = $expressionSchema->getOriginSource();

				if ($origin instanceof QuerySourceInterface) {
					$sources = SourceMap::of($origin, $level);
					if ($origin instanceof RelationRef && $level instanceof RelationRef && $origin->getPath() === $level->getPath()) {
						$sources = $sources->with($origin->getQuery(), $level->getQuery());
					}
					$expression = $expression->rebind($sources);
				}

				$selections[] = $expression->as($path);

				continue;
			}

			if ($schema->hasRelation($path)) {
				$relationSchema = $schema->getRelation($path);
				if ($path !== $relationSchema->getRelationName()) {
					throw new InvalidArgumentException(sprintf("Cannot reopen aliased relation '%s'.", $path));
				}
				if ($relationSchema->requiresQueryConstraints()) {
					throw new InvalidArgumentException(sprintf("Cannot reopen partial relation '%s' without its original constraints.", $path));
				}
				$childRef = $level->relation($path);
				if (! $relationSchema->hasFixedSchema()) {
					if ($relationSchema->shouldSkipWhenMissing()) {
						throw new InvalidArgumentException("Cannot reopen custom dynamic relation '{$path}'.");
					}
					$paths = $relationSchema->getDeferredPaths();
					if ($paths === []) {
						$childRef->load();
					} else {
						$childRef->select(...$paths);
					}

					continue;
				}
				$childSchema = $relationSchema->getRelatedSchema();

				if ($relationSchema->shouldSkipWhenMissing() || $childRef->getCollection()->getName() !== $childSchema->getCollection()->getName()) {
					throw new InvalidArgumentException(sprintf("Cannot reopen relation '%s' with custom source or missing-value rules.", $path));
				}
				$childRef->visible($relationSchema->isVisible());
				self::applyLevel($childRef, $childSchema, $relationSchema->hasScalarSelection());
			}
		}

		if ($selections !== []) {
			$level->select(...$selections);
		} elseif ($level instanceof RelationRef && $selectScalars) {
			$level->getSelections()->clear();
			$level->load();
		} elseif ($level instanceof SelectQuery) {
			if ($schema->getRelations() === []) {
				throw new InvalidArgumentException('Cannot reopen a schema without a public projection.');
			}
			$level->getSelections()->clear();
		}
	}

	private static function objectSelection(SelectQuery|RelationRef $level, ObjectNode $group, string $name): ObjectSelection
	{
		$children = [];
		foreach ($group->children as $key => $child) {
			$children[$key] = match (true) {
				$child instanceof FieldNode => self::logicalField($level, $child),
				$child instanceof ObjectNode => self::objectSelection($level, $child, $key),
				default => $child,
			};
		}

		return (new ObjectSelection($children))->named($name);
	}

	private static function logicalField(SelectQuery|RelationRef $level, FieldNode $field): string
	{
		$relation = $level instanceof RelationRef ? $level->getDefinition() : null;
		$source = $field->getSourcePath();
		if ($source instanceof RelationInterface) {
			$source = [];
		}
		$selection = implode('.', [...$source, $field->getFieldName()]);
		$mapped = SchemaFields::bindField($level->getCollection(), $relation, $selection, $field->getPath());
		if ($mapped->getCollection() !== $field->getCollection()
			|| $mapped->getSourcePath() !== $field->getSourcePath()
			|| $mapped->getFieldName() !== $field->getFieldName()
			|| $mapped->isWritable() !== $field->isWritable()
			|| $mapped->shouldSkipWhenMissing() !== $field->shouldSkipWhenMissing()) {
			throw new InvalidArgumentException("Cannot reopen modified relation field '{$field->getPath()}'.");
		}

		return $selection;
	}

	private static function schemaFieldRef(SelectQuery|RelationRef $level, FieldNode $schema): FieldRef
	{
		$sourcePath = $schema->getSourcePath();
		if ($sourcePath instanceof RelationInterface) {
			$ref = $level->field($schema->getFieldName());
			$exposed = $ref instanceof FieldRef ? $ref->getExposure() : null;
			if ($exposed === null || $exposed->source !== $sourcePath || $exposed->collection !== $schema->getCollection()
				|| $exposed->writable !== $schema->isWritable() || ! $schema->shouldSkipWhenMissing()) {
				throw new InvalidArgumentException("Cannot reopen modified relation field '{$schema->getPath()}'.");
			}

			return $ref;
		}
		if ($schema->isReadOnly() || $schema->shouldSkipWhenMissing() !== ($sourcePath !== [])) {
			throw new InvalidArgumentException(sprintf("Cannot reopen field '%s' with custom write or missing-value rules.", $schema->getPath()));
		}

		$target = $level;

		foreach ($sourcePath as $segment) {
			$target = $target->relation($segment);
		}

		$field = $target->field($schema->getFieldName());

		if (! $field instanceof FieldRef) {
			throw new InvalidArgumentException(sprintf(
				"Schema field '%s' could not be resolved to a collection field.",
				$schema->getFieldName(),
			));
		}
		if ($target->getCollection()->getName() !== $schema->getCollectionName()) {
			throw new InvalidArgumentException(sprintf("Cannot reopen field '%s' from a different source collection.", $schema->getPath()));
		}

		return $field;
	}
}
