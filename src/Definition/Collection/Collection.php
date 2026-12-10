<?php

declare(strict_types=1);

namespace ON\Data\Definition\Collection;

use InvalidArgumentException;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Exception\PrimaryKeyNotDefinedException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Field\FieldMap;
use ON\Data\Definition\MetadataTrait;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationMap;
use ON\Data\Key;
use ON\Data\Support\DefinitionNode;

class Collection extends DefinitionNode implements CollectionInterface
{
	use MetadataTrait;

	protected FieldMap $fields;

	protected RelationMap $relations;

	public function field(string $name, ?string $type = null, ?string $class = null): FieldInterface
	{
		return $this->fields->createOrReturn(
			$name,
			$class ?? $this->defaultFieldClass(),
			$type === null ? [] : ['type' => $type],
		);
	}

	public function getField(string $name): ?FieldInterface
	{
		return $this->getFields()->has($name) ? $this->getFields()->get($name) : null;
	}

	public function hasField(string $name): bool
	{
		return $this->getFields()->has($name);
	}

	public function getFields(): FieldMap
	{
		return $this->fields;
	}

	public function getRelation(string $name): ?RelationInterface
	{
		return $this->getRelations()->has($name) ? $this->getRelations()->get($name) : null;
	}

	public function hasRelation(string $name): bool
	{
		return $this->getRelations()->has($name);
	}

	public function getRelations(): RelationMap
	{
		return $this->relations;
	}

	public function end(): Registry
	{
		return $this->getRegistry();
	}

	/**
	 * @return class-string<FieldInterface>
	 */
	protected function defaultFieldClass(): string
	{
		return Field::class;
	}

	protected function initializeRuntimeState(): void
	{
		parent::initializeRuntimeState();

		if (! is_array($this->items['fields'] ?? null)) {
			$this->items['fields'] = [];
		}
		if (! is_array($this->items['relations'] ?? null)) {
			$this->items['relations'] = [];
		}

		$conflicts = array_intersect(array_keys($this->items['fields']), array_keys($this->items['relations']));
		if ($conflicts !== []) {
			$name = (string) array_values($conflicts)[0];

			throw new DefinitionNameConflictException(
				sprintf(
					"Definition '%s' member name '%s' is used by both a field and a relation. Field and relation member names must be unique within a collection.",
					$this->getName(),
					$name
				)
			);
		}

		$this->fields = new FieldMap($this, $this->items['fields']);
		$this->relations = new RelationMap($this, $this->items['relations']);
	}

