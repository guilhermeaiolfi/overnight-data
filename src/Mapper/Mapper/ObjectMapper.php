<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Mapper;

use DateTimeInterface;
use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\MappingBranch;
use ON\Data\Mapper\MappingOptions;
use ON\Data\Mapper\Representation\RepresentationInterface;
use stdClass;
use UnitEnum;

final class ObjectMapper implements MapperInterface
{
	public static function canMap(
		mixed $source,
		MappingOptions $options,
	): bool {
		return is_object($source)
			&& ($options->isShallow() || (
				! $source instanceof DateTimeInterface
				&& ! $source instanceof UnitEnum
				&& ! $source instanceof RepresentationInterface
			));
	}

	public function map(MappingBranch $context): mixed
	{
		$source = $context->getSource();
		if (! is_object($source)) {
			throw new MappingException('ObjectMapper can only map object sources.');
		}

		$properties = $source::class === stdClass::class ? null : $context->getRuntime()->getMapperManager()->properties($source);
		foreach (get_object_vars($source) as $name => $value) {
			if (isset($properties->declared[$name]) && ! isset($properties->visible[$name])) {
				continue;
			}
			if (! isset($properties->declared[$name]) && $properties?->output((string) $name) !== null) {
				throw new MappingException("Dynamic property '{$name}' conflicts with a declared output on " . $source::class . '.');
			}
			$context->write(name: $name, value: $value);
		}

		return $context->getResult();
	}
}
