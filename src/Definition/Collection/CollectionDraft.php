<?php

declare(strict_types=1);

namespace ON\Data\Definition\Collection;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Internal\DefinitionFactory;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;

/**
 * Mutable authoring collection owned by {@see Definitions}.
 *
 * Intentionally does NOT implement {@see CollectionInterface}: runtime queries,
 * mappers, and ORM operations require a built {@see Collection} from {@see Definitions::build()}.
 */
class CollectionDraft extends AbstractCollection
{
	/** @var class-string<CollectionInterface>|null */
	private ?string $runtimeClass = null;

	/**
	 * @template T of FieldInterface
	 * @param class-string<T>|null $class
	 * @return ($class is null ? Field : T)
	 */
	public function field(string $name, ?string $type = null, ?string $class = null): FieldInterface
	{
		$this->assertMutable('field');

		return $this->fields->createOrReturn(
			$name,
			$class ?? $this->defaultFieldClass(),
			$type,
		);
	}

	/**
	 * @template T of RelationInterface
	 * @param class-string<T> $type
	 * @return T
	 */
	public function relation(string $name, string $type = HasOneRelation::class): RelationInterface
	{
		$this->assertMutable('relation');

		return $this->relations->createOrReturn($name, $type);
	}

	public function hasMany(string $name, string $targetCollection): HasManyRelation
	{
		/** @var HasManyRelation $relation */
		$relation = $this->relation($name, HasManyRelation::class);
		$relation->collection($targetCollection);

		return $relation;
	}

	public function hasOne(string $name, string $targetCollection): HasOneRelation
	{
		/** @var HasOneRelation $relation */
		$relation = $this->relation($name, HasOneRelation::class);
		$relation->collection($targetCollection);

		return $relation;
	}

	public function belongsTo(string $name, string $targetCollection): BelongsToRelation
	{
		/** @var BelongsToRelation $relation */
		$relation = $this->relation($name, BelongsToRelation::class);
		$relation->collection($targetCollection);

		return $relation;
	}

	public function table(string $table): static
	{
		$this->assertMutable('table');
		$this->table = $table;

		return $this;
	}

	public function database(string $database): static
	{
		$this->assertMutable('database');
		$this->database = $database;

		return $this;
	}

	public function parentCollection(string $parentCollection): static
	{
		$this->assertMutable('parentCollection');
		$this->parentCollection = $parentCollection;

		return $this;
	}

	public function note(string $note): static
	{
		$this->assertMutable('note');
		$this->note = $note;

		return $this;
	}

	public function description(?string $description): static
	{
		$this->assertMutable('description');
		$this->description = $description;

		return $this;
	}

	public function source(?string $source): static
	{
		$this->assertMutable('source');
		$this->source = $source;

		return $this;
	}

	public function hidden(bool $hidden): static
	{
		$this->assertMutable('hidden');
		$this->hidden = $hidden;

		return $this;
	}

	public function primaryKey(string ...$fieldNames): static
	{
		$this->assertMutable('primaryKey');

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
		$this->assertMutable('index');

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
		$this->assertMutable('setFileDefinitionLocation');
		$this->fileLocation = $file;
	}

	/**
	 * Configure the runtime {@see CollectionInterface} class produced when building this draft.
	 *
	 * @param class-string<CollectionInterface> $class
	 */
	public function runtimeClass(string $class): static
	{
		$this->assertMutable('runtimeClass');
		DefinitionFactory::assertClass($class, CollectionInterface::class, 'collection');
		$this->runtimeClass = $class;

		return $this;
	}

	/**
	 * @return class-string<CollectionInterface>
	 */
	public function getRuntimeClass(): string
	{
		return $this->runtimeClass ?? $this->defaultRuntimeClass();
	}

	public function end(): Definitions
	{
		$owner = $this->owner();
		if (! $owner instanceof Definitions) {
			throw new LogicException(sprintf("Collection draft '%s' owner is invalid.", $this->getName()));
		}

		return $owner;
	}

	/**
	 * Export this draft's state formatted for runtime {@see Collection} restoration.
	 *
	 * @internal
	 *
	 * @return array<string, mixed>
	 */
	final public function exportRuntimeDefinition(): array
	{
		$runtimeClass = $this->getRuntimeClass();
		DefinitionFactory::assertClass($runtimeClass, CollectionInterface::class, 'collection');

		$data = $this->exportDefinition();
		unset($data['runtimeClass']);
		$data['class'] = $runtimeClass;

		return $data;
	}

	/**
	 * @return class-string<FieldInterface>
	 */
	protected function defaultFieldClass(): string
	{
		return Field::class;
	}

	/**
	 * @return class-string<CollectionInterface>
	 */
	protected function defaultRuntimeClass(): string
	{
		return Collection::class;
	}

	protected function exportState(): array
	{
		$state = parent::exportState();
		if ($this->runtimeClass !== null) {
			$state['runtimeClass'] = $this->runtimeClass;
		}

		return $state;
	}

	protected function hydrateState(array $state): void
	{
		parent::hydrateState($state);

		if (! array_key_exists('runtimeClass', $state) || $state['runtimeClass'] === null) {
			$this->runtimeClass = null;

			return;
		}

		if (! is_string($state['runtimeClass']) || $state['runtimeClass'] === '') {
			throw new InvalidDefinitionDataException(sprintf(
				"Stored runtimeClass for collection draft '%s' must be a non-empty class-string.",
				$this->getName(),
			));
		}

		/** @var class-string<CollectionInterface> $runtimeClass */
		$runtimeClass = $state['runtimeClass'];
		DefinitionFactory::assertClass($runtimeClass, CollectionInterface::class, 'collection');
		$this->runtimeClass = $runtimeClass;
	}
}
