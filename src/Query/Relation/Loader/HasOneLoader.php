<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

final class HasOneLoader extends AbstractSingularLoader implements RelationNavigatorInterface
{
	use NavigatesRelationOrigin;
}
