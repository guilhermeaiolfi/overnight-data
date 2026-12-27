<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Mapper;

use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\MappingBranch;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\MappingOptions;
use ON\Data\Mapper\Support\ArrayPathExpander;
use ON\Data\Mapper\Support\MappingArguments;

final class ArrayMapper implements MapperInterface
{
	public static function canMap(
		mixed $source,
		MappingOptions $options,
	): bool {
		return is_array($source);
	}

	public function map(MappingBranch $context): mixed
	{
		$source = $context->getSource();
		if (! is_array($source)) {
			throw new MappingException('ArrayMapper can only map array sources.');
		}

		$node = $context->getNode();
		[$source, $traverse] = ArrayPathExpander::partition($source, $node->traverse ? null : $this->getDottedKeysToExpand($node));

		foreach ($source as $name => $value) {
			$context->write($name, $value, isset($traverse[$name]));
		}

		return $context->getResult();
	}

	/** @return list<string>|null */
	private function getDottedKeysToExpand(MappingNode $node): ?array
	{
		$options = MappingArguments::ofType($node->getArguments(), ArrayMapperOptions::class);

		if (count($options) > 1) {
			throw new MappingException('ArrayMapperOptions is ambiguous: mapping arguments contain multiple direct options.');
		}

		return isset($options[0]) ? $options[0]->getExpandDottedKeys() : null;
	}
}
