<?php

declare(strict_types=1);

namespace ON\Data\Query\Exception;

use InvalidArgumentException;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Query\Relation\Loader\LoaderInterface;
use ON\Data\Query\Relation\RelationRef;

final class RelationLoaderException extends InvalidArgumentException
{
	public static function invalidLoader(RelationInterface $relation, mixed $loader): self
	{
		return new self(sprintf(
			'Relation "%s" has invalid loader configuration (%s). The loader must implement %s.',
			$relation->getName(),
			is_string($loader) ? sprintf('"%s"', $loader) : get_debug_type($loader),
			LoaderInterface::class,
		));
	}

	public static function missingLoader(RelationRef $relation): self
	{
		return new self(sprintf('Relation "%s" has no configured loader.', implode('.', $relation->getPath())));
	}

	public static function invalidLoaderClass(RelationRef $relation, string $loader, string $reason): self
	{
		return new self(sprintf(
			'Relation "%s" has invalid loader "%s": %s',
			implode('.', $relation->getPath()),
			$loader,
			$reason,
		));
	}

	public static function relationWhereNotSupported(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation "%s" has conditions that are not supported by flat relation joins.',
			implode('.', $relation->getPath()),
		));
	}

	public static function relationOrderByNotSupported(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation "%s" has ordering that is not supported by flat relation joins.',
			implode('.', $relation->getPath()),
		));
	}

	public static function relationKeysIncomplete(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation "%s" cannot be joined because its key lists are incomplete.',
			implode('.', $relation->getPath()),
		));
	}

	public static function loadingNotImplemented(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation loading is not implemented for relation "%s".',
			implode('.', $relation->getPath()),
		));
	}

	public static function joinedLoadingNotImplemented(RelationRef $relation): self
	{
		return new self(sprintf(
			'Joined relation loading is not implemented for relation "%s".',
			implode('.', $relation->getPath()),
		));
	}

	public static function joinedLoadRequiresParentQuery(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation "%s" cannot use JOIN loading because its parent branch has no query context. Use separate-query loading instead.',
			implode('.', $relation->getPath()),
		));
	}

	public static function firstOfManyJoinNotSupported(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation "%s" cannot use JOIN loading because FirstOfMany must choose one ordered child per parent. Use separate-query loading instead.',
			implode('.', $relation->getPath()),
		));
	}

	public static function firstOfManyOrderRequired(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation "%s" cannot be loaded because FirstOfMany requires deterministic orderBy metadata.',
			implode('.', $relation->getPath()),
		));
	}

	public static function firstOfManySelectionOrderByNotSupported(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation "%s" cannot use selection-level orderBy because FirstOfMany ordering comes from deterministic definition-level orderBy metadata and selection-level orderBy is unsupported.',
			implode('.', $relation->getPath()),
		));
	}

	public static function throughWhereNotSupported(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation "%s" has through conditions that are not supported by flat relation joins.',
			implode('.', $relation->getPath()),
		));
	}

	public static function missingThrough(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation "%s" is missing through metadata.',
			implode('.', $relation->getPath()),
		));
	}

	public static function malformedThrough(RelationRef $relation, string $reason): self
	{
		return new self(sprintf(
			'Relation "%s" %s',
			implode('.', $relation->getPath()),
			$reason,
		));
	}

	public static function hasManyLimitOffsetJoinNotSupported(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation "%s" cannot use JOIN loading with relation-level limit/offset. HasMany per-parent limit/offset requires separate-query loading.',
			implode('.', $relation->getPath()),
		));
	}

	public static function hasManyLimitOffsetOrderRequired(RelationRef $relation): self
	{
		return new self(sprintf(
			'Relation "%s" cannot use limit/offset without deterministic orderBy().',
			implode('.', $relation->getPath()),
		));
	}
}
