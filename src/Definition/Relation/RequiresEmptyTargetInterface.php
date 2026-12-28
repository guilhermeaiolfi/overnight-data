<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

/** A nested create requires proof that the owner's to-one relation is empty. */
interface RequiresEmptyTargetInterface extends RelationInterface
{
}
