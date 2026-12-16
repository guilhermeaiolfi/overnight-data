<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Field\FieldMap;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationMap;

interface DefinitionInterface
{
	public function getName(): string;

	public function getRegistry(): Registry;

	public function getField(string $name): ?FieldInterface;

	public function hasField(string $name): bool;

	public function getFields(): FieldMap;

	public function getRelation(string $name): ?RelationInterface;

	public function hasRelation(string $name): bool;

	public function getRelations(): RelationMap;

	public function metadata(string $key): mixed;

	public function hasPlugin(string $class): bool;

	/**
	 * @template T of DefinitionPlugin
	 * @param class-string<T> $class
	 * @return T|null
	 */
	public function getPlugin(string $class): ?DefinitionPlugin;
}
