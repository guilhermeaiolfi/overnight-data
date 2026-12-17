<?php

declare(strict_types=1);

namespace ON\Data\Definition\Collection;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Exception\PrimaryKeyNotDefinedException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Field\FieldMap;
use ON\Data\Definition\MetadataTrait;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationMap;
use ON\Data\Definition\RuntimeDefinition;
use ON\Data\Key;
use ON\Data\Support\DefinitionNode;

/**
 * Structurally read-only runtime collection definition owned by {@see Registry}.
 *
 * Authoring collections extend this class via {@see MutableCollection}.
 */
class Collection extends DefinitionNode implements CollectionInterface
{
	use MetadataTrait;

	protected readonly FieldMap $fields;

	protected readonly RelationMap $relations;

	protected string $table = '';

	protected string $database = 'default';

	protected ?string $parentCollection = null;

	protected ?string $source = null;

	protected ?string $note = null;

	protected ?string $description = null;

	protected bool $hidden = false;

	protected ?string $fileLocation = null;

	/** @var list<string> */
	protected array $primaryKey = [];

	/** @var list<array{name: ?string, fields: non-empty-list<string>, unique: bool}> */
	protected array $indexes = [];

	/**
	 * @param array<string, mixed> $state
	 */
	final protected function __construct(Definitions|Registry|DefinitionNode $owner, string $name, array $state = [])
	{
		parent::__construct($owner, $name, $state);

		$rawFields = isset($state['fields']) && is_array($state['fields']) ? $state['fields'] : [];
		$rawRelations = isset($state['relations']) && is_array($state['relations']) ? $state['relations'] : [];

		$conflicts = array_intersect_key($rawFields, $rawRelations);
		if ($conflicts !== []) {
			throw new DefinitionNameConflictException(
				sprintf(
					"Definition '%s' member name '%s' is used by both a field and a relation. Field and relation member names must be unique within a collection.",
					$name,
					array_key_first($conflicts)
				)
			);
		}

		$this->fields = $this->createFieldMap($rawFields);
		$this->relations = $this->createRelationMap($rawRelations);
	}

	public function getField(string $name): ?FieldInterface
	{
		return $this->fields->has($name) ? $this->fields->get($name) : null;
	}

	public function hasField(string $name): bool
	{
		return $this->fields->has($name);
	}

	public function getFields(): FieldMap
	{
		return $this->fields;
	}

	public function getRelation(string $name): ?RelationInterface
	{
		return $this->relations->has($name) ? $this->relations->get($name) : null;
	}

	public function hasRelation(string $name): bool
	{
		return $this->relations->has($name);
	}

	public function getRelations(): RelationMap
	{
		return $this->relations;
	}

	public function getTable(): string
	{
		return $this->table;
	}

	public function getDatabase(): string
	{
		return $this->database;
	}

	public function getParentCollection(): ?string
	{
		return $this->parentCollection;
	}

	public function getNote(): ?string
	{
		return $this->note;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function getSource(): ?string
	{
		return $this->source;
	}

	public function isHidden(): bool
	{
		return $this->hidden;
	}

	public function hasPrimaryKey(): bool
	{
		return $this->primaryKey !== [];
	}

	/**
	 * @return non-empty-list<string>
	 *
	 * @throws PrimaryKeyNotDefinedException
	 */
	public function getPrimaryKey(): array
	{
		if ($this->primaryKey === []) {
			throw new PrimaryKeyNotDefinedException(
				sprintf("Collection '%s' does not define a primary key.", $this->getName())
			);
		}

		/** @var non-empty-list<string> $primaryKey */
		$primaryKey = $this->primaryKey;

		return $primaryKey;
	}

	/**
	 * @return non-empty-list<FieldInterface>
	 *
	 * @throws PrimaryKeyNotDefinedException
	 */
	public function getPrimaryKeyFields(): array
	{
		$fields = [];
		foreach ($this->getPrimaryKey() as $fieldName) {
			$fields[] = $this->fields->get($fieldName);
		}

		/** @var non-empty-list<FieldInterface> $fields */
		return $fields;
	}

	/**
	 * @return non-empty-list<string>
	 *
	 * @throws PrimaryKeyNotDefinedException
	 */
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
		RuntimeDefinition::assertBuilt($this, 'Collection::getKey()');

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
		RuntimeDefinition::assertBuilt($this, 'Collection::getKeyFromRecord()');

		return $this->keyFromFields($record, $allowColumnNames, true);
	}

