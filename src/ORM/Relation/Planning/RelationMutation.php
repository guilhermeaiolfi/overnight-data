<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation\Planning;

use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Record\Record;

/** Local relation mutation passed to a stateless Planner::plan(). */
final readonly class RelationMutation
{
	/**
	 * @param 'link'|'unlink'|'replace' $action
	 * @param list<Record> $targets
	 * @param array<string, mixed> $payload
	 */
	public function __construct(
		public string $action,
		public Record $owner,
		public array $targets,
		public array $payload = [],
		public RelationLink|RelationReplace|null $source = null,
	) {
	}

	/** A standalone planner may receive a mutation without a session ChangeSet. */
	public function contribution(RelationInterface $relation): RelationLink|RelationReplace
	{
		return $this->source ?? ($this->action === 'replace'
			? new RelationReplace($relation->getName(), $this->targets)
			: new RelationLink($relation->getName(), $this->action, $this->targets[0]));
	}

	/** @param array<string, mixed> $payload */
	public static function link(Record $owner, Record $target, array $payload = [], ?RelationLink $source = null): self
	{
		return new self('link', $owner, [$target], $payload, $source);
	}

	public static function unlink(Record $owner, Record $target, ?RelationLink $source = null): self
	{
		return new self('unlink', $owner, [$target], source: $source);
	}

	/** @param list<Record> $keptTargets */
	public static function replace(Record $owner, array $keptTargets, ?RelationReplace $source = null): self
	{
		return new self('replace', $owner, $keptTargets, source: $source);
	}
}
