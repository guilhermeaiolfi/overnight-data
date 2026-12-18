<?php

declare(strict_types=1);

namespace ON\Data\Operation;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\RuntimeDefinition;
use ON\Data\Key;
use UnitEnum;

/**
 * Carries collection, action/permission, identity, payload, and relation provenance for an operation.
 *
 * The user is the application's authentication identity. Null denotes a guest.
 */
final class OperationContext
{
	public readonly UnitEnum $permission;

	/** @var array<string, string> Child record state hash => parent record state hash for nested mutations. */
	public array $recordParents = [];

	/**
	 * Omit the operation for a standalone permission check.
	 *
	 * @param array<string, mixed> $data
	 * @param array<int|string, mixed> $fields
	 * @param object|null $flushId Opaque identity shared by all operations in one session flush.
	 */
	public function __construct(
		public readonly CollectionInterface $collection,
		public readonly ?Action $operation = null,
		public readonly mixed $user = null,
		public readonly ?Key $key = null,
		public array $data = [],
		public readonly array $fields = [],
		public readonly ?self $parent = null,
		public readonly ?string $relation = null,
		?UnitEnum $permission = null,
		public readonly ?object $flushId = null,
	) {
		RuntimeDefinition::assertBuilt($collection, self::class);
		$this->permission = $permission ?? $operation ?? throw new InvalidArgumentException('An operation or permission is required.');
	}

	public static function permission(CollectionInterface $collection, UnitEnum $permission, mixed $user = null): self
	{
		return new self($collection, user: $user, permission: $permission);
	}
}
