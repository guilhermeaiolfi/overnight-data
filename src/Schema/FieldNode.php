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
 * (non-empty sourcePath) skip adoption/sync if that record is absent;
 * own-level fields require the source. Pass the flag to override.
 */
final class FieldNode implements RepresentationNode
{
	/** @var list<string>|RelationInterface */
	private array|RelationInterface $sourcePath;

	private bool $skipWhenMissing;

	/**
	 * @param list<string>|RelationInterface $sourcePath to-one path ([] for root) or the link to an intermediate record
	 */
	public function __construct(
		private string $path,
		private CollectionInterface $collection,
		private string $fieldName,
		private bool $writable = true,
		?bool $skipWhenMissing = null,
		array|RelationInterface $sourcePath = [],
		private RepresentationFieldRole $role = RepresentationFieldRole::Public,
	) {
		$collection->assertBuilt('FieldNode');

		if ($path === '') {
			throw new InvalidSchemaException('Representation schema path cannot be empty.');
		}

		if ($fieldName === '') {
			throw new InvalidSchemaException('Representation schema field name cannot be empty.');
		}

		$this->sourcePath = is_array($sourcePath) ? array_values($sourcePath) : $sourcePath;
		$this->skipWhenMissing = $skipWhenMissing ?? $this->sourcePath !== [];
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
	 * @return list<string>|RelationInterface
	 */
	public function getSourcePath(): array|RelationInterface
	{
		return $this->sourcePath;
	}

	public function getSourcePathKey(): string|int
	{
		return self::sourcePathKey($this->sourcePath);
	}

	/**
	 * In-memory index only. Record identity comes from the collection and primary key.
	 * @param list<string>|RelationInterface $sourcePath
	 */
	public static function sourcePathKey(array|RelationInterface $sourcePath): string|int
	{
		return $sourcePath instanceof RelationInterface ? spl_object_id($sourcePath) : implode('.', $sourcePath);
	}

	public function isRootSource(): bool
	{
		return $this->sourcePath === [];
	}

	public function getRole(): RepresentationFieldRole
	{
		return $this->role;
	}

	public function isPublic(): bool
	{
		return $this->role === RepresentationFieldRole::Public;
	}

	public function isImplicit(): bool
	{
		return $this->role === RepresentationFieldRole::Implicit;
	}

	public function withSkipWhenMissing(bool $skipWhenMissing): self
	{
		return new self(
			$this->path,
			$this->collection,
			$this->fieldName,
			$this->writable,
			$skipWhenMissing,
			$this->sourcePath,
			$this->role,
		);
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