	/**
	 * @return list<string>
	 */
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

	/**
	 * @return list<string>
	 */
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

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
	public function mapRowFromColumns(array $row): array
	{
		$mapped = [];
		foreach ($row as $column => $value) {
			$mapped[$this->getFieldNameByColumn((string) $column)] = $value;
		}

		return $mapped;
	}

	/**
	 * @param array<string, mixed> $row
	 * @return array<string, mixed>
	 */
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

	public function getFileDefinitionLocation(): ?string
	{
		return $this->fileLocation;
	}

	/**
	 * @return list<array{name: ?string, fields: non-empty-list<string>, unique: bool}>
	 */
	public function getIndexes(): array
	{
		return $this->indexes;
	}

	/**
	 * @param array<array-key, mixed> $rawFields
	 */
	protected function createFieldMap(array $rawFields): FieldMap
	{
		return new FieldMap($this, $rawFields);
	}

	/**
	 * @param array<array-key, mixed> $rawRelations
	 */
	protected function createRelationMap(array $rawRelations): RelationMap
	{
		return new RelationMap($this, $rawRelations);
	}

	protected function exportState(): array
	{
		return [
			'table' => $this->table,
			'database' => $this->database,
			'parentCollection' => $this->parentCollection,
			'source' => $this->source,
			'note' => $this->note,
			'description' => $this->description,
			'hidden' => $this->hidden,
			'fileLocation' => $this->fileLocation,
			'primaryKey' => $this->primaryKey,
			'metadata' => $this->exportMetadata(),
			'fields' => $this->fields->export(),
			'relations' => $this->relations->export(),
			'indexes' => $this->indexes,
		];
	}

	protected function exportRuntimeState(): array
	{
		$state = parent::exportRuntimeState();
		$state['fields'] = $this->fields->exportRuntime();
		$state['relations'] = $this->relations->exportRuntime();

		return $state;
	}

	protected function hydrateState(array $state): void
	{
		if (isset($state['table']) && is_string($state['table'])) {
			$this->table = $state['table'];
		}

		if (isset($state['database']) && is_string($state['database'])) {
			$this->database = $state['database'];
		}

		$this->parentCollection = isset($state['parentCollection']) && is_string($state['parentCollection'])
			? $state['parentCollection']
			: null;
		$this->source = isset($state['source']) && is_string($state['source'])
			? $state['source']
			: null;
		$this->note = isset($state['note']) && is_string($state['note'])
			? $state['note']
			: null;
		$this->description = isset($state['description']) && is_string($state['description'])
			? $state['description']
			: null;
		$this->hidden = (bool) ($state['hidden'] ?? false);
		$this->fileLocation = isset($state['fileLocation']) && is_string($state['fileLocation'])
			? $state['fileLocation']
			: null;

		if (isset($state['primaryKey']) && is_array($state['primaryKey'])) {
			$primaryKey = [];
			foreach ($state['primaryKey'] as $fieldName) {
				if (! is_string($fieldName) || $fieldName === '') {
					throw new InvalidPrimaryKeyException(
						sprintf("Collection '%s' contains an invalid primary key field name.", $this->getName())
					);
				}

				$primaryKey[] = $fieldName;
			}
			$this->primaryKey = $primaryKey;
		}

		if (isset($state['indexes']) && is_array($state['indexes'])) {
			$this->indexes = self::normalizeIndexes($state['indexes']);
		}

		$this->hydrateMetadata($state);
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

	/**
	 * @param array<array-key, mixed> $raw
	 * @return list<array{name: ?string, fields: non-empty-list<string>, unique: bool}>
	 */
	private static function normalizeIndexes(array $raw): array
	{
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
}
