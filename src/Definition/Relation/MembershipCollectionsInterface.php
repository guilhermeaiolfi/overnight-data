<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Collection\CollectionInterface;

interface MembershipCollectionsInterface
{
	/**
	 * Collections whose visibility/membership can restrict the rows belonging to this relation.
	 *
	 * @return list<CollectionInterface>
	 */
	public function getMembershipCollections(): array;
}
