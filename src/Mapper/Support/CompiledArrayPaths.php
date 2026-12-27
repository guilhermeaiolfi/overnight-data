<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Support;

use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\MappingNode;

/** Reusable projection from source keys to literal destination segments. */
final readonly class CompiledArrayPaths
{
	/** @var array<array-key, non-empty-list<array-key>> */
	private array $paths;
	private bool $distinctPairs;

	/** @param array<array-key, non-empty-list<array-key>> $paths */
	public function __construct(array $paths)
	{
		$compiled = $seen = [];
		$pairs = true;
		foreach ($paths as $key => $path) {
			if (! is_array($path) || ! array_is_list($path) || $path === [] || count($path) > MappingNode::MAX_DEPTH) {
				throw new MappingException("Invalid destination path for key '$key'.");
			}
			// Copy the segments by value, even if the caller supplied references.
			foreach ($path as $segment) {
				if (! is_string($segment) && ! is_int($segment)) {
					throw new MappingException("Invalid destination segment for key '$key'.");
				}
				$compiled[$key][] = $segment;
			}
			if (count($path) !== 2 || isset($seen[$path[0]][$path[1]])) {
				$pairs = false;
			} elseif ($pairs) {
				$seen[$path[0]][$path[1]] = true;
			}
		}
		$this->paths = $compiled;
		$this->distinctPairs = $pairs;
	}

	/** Project only declared, present keys. Explicit null is a value. */
	public function expand(array $source): array
	{
		$result = [];
		// Distinct sibling leaves cannot overlap a supplied branch or write through a reference.
		if ($this->distinctPairs) {
			foreach ($this->paths as $key => [$group, $name]) {
				if (array_key_exists($key, $source)) {
					$result[$group][$name] = $source[$key];
				}
			}

			return $result;
		}

		foreach ($this->paths as $key => $path) {
			if (array_key_exists($key, $source)) {
				ArrayPathExpander::assignPath($result, $path, $source[$key]);
			}
		}

		return $result;
	}
}
