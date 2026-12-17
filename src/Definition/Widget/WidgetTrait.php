<?php

declare(strict_types=1);

namespace ON\Data\Definition\Widget;

use ON\Data\Definition\Exception\InvalidDefinitionClassException;

trait WidgetTrait
{
	/**
	 * Configure or resume the editor widget for this UI plugin.
	 *
	 * @template T of WidgetInterface
	 * @param class-string<T> $className
	 * @return T
	 */
	public function widget(string $className): WidgetInterface
	{
		$this->assertMutable();

		/** @var T $widget */
		$widget = $this->child('widget', $className, WidgetInterface::class, 'widget');

		return $widget;
	}

	public function hasWidget(): bool
	{
		return $this->hasChild('widget');
	}

	public function getWidget(): WidgetInterface
	{
		$widget = $this->getChild('widget', WidgetInterface::class, 'widget');
		if ($widget === null) {
			throw new InvalidDefinitionClassException('Widget definition is not configured.');
		}

		return $widget;
	}
}
