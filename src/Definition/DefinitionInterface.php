<?php

declare(strict_types=1);

namespace ON\Data\Definition;

use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Field\FieldMapInterface;
use ON\Data\Definition\Plugin\DefinitionPlugin;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationMapInterface;

/**
 * Read-only structural definition contract shared by collections and runtime lookup targets.
 */
interface DefinitionInterface
{
	public function getName(): string;

	public function isBuilt(): bool;

	public function assertBuilt(?string $context = null): void;

	public function getRegistry(): Registry;

	public function getField(string $name): ?FieldInterface;

	public function hasField(string $name): bool;

	public function getFields(): FieldMapInterface;

	public function getRelation(string $name): ?RelationInterface;

	public function hasRelation(string $name): bool;

	public function getRelations(): RelationMapInterface;

	public function getMetadata(string $key, mixed $default = null): mixed;

	public function hasMetadata(string $key): bool;

	public function hasPlugin(string $class): bool;

	/**
	 * @template T of DefinitionPlugin
	 * @param class-string<T> $class
	 * @return T|null
	 */
	public function getPlugin(string $class): ?DefinitionPlugin;
}
