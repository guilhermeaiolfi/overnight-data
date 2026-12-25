<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;

/** A relation whose destination and endpoint fields are known before loading. */
interface FixedTargetRelationInterface extends RelationInterface
{
	public function getCollectionName(): string;

	public function getCollection(): CollectionInterface;

	/**
	 * @return string|list<string>
	 */
	public function getOuterKey(): string|array;

	/**
	 * @return list<string>
	 */
	public function getOuterKeys(): array;

	public function getOuterField(): FieldInterface;

	public function getKeyPairing(): RelationKeyPairing;
}
