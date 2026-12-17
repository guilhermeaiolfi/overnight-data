<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\RuntimeDefinition;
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
final class RepresentationFieldSchema
{
	/** @var list<string> */
	private array $sourcePath;

	private bool $skipWhenMissing;

	/**
	 * @param list<string> $sourcePath relation path from the schema root to the
	 *                                  record that owns this field ([] for root)
	 */
	public function __construct(
		private string $path,
		private CollectionInterface $collection,
		private string $fieldName,
		private bool $writable = true,
		?bool $skipWhenMissing = null,
		array $sourcePath = [],
		private RepresentationFieldRole $role = RepresentationFieldRole::Public,
	) {
		RuntimeDefinition::assertBuilt($collection, 'RepresentationFieldSchema');

		if ($path === '') {
			throw new InvalidSchemaException('Representation schema path cannot be empty.');
		}

		if ($fieldName === '') {
			throw new InvalidSchemaException('Representation schema field name cannot be empty.');
		}

		$this->sourcePath = array_values($sourcePath);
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
	 * @return list<string>
	 */
	public function getSourcePath(): array
	{
		return $this->sourcePath;
	}

	public function getSourcePathKey(): string
	{
		return self::sourcePathKey($this->sourcePath);
	}

	/**
	 * @param list<string> $sourcePath
	 */
	public static function sourcePathKey(array $sourcePath): string
	{
		return implode('.', $sourcePath);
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
