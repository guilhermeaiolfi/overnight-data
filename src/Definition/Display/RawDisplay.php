<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use LogicException;
use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Internal\WidgetOptionsTrait;
use ON\Data\Definition\Plugin\UiPlugin;

/**
 * Base UI presentation display definition.
 */
class RawDisplay extends DefinitionNode implements DisplayInterface
{
	use WidgetOptionsTrait;

	protected static function optionSchema(): array
	{
		return [
			'type' => ['string', ''],
		];
	}

	protected static function excludedOptionKeys(): array
	{
		return ['type'];
	}

	public function type(string $type): static
	{
		return $this->set('type', $type);
	}

	public function getType(): string
	{
		return $this->getString('type');
	}

	public function end(): UiPlugin
	{
		$owner = $this->owner();
		if (! $owner instanceof UiPlugin) {
			throw new LogicException(sprintf('Display owner must be a %s.', UiPlugin::class));
		}

		return $owner;
	}
}
