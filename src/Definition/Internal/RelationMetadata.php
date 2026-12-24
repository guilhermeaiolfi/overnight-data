<?php

declare(strict_types=1);

namespace ON\Data\Definition\Internal;

use ON\Data\Definition\Relation\RelationInterface;

/** @internal */
final class RelationMetadata
{
	public static function resolve(
		RelationInterface $relation,
		string $localKey,
		string $registryPrefix,
		?string $native,
	): mixed {
		if ($relation->hasMetadata($localKey)) {
			return $relation->getMetadata($localKey);
		}

		return $relation->getParent()->getRegistry()->getMetadata($registryPrefix . $relation::class, $native);
	}
}
