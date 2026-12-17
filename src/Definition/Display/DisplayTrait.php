<?php

declare(strict_types=1);

namespace ON\Data\Definition\Display;

use ON\Data\Definition\Internal\DefinitionFactory;

trait DisplayTrait
{
	private ?RawDisplay $defaultDisplay = null;

	/**
	 * Configure or resume the presentation display for this UI plugin.
	 *
	 * @template T of DisplayInterface
	 * @param class-string<T> $type
	 * @return T
	 */
	public function display(string $type = RawDisplay::class): DisplayInterface
	{
		$this->assertMutable();

		/** @var T $display */
		$display = $this->child('display', $type, DisplayInterface::class, 'display');

		return $display;
	}

	public function hasDisplay(): bool
	{
		return $this->hasChild('display');
	}

	public function getDisplay(): DisplayInterface
	{
		$display = $this->getChild('display', DisplayInterface::class, 'display');
		if ($display !== null) {
			return $display;
		}

		/** @var RawDisplay $fallback */
		$fallback = $this->defaultDisplay ??= DefinitionFactory::create(
			$this,
			'display',
			RawDisplay::class,
			DisplayInterface::class,
			'display',
		);

		return $fallback;
	}
}
