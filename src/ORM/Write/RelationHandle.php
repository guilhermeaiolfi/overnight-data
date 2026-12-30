<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use function array_values;
use ON\Data\Key;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Record\Record;

/**
 * Fluent relation handle returned by $session->relation($owner, 'posts').
 * Does not expose Record or ChangeSet; accepts EntityRef, WriteIntent (including pre-PK),
 * tracked DTOs, or direct keys (int|string|float|bool|array|Key).
 */
final readonly class RelationHandle
{
	public function __construct(
		private Session $session,
		private object $owner,
		private string $relation,
	) {
	}

	/** @param object|int|string|float|bool|array<string, mixed> ...$targets */
	public function attach(object|int|string|float|bool|array ...$targets): self
	{
		$this->session->attachAll($this->owner, $this->relation, array_values($targets));

		return $this;
	}

	/** @param object|int|string|float|bool|array<string, mixed> ...$targets */
	public function detach(object|int|string|float|bool|array ...$targets): self
	{
		$this->session->detachAll($this->owner, $this->relation, array_values($targets));

		return $this;
	}

	/** @param list<object|int|string|float|bool|array<string, mixed>> $targets */
	public function replace(array $targets): self
	{
		$this->session->replace($this->owner, $this->relation, $targets);

		return $this;
	}

	/**
	 * Semantic shortcut for singular relations (BelongsTo): sets the relation target.
	 * Rejects to-many relations (use attach/replace).
	 *
	 * @param object|int|string|float|bool|array<string, mixed> $target
	 */
	public function set(object|int|string|float|bool|array $target): self
	{
		$this->session->setSingularRelation($this->owner, $this->relation, $target);

		return $this;
	}

	/** Clear the relation: on to-many/HasMany equivalent to replace([]) (nulls FKs without deleting children); on singular unlinks the current target. */
	public function clear(): self
	{
		$this->session->clearRelation($this->owner, $this->relation);

		return $this;
	}
}
