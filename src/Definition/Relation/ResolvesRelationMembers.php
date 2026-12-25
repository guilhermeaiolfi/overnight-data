<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Field\FieldInterface;

/** @phpstan-require-implements RelationInterface */
trait ResolvesRelationMembers
{
	private ?RelationPath $relationPath = null;

	public function getRelationPath(): RelationPath
	{
		if ($this->relationPath === null) {
			$this->getParent()->assertBuilt('RelationInterface::getRelationPath()');
			$this->relationPath = new RelationPath($this);
		}

		return $this->relationPath;
	}

	public function resolveMember(string $name): FieldInterface|RelationInterface|ExposedField|DeferredMember|null
	{
		$path = $this->getRelationPath();
		$next = $path->steps[1] ?? $path->destination;

		return $next === null ? new DeferredMember($name) : $next->resolveMember($name);
	}
}
