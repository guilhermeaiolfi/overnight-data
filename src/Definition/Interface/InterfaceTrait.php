<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Exception\InvalidDefinitionClassException;

trait InterfaceTrait
{
	/**
	 * Configure or resume the editor widget interface for this UI plugin.
	 *
	 * @template T of InterfaceInterface
	 * @param class-string<T> $className
	 * @return T
	 */
	public function interface(string $className): InterfaceInterface
	{
		$this->assertMutable();

		/** @var T $interface */
		$interface = $this->child('interface', $className, InterfaceInterface::class, 'interface');

		return $interface;
	}

	public function hasInterface(): bool
	{
		return $this->hasChild('interface');
	}

	public function getInterface(): InterfaceInterface
	{
		$interface = $this->getChild('interface', InterfaceInterface::class, 'interface');
		if ($interface === null) {
			throw new InvalidDefinitionClassException('Interface definition is not configured.');
		}

		return $interface;
	}
}
