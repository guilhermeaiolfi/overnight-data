<?php

declare(strict_types=1);

namespace ON\Data\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationPath;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Schema\Exception\InvalidSchemaException;

/**
 * One structural scalar representation path with writability, public/implicit
 * visibility, and optional skip-when-missing adoption behavior.
 *
 * Exists as the leaf node of RepresentationSchema used by scalar sync and flat
 * projection adoption. Public paths form the representation path spine; implicit
 * paths are not authored paths (e.g. PK backfill for adoption).
 *
 * Presence: when skip-when-missing is omitted, related sources
 * can be absent during adoption. The represented record is required.
 */
final class FieldNode implements ValueNodeInterface
{
	/** @var list<string> */
	private array $sourcePath;

	private string $sourcePathKey;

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
		private bool $public = true,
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
		$this->sourcePathKey = self::sourcePathKey($this->sourcePath);
		$this->selectionPath = $this->relativeToDestination($origin);
		$this->skipWhenMissing = $skipWhenMissing ?? ! $this->isRootSource();
	}

	/** @param list<array{RelationInterface, string}> $references Explicit references with their query-local names. */
	public static function bind(
		CollectionInterface $collection,
		?RelationInterface $origin,
		string|FieldInterface $field,
		string $path,
		array $references = [],
		bool $private = false,
	): self {
		$segments = is_string($field) ? explode('.', $field) : [$field->getName()];
		$name = array_pop($segments);
		$scope = $origin ?? $collection;
		$links = $names = [];
		foreach ($references ?: $segments as $segment) {
			$input = is_string($segment) ? $segment : $segment[0]->getName();
			$result = $scope->resolveMember($input);
			if (! $result instanceof ResolvedMember || ! $result->member instanceof RelationInterface) {
				throw new InvalidSchemaException("Expected a relation at '{$input}' for '{$path}'.");
			}
			$scope = $result->member;
			if (is_string($segment) ? $scope->getCardinality()->isMany() : $scope !== $segment[0]) {
				throw new InvalidSchemaException("Invalid flat source '{$input}' for '{$path}'.");
			}
			$collection = $scope->getRelationPath()->destination ?? throw new InvalidSchemaException("Cannot flatten a row-dependent source at '{$input}'.");
			$links = [...$links, ...$result->via, $scope];
			$names = [...$names, ...RelationPath::names($result->via), is_string($segment) ? $segment : $segment[1]];
		}

		$result = $scope->resolveMember($name);
		$definition = $result instanceof ResolvedMember ? $result->member : null;
		if (! $result instanceof ResolvedMember || ! $definition instanceof FieldInterface || ($field instanceof FieldInterface && $definition !== $field)) {
			throw new InvalidSchemaException("Projection '{$path}' references unknown field '{$name}' on collection '{$collection->getName()}'.");
		}
		if ($result->exposedBy !== null && $links !== []) {
			throw new InvalidSchemaException("Exposed field '{$name}' must be selected on its own relation.");
		}

		$owner = $collection;
		if ($result->exposedBy !== null) {
			$parent = $definition->getParent();
			if (! $parent instanceof CollectionInterface) {
				throw new InvalidSchemaException("Exposed field '{$name}' must belong to a collection.");
			}
			$owner = $parent;
		}

		return new self(
			$path,
			$owner,
			$name,
			writable: $private ? false : $result->writable,
			sourcePath: [...$names, ...RelationPath::names($result->via)],
			public: ! $private,
			sourceLinks: [...$links, ...$result->via],
			origin: $origin,
		);
	}

	/** @return list<self> */
	public static function defaults(CollectionInterface $collection, ?RelationInterface $origin = null): array
	{
		$collection->assertBuilt('FieldNode::defaults()');
		$fields = [];
		foreach ($collection->getFields() as $field) {
			if (! $field->isHidden()) {
				$fields[] = self::bind($collection, $origin, $field, $field->getName());
			}
		}

		return $fields;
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
			&& $this->public === $other->public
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
		return $this->sourcePathKey;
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

	public function isPublic(): bool
	{
		return $this->public;
	}

	/** @return iterable<FieldNode> */
	public function getInputFields(): iterable
	{
		return [$this];
	}

	public function isImplicit(): bool
	{
		return ! $this->public;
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