	protected static function definitionDefaults(): array
	{
		return [
			'class' => static::class,
			'table' => '',
			'database' => 'default',
			'parentCollection' => null,
			'source' => null,
			'note' => null,
			'description' => null,
			'hidden' => false,
			'fileLocation' => null,
			'primaryKey' => [],
			'metadata' => [],
			'fields' => [],
			'relations' => [],
			'indexes' => [],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function defaultDefinition(string $name): array
	{
		return static::createDefinition([
			'table' => $name,
		]);
	}

	public function table(string $table): self
	{
		$this->set('table', $table);

		return $this;
	}

	public function getTable(): string
	{
		return (string) $this->get('table');
	}

	public function database(string $database): self
	{
		$this->set('database', $database);

		return $this;
	}

	public function getDatabase(): string
	{
		return (string) $this->get('database');
	}

	public function parentCollection(string $parentCollection): self
	{
		$this->set('parentCollection', $parentCollection);

		return $this;
	}

	public function getParentCollection(): ?string
	{
		$value = $this->get('parentCollection');

		return is_string($value) ? $value : null;
	}

	public function note(string $note): self
	{
		$this->set('note', $note);

		return $this;
	}

	public function getNote(): ?string
	{
		$value = $this->get('note');

		return is_string($value) ? $value : null;
	}

	public function description(?string $description): self
	{
		$this->set('description', $description);

		return $this;
	}

	public function getDescription(): ?string
	{
		$value = $this->get('description');

		return is_string($value) ? $value : null;
	}

	public function source(?string $source): self
	{
		$this->set('source', $source);

		return $this;
	}

	public function getSource(): ?string
	{
		$value = $this->get('source');

		return is_string($value) ? $value : null;
	}

	public function hidden(bool $hidden): self
	{
		$this->set('hidden', $hidden);

		return $this;
	}

	public function isHidden(): bool
	{
		return (bool) $this->get('hidden');
	}

	/**
	 * @template T of RelationInterface
	 * @param class-string<T> $type
	 * @return T
	 */
	public function relation(string $name, string $type = HasOneRelation::class): RelationInterface
	{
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

	public function primaryKey(string ...$fieldNames): self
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

		$this->set('primaryKey', $primaryKey);

		return $this;
	}

	public function hasPrimaryKey(): bool
	{
		$primaryKey = $this->get('primaryKey');

		return is_array($primaryKey) && $primaryKey !== [];
	}

	public function getPrimaryKey(): array
	{
		$primaryKey = $this->get('primaryKey');
		if (! is_array($primaryKey) || $primaryKey === []) {
			throw new PrimaryKeyNotDefinedException(
				sprintf("Collection '%s' does not define a primary key.", $this->getName())
			);
		}

		$normalized = [];
		foreach ($primaryKey as $fieldName) {
			if (! is_string($fieldName) || $fieldName === '') {
				throw new InvalidPrimaryKeyException(
					sprintf("Collection '%s' contains an invalid primary key field name.", $this->getName())
				);
			}

			$normalized[] = $fieldName;
		}

		/** @var non-empty-list<string> $normalized */
		return $normalized;
	}

	public function getPrimaryKeyFields(): array
	{
		$fields = [];
		foreach ($this->getPrimaryKey() as $fieldName) {
			$fields[] = $this->fields->get($fieldName);
		}

		/** @var non-empty-list<FieldInterface> $fields */
		return $fields;
	}

	public function getPrimaryKeyColumns(): array
	{
		$columns = [];
		foreach ($this->getPrimaryKeyFields() as $field) {
			$columns[] = $field->getColumn();
		}

		/** @var non-empty-list<string> $columns */
		return $columns;
	}

	public function isCompositePrimaryKey(): bool
	{
		return count($this->getPrimaryKey()) > 1;
	}

	public function getKey(Key|array|string|int|float|bool $value): Key
	{
		$primaryKey = $this->getPrimaryKey();

		if ($value instanceof Key) {
			if ($value->getCollection() === $this) {
				return $value;
			}

			if ($value->getCollection()->getName() !== $this->getName()) {
				throw new InvalidPrimaryKeyException(
					sprintf(
						"Primary key belongs to collection '%s', expected '%s'.",
						$value->getCollection()->getName(),
						$this->getName()
					)
				);
			}

			return new Key($this, $value->getValues());
		}

		if (is_array($value)) {
			if (array_is_list($value)) {
				if (count($value) !== count($primaryKey)) {
					throw new InvalidPrimaryKeyException(
						sprintf(
							"Collection '%s' expects %d primary key value(s), %d given.",
							$this->getName(),
							count($primaryKey),
							count($value)
						)
					);
				}

				return new Key($this, array_combine($primaryKey, $value));
			}

			return $this->keyFromFields($value);
		}

		if (count($primaryKey) !== 1) {
			throw new InvalidPrimaryKeyException(
				sprintf("Collection '%s' requires %d primary key values.", $this->getName(), count($primaryKey))
			);
		}

		return new Key($this, [$primaryKey[0] => $value]);
	}

	public function getKeyFromRecord(array $record, bool $allowColumnNames = true): Key
	{
		return $this->keyFromFields($record, $allowColumnNames, true);
	}

	public function getVisibleFields(): array
	{
		$visible = [];
		foreach ($this->fields as $fieldName => $field) {
			if (! $field->isHidden()) {
				$visible[] = (string) $fieldName;
			}
		}

		return $visible;
	}

	public function getVisibleColumns(): array
	{
		$columns = [];
		foreach ($this->getVisibleFields() as $fieldName) {
			$columns[] = $this->fields->get($fieldName)->getColumn();
		}

		return $columns;
	}

	public function getFieldNameByColumn(string $columnName): string
	{
		return $this->fields->hasColumn($columnName)
			? $this->fields->getKeyByColumnName($columnName)
			: $columnName;
	}

	public function mapRowFromColumns(array $row): array
	{
		$mapped = [];
		foreach ($row as $column => $value) {
			$mapped[$this->getFieldNameByColumn((string) $column)] = $value;
		}

		return $mapped;
	}

	public function mapVisibleRowFromColumns(array $row): array
	{
		$item = [];
		foreach ($this->fields as $fieldName => $field) {
			if ($field->isHidden()) {
				continue;
			}

			$column = $field->getColumn();
			if (array_key_exists($column, $row)) {
				$item[(string) $fieldName] = $row[$column];
			}
		}

		return $item;
	}

	public function setFileDefinitionLocation(?string $file = null): void
	{
		$this->set('fileLocation', $file);
	}

	public function getFileDefinitionLocation(): ?string
	{
		$value = $this->get('fileLocation');

		return is_string($value) ? $value : null;
	}

	public function index(array|string $fields, ?string $name = null, bool $unique = false): self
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

		/** @var list<array{name: ?string, fields: non-empty-list<string>, unique: bool}> $indexes */
		$indexes = $this->getIndexes();
		foreach ($indexes as $existing) {
			if ($existing['fields'] === $normalizedFields && $existing['unique'] === $unique && $existing['name'] === $name) {
				return $this;
			}
		}

		$indexes[] = [
			'name' => $name,
			'fields' => $normalizedFields,
			'unique' => $unique,
		];
		$this->set('indexes', $indexes);

		return $this;
	}

	public function unique(array|string $fields, ?string $name = null): self
	{
		return $this->index($fields, $name, true);
	}

	public function getIndexes(): array
	{
		$raw = $this->get('indexes');
		if (! is_array($raw)) {
			return [];
		}

		$normalized = [];
		foreach ($raw as $entry) {
			if (! is_array($entry) || ! is_array($entry['fields'] ?? null) || $entry['fields'] === []) {
				continue;
			}

			$fields = [];
			foreach ($entry['fields'] as $field) {
				if (is_string($field) && $field !== '') {
					$fields[] = $field;
				}
			}

			if ($fields === []) {
				continue;
			}

			$name = $entry['name'] ?? null;
			$normalized[] = [
				'name' => is_string($name) && $name !== '' ? $name : null,
				'fields' => $fields,
				'unique' => (bool) ($entry['unique'] ?? false),
			];
		}

		return $normalized;
	}

	/**
	 * @param array<string, mixed> $input
	 */
	private function keyFromFields(
		array $input,
		bool $allowColumnNames = true,
		bool $ignoreExtraFields = false,
	): Key {
		$values = [];
		$remaining = $input;
		$primaryKeyNames = $this->getPrimaryKey();

		foreach ($this->getPrimaryKeyFields() as $field) {
			$fieldName = $field->getName();
			$columnName = $field->getColumn();
			$hasFieldName = array_key_exists($fieldName, $input);
			$hasColumnName = $allowColumnNames && array_key_exists($columnName, $input);

			if ($hasFieldName && $hasColumnName && $fieldName !== $columnName) {
				if (! $ignoreExtraFields) {
					throw new InvalidPrimaryKeyException(
						sprintf(
							"Primary key for collection '%s' cannot define both field '%s' and column '%s'.",
							$this->getName(),
							$fieldName,
							$columnName
						)
					);
				}

				if ($input[$fieldName] !== $input[$columnName]) {
					throw new InvalidPrimaryKeyException(
						sprintf(
							"Primary key record for collection '%s' contains conflicting values for field '%s' and column '%s'.",
							$this->getName(),
							$fieldName,
							$columnName
						)
					);
				}
			}

			if ($hasFieldName) {
				unset($remaining[$fieldName]);
				$values[$fieldName] = $input[$fieldName];

				continue;
			}

			if ($hasColumnName) {
				if ($fieldName !== $columnName && $this->fields->has($columnName) && ! in_array($columnName, $primaryKeyNames, true)) {
					throw new InvalidPrimaryKeyException(
						sprintf(
							"Column '%s' is ambiguous for collection '%s' primary key extraction.",
							$columnName,
							$this->getName()
						)
					);
				}

				unset($remaining[$columnName]);
				$values[$fieldName] = $input[$columnName];

				continue;
			}

			throw new InvalidPrimaryKeyException(
				sprintf("Missing primary key field '%s' for collection '%s'.", $fieldName, $this->getName())
			);
		}

		if (! $ignoreExtraFields && $remaining !== []) {
			throw new InvalidPrimaryKeyException(sprintf(
				"Unexpected primary key field '%s' for collection '%s'.",
				(string) array_key_first($remaining),
				$this->getName(),
			));
		}

		return new Key($this, $values);
	}
}
