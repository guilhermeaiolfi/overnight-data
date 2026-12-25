<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation;

use LogicException;
use ON\Data\Schema\RepresentationSource;

/** A displayed item keeps the shared destination and the records specific to this link. */
final readonly class ResultOccurrence
{
	/** @param array<int|string, array<string, mixed>> $sources Logical values indexed by source path. */
	public function __construct(
		public ResultRecord $target,
		public string $identity,
		public array $sources,
	) {
	}

	public function withTarget(ResultRecord $target): self
	{
		return $target === $this->target ? $this : new self($target, $this->identity, $this->sources);
	}

	public static function fromSource(ResultRecord $target, RepresentationSource $source, array $values): self
	{
		$key = KeyEncoder::extractTuple($source->getCollection()->getPrimaryKey(), $values);
		if ($key === null) {
			throw new LogicException('An occurrence requires its complete source identity.');
		}

		return new self($target, KeyEncoder::encodeTuple($key), [$source->getPathKey() => $values]);
	}
}
