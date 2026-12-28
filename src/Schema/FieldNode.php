<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Schema\Exception\InvalidSchemaException;

/**
 * One structural scalar representation path with writability, path role, and
 * optional skip-when-missing adoption behavior.
 *
 * Exists as the leaf node of RepresentationSchema used by scalar sync and flat
 * projection adoption. {@see RepresentationFieldRole::Public} paths form the
 * representation path spine; {@see RepresentationFieldRole::Implicit} paths are
 * not authored paths (e.g. PK backfill for adoption).
 *
 * Presence: when skip-when-missing is omitted, related sources
 * can be absent during adoption. The represented record is required.
 */
final class FieldNode implements ValueNodeInterface
{
	/** @var list<string> */
	private array $sourcePath;

	private bool $skipWhenMissing;

	/** @var list<string>|null */
	private ?array $selectionPath;

	/**
	 * @param list<string> $sourcePath structural names relative to the iterated record
	 * @param list<RelationInterface> $sourceLinks exact steps including private definitions
	 */
	public function __construct(
		private string $path,
		private CollectionInterface $collection,
		private string $fieldName,
		private bool $writable = true,
		?bool $skipWhenMissing = null,
		array $sourcePath = [],
		private RepresentationFieldRole $role = RepresentationFieldRole::Public,
		private array $sourceLinks = [],
		?RelationInterface $origin = null,
	) {
		$collection->assertBuilt('FieldNode');

		if ($path === '') {
			throw new InvalidSchemaException('Representation schema path cannot be empty.');
		}

		if ($fieldName === '') {
			throw new InvalidSchemaException('Representation schema field name cannot be empty.');
		}

		if ($sourceLinks !== [] && count($sourceLinks) !== count($sourcePath)) {
			throw new InvalidSchemaException("Each link for '{$path}' needs its own source path segment.");
		}
		$this->sourcePath = array_values($sourcePath);
		$this->selectionPath = $this->relativeToDestination($origin);
		$this->skipWhenMissing = $skipWhenMissing ?? ! $this->isRootSource();
	}

	/** @internal */
	public function sameBinding(self $other): bool
	{
		return $this->path === $other->path
			&& $this->collection === $other->collection
			&& $this->fieldName === $other->fieldName
			&& $this->sourcePath === $other->sourcePath
			&& $this->sourceLinks === $other->sourceLinks
			&& $this->selectionPath === $other->selectionPath
			&& $this->role === $other->role
			&& $this->writable === $other->writable
			&& $this->skipWhenMissing === $other->skipWhenMissing;
	}

	public function getPath(): string
	{
		return $this->path;
	}

	public function getCollection(): CollectionInterface
	{
		return $this->collection;
	}

	public function getCollectionName(): string
	{
		return $this->collection->getName();
	}

	public function getFieldName(): string
	{
		return $this->fieldName;
	}

	/**
	 * @return list<string>
	 */
	public function getSourcePath(): array
	{
		return $this->sourcePath;
	}

	/** @return list<RelationInterface> */
	public function getSourceLinks(): array
	{
		return $this->sourceLinks;
	}

	/** @return list<string>|null Logical references from the destination, or null for an intermediate source. */
	public function getSelectionPath(): ?array
	{
		return $this->selectionPath;
	}

	/** @return list<string>|null */
	private function relativeToDestination(?RelationInterface $origin): ?array
	{
		$offset = $origin === null ? 0 : count($origin->getRelationPath()->steps) - 1;
		if (count($this->sourcePath) < $offset) {
			return null;
		}
		$path = [];
		while (isset($this->sourcePath[$offset])) {
			$path[] = $this->sourcePath[$offset];
			$link = $this->sourceLinks[$offset] ?? null;
			$offset += $link === null ? 1 : count($link->getRelationPath()->steps);
		}

		return $path;
	}

	public function getSourcePathKey(): string
	{
		return self::sourcePathKey($this->sourcePath);
	}

	/**
	 * In-memory index only. Record identity comes from the collection and primary key.
	 * @param list<string> $sourcePath
	 */
	public static function sourcePathKey(array $sourcePath): string
	{
		return implode('.', $sourcePath);
	}

	public function isRootSource(): bool
	{
		return $this->selectionPath === [];
	}

	public function getRole(): RepresentationFieldRole
	{
		return $this->role;
	}

	public function isPublic(): bool
	{
		return $this->role === RepresentationFieldRole::Public;
	}

	public function requiresAssembly(): bool
	{
		return false;
	}

	/** @return iterable<FieldNode> */
	public function inputFields(): iterable
	{
		return [$this];
	}

	public function isImplicit(): bool
	{
		return $this->role === RepresentationFieldRole::Implicit;
	}

	public function withSkipWhenMissing(bool $skipWhenMissing): self
	{
		$field = clone $this;
		$field->skipWhenMissing = $skipWhenMissing;

		return $field;
	}

	public function isWritable(): bool
	{
		return $this->writable;
	}

	public function isReadOnly(): bool
	{
		return ! $this->writable;
	}

	public function shouldSkipWhenMissing(): bool
	{
		return $this->skipWhenMissing;
	}
}
