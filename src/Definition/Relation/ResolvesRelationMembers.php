<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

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

	public function resolveMember(string $name): ResolvedMember|DeferredMember|null
	{
		$path = $this->getRelationPath();
		$next = $path->steps[1] ?? null;
		if ($next === null) {
			return $path->destination === null ? new DeferredMember($name) : ResolvedMember::resolve($path->destination, $name);
		}

		$result = $next->resolveMember($name);

		return $result instanceof ResolvedMember
			? $result->through($next)
			: $result;
	}
}
