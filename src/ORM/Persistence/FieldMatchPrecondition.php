<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\ORM\Exception\InvalidCommandException;

/**
 * Requires specific fields on the mutated row to match expected values.
 */
final readonly class FieldMatchPrecondition implements RowPreconditionInterface
{
	/**
	 * @param non-empty-array<string, mixed> $fields
	 */
	public function __construct(public array $fields)
	{
		if ($fields === []) {
			throw new InvalidCommandException('Field match precondition fields cannot be empty.');
		}
	}
}
