<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\ORM\Exception\InvalidCommandException;

/**
 * Requires the mutated row's paired fields to match the current stored row of a related collection.
 */
final readonly class RelatedRowPrecondition implements RowPreconditionInterface
{
	/**
	 * @param non-empty-array<string, mixed> $identity
	 */
	public function __construct(
		public CollectionInterface $collection,
		public array $identity,
		public RelationKeyPairing $keys,
	) {
		if ($identity === []) {
			throw new InvalidCommandException('Related row precondition identity cannot be empty.');
		}
	}
}
