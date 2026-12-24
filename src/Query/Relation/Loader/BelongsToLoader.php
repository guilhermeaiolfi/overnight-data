<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

final class BelongsToLoader extends AbstractSingularLoader implements RelationNavigatorInterface
{
	use NavigatesRelationOrigin;

	protected function observesTargetSlice(): bool
	{
		return false;
	}
}
