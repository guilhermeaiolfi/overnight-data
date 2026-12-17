<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use ON\Data\Definition\Collection\MutableCollection;
use ON\Data\Definition\MutableDefinitionInterface;

/**
 * Mutable authoring field owned by {@see MutableCollection}.
 */
class MutableField extends Field implements MutableDefinitionInterface
{
	use MutableFieldTrait;
}
