<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;

/**
 * Mutable authoring interface widget creation for {@see MutableUiDefinitionPlugin}.
 */
trait MutableInterfaceHostTrait
{
	/**
	 * @template T of InterfaceInterface&MutableDefinitionInterface
	 * @param class-string<T> $className
	 * @return T
	 */
	public function interface(string $className): InterfaceInterface
	{
		if ($this->interface !== null || $this->pendingInterface !== null) {
			$interface = $this->getInterface();
			if ($interface === null || $interface::class !== $className) {
				throw new InvalidDefinitionClassException(sprintf('Invalid interface class "%s".', $className));
			}

			/** @var T $interface */
			return $interface;
		}

		$interface = DefinitionFactory::createAuthoringInterface($this, 'interface', $className);
		$this->interface = $interface;

		return $interface;
	}
}
