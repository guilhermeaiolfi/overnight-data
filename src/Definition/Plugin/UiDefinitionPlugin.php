<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use ON\Data\Definition\Display\DisplayTrait;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Interface\InterfaceTrait;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Support\DefinitionNode;

/**
 * Editor widget and list/read presentation for a field or relation.
 *
 * @template THost of DefinitionNode = Field|AbstractRelation
 * @extends DefinitionPlugin<THost>
 */
final class UiDefinitionPlugin extends DefinitionPlugin
{
	use DisplayTrait;
	use InterfaceTrait;
}
