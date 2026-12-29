<?php

declare(strict_types=1);

namespace ON\Data\Definition\Plugin;

use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Display\DisplayTrait;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Widget\WidgetTrait;

/**
 * Editor widget and list/read presentation for a field or relation.
 *
 * @template THost of DefinitionNode = Field|AbstractRelation
 * @extends DefinitionPlugin<THost>
 */
final class UiPlugin extends DefinitionPlugin
{
	use DisplayTrait;
	use WidgetTrait;
}
