<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Field\FieldInterface;

/** A logical member and the exact links from the current item to its declaring record. */
final readonly class ResolvedMember
{
	/** @param list<RelationInterface> $via */
	private function __construct(
		public FieldInterface|RelationInterface $member,
		public array $via = [],
		public ?RelationInterface $exposedBy = null,
		public bool $writable = true,
	) {
	}

	public static function resolve(CollectionInterface|RelationInterface $scope, string $name): self|DeferredMember|null
	{
		$result = $scope->resolveMember($name);

		return $result instanceof FieldInterface || $result instanceof RelationInterface ? new self($result) : $result;
	}

	public static function expose(RelationInterface $source, FieldInterface $field, bool $writable = false): self
	{
		$owner = $source->getRelationPath()->resolveStep(0)->target;
		if ($field->getParent() !== $owner || $owner->getField($field->getName()) !== $field) {
			throw new RelationException("Invalid source for exposed field '{$field->getName()}'.");
		}

		return new self($field, exposedBy: $source, writable: $writable);
	}

	public function through(RelationInterface $step): self
	{
		return new self($this->member, [$step, ...$this->via], $this->exposedBy, $this->writable);
	}
}
