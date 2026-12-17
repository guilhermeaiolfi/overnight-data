<?php

declare(strict_types=1);

namespace ON\Data\Definition\Collection;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Field\MutableField;
use ON\Data\Definition\Field\MutableFieldMap;
use ON\Data\Definition\Internal\RuntimeClassTrait;
use ON\Data\Definition\MutableDefinitionInterface;
use ON\Data\Definition\MutableMetadataTrait;
use ON\Data\Definition\MutablePluginHostTrait;
use ON\Data\Definition\Relation\MutableBelongsToRelation;
use ON\Data\Definition\Relation\MutableHasManyRelation;
use ON\Data\Definition\Relation\MutableHasOneRelation;
use ON\Data\Definition\Relation\MutableRelationMap;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Support\DefinitionNode;

/**
 * Mutable authoring collection owned by {@see Definitions}.
 *
 * Extends the read-only {@see Collection} to share state and getters while adding
 * typed fluent authoring mutators. Runtime boundaries reject authoring collections
 * until built via {@see Definitions::build()}.
 */
class MutableCollection extends Collection implements MutableDefinitionInterface
{
	use MutableMetadataTrait;
	use MutablePluginHostTrait;

	/** @use RuntimeClassTrait<CollectionInterface> */
	use RuntimeClassTrait;

	private const string RUNTIME_TYPE = CollectionInterface::class;

	private const string RUNTIME_KIND = 'collection';

	public function getFields(): MutableFieldMap
	{
		/** @var MutableFieldMap $fields */
		$fields = $this->fields;

		return $fields;
	}

	public function getRelations(): MutableRelationMap
	{
		/** @var MutableRelationMap $relations */
		$relations = $this->relations;

		return $relations;
	}

	/**
	 * @template T of FieldInterface&MutableDefinitionInterface
	 * @param class-string<T>|null $class
	 * @return ($class is null ? MutableField : T)
	 */
	public function field(string $name, ?string $type = null, ?string $class = null): FieldInterface
	{
		return $this->getFields()->createOrReturn(
			$name,
			$class ?? $this->defaultFieldClass(),
			$type,
		);
	}

	/**
	 * @template T of RelationInterface&MutableDefinitionInterface
	 * @param class-string<T> $type
	 * @return T
	 */
	public function relation(string $name, string $type = MutableHasOneRelation::class): RelationInterface
	{
		/** @var T $relation */
		$relation = $this->getRelations()->createOrReturn($name, $type);

		return $relation;
	}

	public function hasMany(string $name, string $targetCollection): MutableHasManyRelation
	{
		$relation = $this->relation($name, MutableHasManyRelation::class);
		$relation->collection($targetCollection);

		return $relation;
	}

	public function hasOne(string $name, string $targetCollection): MutableHasOneRelation
	{
		$relation = $this->relation($name, MutableHasOneRelation::class);
		$relation->collection($targetCollection);

		return $relation;
	}

	public function belongsTo(string $name, string $targetCollection): MutableBelongsToRelation
	{
		$relation = $this->relation($name, MutableBelongsToRelation::class);
		$relation->collection($targetCollection);

		return $relation;
	}

	public function table(string $table): static
	{
		$this->table = $table;

		return $this;
	}

	public function database(string $database): static
	{
		$this->database = $database;

		return $this;
	}

	public function parentCollection(string $parentCollection): static
	{
		$this->parentCollection = $parentCollection;

		return $this;
	}

	public function note(string $note): static
	{
		$this->note = $note;

		return $this;
	}

	public function description(?string $description): static
	{
		$this->description = $description;

		return $this;
	}

	public function source(?string $source): static
	{
		$this->source = $source;

		return $this;
	}

	public function hidden(bool $hidden): static
	{
		$this->hidden = $hidden;

		return $this;
	}

	public function primaryKey(string ...$fieldNames): static
	{
		if ($fieldNames === []) {
			throw new InvalidPrimaryKeyException(
				sprintf("Collection '%s' primaryKey() requires at least one field name.", $this->getName())
			);
		}

		$primaryKey = [];
		foreach ($fieldNames as $fieldName) {
			$fieldName = trim($fieldName);
			if ($fieldName === '') {
				throw new InvalidPrimaryKeyException(
					sprintf("Collection '%s' primaryKey() cannot contain empty field names.", $this->getName())
				);
			}

			if (in_array($fieldName, $primaryKey, true)) {
				throw new InvalidPrimaryKeyException(
					sprintf("Collection '%s' primaryKey() cannot contain duplicate field '%s'.", $this->getName(), $fieldName)
				);
			}

			$primaryKey[] = $fieldName;
		}

		$this->primaryKey = $primaryKey;

		return $this;
	}

	/**
	 * @param non-empty-list<string>|string $fields
	 */
	public function index(array|string $fields, ?string $name = null, bool $unique = false): static
	{
		$fieldList = is_string($fields) ? [$fields] : array_values($fields);
		if ($fieldList === []) {
			throw new InvalidArgumentException(sprintf("Collection '%s' index() requires at least one field.", $this->getName()));
		}

		$normalizedFields = [];
		foreach ($fieldList as $field) {
			if (! is_string($field) || trim($field) === '') {
				throw new InvalidArgumentException(sprintf("Collection '%s' index() field names must be non-empty strings.", $this->getName()));
			}

			$trimmed = trim($field);
			if (in_array($trimmed, $normalizedFields, true)) {
				throw new InvalidArgumentException(sprintf("Collection '%s' index() contains duplicate field '%s'.", $this->getName(), $trimmed));
			}

			$normalizedFields[] = $trimmed;
		}

		if ($name !== null) {
			$name = trim($name);
			if ($name === '') {
				throw new InvalidArgumentException(sprintf("Collection '%s' index() name cannot be empty.", $this->getName()));
			}
		}

		foreach ($this->indexes as $existing) {
			if ($existing['fields'] === $normalizedFields && $existing['unique'] === $unique && $existing['name'] === $name) {
				return $this;
			}
		}

		$this->indexes[] = [
			'name' => $name,
			'fields' => $normalizedFields,
			'unique' => $unique,
		];

		return $this;
	}

	/**
	 * @param non-empty-list<string>|string $fields
	 */
	public function unique(array|string $fields, ?string $name = null): static
	{
		return $this->index($fields, $name, true);
	}

	public function setFileDefinitionLocation(?string $file = null): void
	{
		$this->fileLocation = $file;
	}

	public function end(): Definitions
	{
		$owner = $this->owner();
		if (! $owner instanceof Definitions) {
			throw new LogicException(sprintf("Mutable collection '%s' owner is invalid.", $this->getName()));
		}

		return $owner;
	}

	/**
	 * @param array<array-key, mixed> $rawFields
	 */
	protected function createFieldMap(array $rawFields): MutableFieldMap
	{
		return new MutableFieldMap($this, $rawFields);
	}

	/**
	 * @param array<array-key, mixed> $rawRelations
	 */
	protected function createRelationMap(array $rawRelations): MutableRelationMap
	{
		return new MutableRelationMap($this, $rawRelations);
	}

	/**
	 * @return class-string<FieldInterface&MutableDefinitionInterface>
	 */
	protected function defaultFieldClass(): string
	{
		return MutableField::class;
	}

	/**
	 * @return class-string<CollectionInterface&DefinitionNode>
	 */
	protected function defaultRuntimeClass(): string
	{
		return Collection::class;
	}
}
