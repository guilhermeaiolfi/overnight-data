<?php

declare(strict_types=1);

namespace ON\Data\Definition\Collection;

use InvalidArgumentException;
use ON\Data\Behavior\Behavior;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Exception\PrimaryKeyNotDefinedException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Field\FieldMap;
use ON\Data\Definition\MetadataTrait;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationMap;
use ON\Data\Key;
use ON\Data\Policy\CollectionPolicyInterface;
use ON\Data\Support\DefinitionNode;
use ReflectionClass;

/**
 * Collection schema definition used for fluent authoring in {@see Definitions}
 * and exposed as a sealed {@see CollectionInterface} inside {@see Registry}.
 */
class Collection extends DefinitionNode implements CollectionInterface
{
	use MetadataTrait;

	protected readonly FieldMap $fields;

	protected readonly RelationMap $relations;

	/** @var array<string, string>|null Derived column->field index memoized for sealed collections only. */
	private ?array $columnToField = null;

	/** @var array<string, list<string>>|null */
	private ?array $fieldAliases = null;

	/** @var non-empty-list<string>|null */
	private ?array $primaryKeyColumns = null;

	/** @var list<list<string>>|null */
	private ?array $uniqueKeys = null;

	/** @var list<list<string>>|null */
	private ?array $uniqueKeyColumns = null;

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, array<string, mixed>> $rawChildren
	 * @param array<string, array<string, mixed>> $rawPlugins
	 * @param array<string, mixed> $extraState
	 */
	protected function __construct(
		Definitions|Registry|DefinitionNode $owner,
		string $name,
		array $values = [],
		array $rawChildren = [],
		array $rawPlugins = [],
		array $extraState = [],
	) {
		parent::__construct($owner, $name, $values, $rawChildren, $rawPlugins, $extraState);

		$fields = $extraState['fields'] ?? [];
		if (! is_array($fields)) {
			throw new InvalidDefinitionDataException(sprintf(
				"Stored fields for collection '%s' must be an array.",
				$name,
			));
		}

		$relations = $extraState['relations'] ?? [];
		if (! is_array($relations)) {
			throw new InvalidDefinitionDataException(sprintf(
				"Stored relations for collection '%s' must be an array.",
				$name,
			));
		}

		$conflicts = array_intersect(array_keys($fields), array_keys($relations));
		if ($conflicts !== []) {
			$conflictName = (string) array_values($conflicts)[0];

			throw new DefinitionNameConflictException(
				sprintf(
					"Definition '%s' member name '%s' is used by both a field and a relation. Field and relation member names must be unique within a collection.",
					$name,
					$conflictName,
				)
			);
		}

		$this->fields = new FieldMap($this, $fields);
		$this->relations = new RelationMap($this, $relations);
	}

	/**
	 * Create or resume a field on this collection during authoring.
	 *
	 * @template T of Field
	 * @param class-string<T>|null $class
	 * @return ($class is null ? Field : T)
	 */
	public function field(string $name, ?string $type = null, ?string $class = null): Field
	{
		$this->assertMutable();

		$existed = $this->fields->has($name);
		$field = $this->fields->createOrReturn($name, $class, $this->defaultFieldClass());
		if (! $field instanceof Field) {
			throw new InvalidDefinitionClassException(sprintf(
				'Invalid field class "%s"; expected subclass of %s.',
				$field::class,
				Field::class,
			));
		}

		if ($type !== null) {
			if ($existed && $field->hasType()) {
				$existingType = $field->getType();
				if ($existingType !== $type) {
					throw new InvalidArgumentException(sprintf(
						"Cannot redefine field '%s.%s' with type '%s'; stored type is '%s'. Use type() to change it.",
						$this->getName(),
						$name,
						$type,
						$existingType,
					));
				}
			} else {
				$field->type($type);
			}
		}

		/** @var T $field */
		return $field;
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

	public function getDefinitions(): Definitions
	{
		$root = $this->root();
		if (! $root instanceof Definitions) {
			throw new SealedDefinitionException(sprintf(
				"Collection '%s' belongs to a sealed Registry and cannot return authoring Definitions.",
				$this->getName(),
			));
		}

		return $root;
	}

	public function end(): Definitions
	{
		return $this->getDefinitions();
	}

	/**
	 * @return class-string<Field>
	 */
	protected function defaultFieldClass(): string
	{
		return Field::class;
	}

	protected function exportExtraState(): array
	{
		$extra = [];

		$fields = $this->fields->exportAll();
		if ($fields !== []) {
			$extra['fields'] = $fields;
		}

		$relations = $this->relations->exportAll();
		if ($relations !== []) {
			$extra['relations'] = $relations;
		}

		return $extra;
	}

	public function table(string $table): static
	{
		return $this->set('table', $table);
	}

	public function getTable(): string
	{
		return $this->getString('table', $this->getName());
	}

	public function database(string $database): static
	{
		return $this->set('database', $database);
	}

	public function getDatabase(): string
	{
		return $this->getString('database', 'default');
	}

	public function parentCollection(string $parentCollection): static
	{
		return $this->set('parentCollection', $parentCollection);
	}

	public function getParentCollection(): ?string
	{
		return $this->getNullableString('parentCollection');
	}

	public function note(string $note): static
	{
		return $this->set('note', $note);
	}

	public function getNote(): ?string
	{
		return $this->getNullableString('note');
	}

	public function description(?string $description): static
	{
		return $this->set('description', $description);
	}

	public function getDescription(): ?string
	{
		return $this->getNullableString('description');
	}

	public function source(?string $source): static
	{
		return $this->set('source', $source);
	}

	public function getSource(): ?string
	{
		return $this->getNullableString('source');
	}

	/** @internal Generated collections belong to the working graph only. */
	public function markGenerated(): static
	{
		return $this->set('generated', true);
	}

	public function isGenerated(): bool
	{
		return $this->getBool('generated');
	}

	public function hidden(bool $hidden): static
	{
		return $this->set('hidden', $hidden);
	}

	public function isHidden(): bool
	{
		return $this->getBool('hidden');
	}

	/**
	 * Declare the authorization policy class for this collection during authoring.
	 *
	 * @param class-string<CollectionPolicyInterface> $policy
	 */
	public function policy(string $policy): static
	{
		$this->assertMutable();

		if (trim($policy) === '' || ! is_a($policy, CollectionPolicyInterface::class, true) || (new ReflectionClass($policy))->isAbstract()) {
			throw new InvalidArgumentException("Invalid policy for '{$this->getName()}'.");
		}

		return $this->set('pendingPolicy', $policy);
	}

	/**
	 * Attach or override a collection behavior during authoring.
	 *
	 * @param class-string<Behavior> $behavior
	 * @param array<string, mixed> $options
	 */
	public function use(string $behavior, array $options = []): static
	{
		$this->assertMutable();

		if (trim($behavior) === '' || ! is_a($behavior, Behavior::class, true) || (new ReflectionClass($behavior))->isAbstract()) {
			throw new InvalidArgumentException("Invalid behavior '{$behavior}' for '{$this->getName()}'.");
		}

		/** @var array<string, array<string, mixed>|null> $pending */
		$pending = $this->getArray('pendingBehaviors');
		if (array_key_exists($behavior, $pending) && $pending[$behavior] === null) {
			unset($pending[$behavior]);
		}
		$pending[$behavior] = $options;

		return $this->set('pendingBehaviors', $pending);
	}

	/**
	 * Exclude a collection behavior (including matching global rules) during authoring.
	 *
	 * @param class-string<Behavior> $behavior
	 */
	public function without(string $behavior): static
	{
		$this->assertMutable();

		if (trim($behavior) === '' || ! is_a($behavior, Behavior::class, true) || (new ReflectionClass($behavior))->isAbstract()) {
			throw new InvalidArgumentException("Invalid behavior '{$behavior}' for '{$this->getName()}'.");
		}

		/** @var array<string, array<string, mixed>|null> $pending */
		$pending = $this->getArray('pendingBehaviors');
		$pending[$behavior] = null;

		return $this->set('pendingBehaviors', $pending);
	}

	/**
	 * @internal
	 */
	public function hasPendingOperationDeclarations(): bool
	{
		return $this->has('pendingPolicy') || $this->has('pendingBehaviors');
	}

	/**
	 * Read and clear authoring-only pending policy and behavior declarations on a build working copy.
	 *
	 * @internal
	 *
	 * @return array{policy: ?string, overrides: array<string, array<string, mixed>|null>}
	 */
	public function consumePendingOperationDeclarations(): array
	{
		$this->assertMutable();

		$policy = $this->getNullableString('pendingPolicy');
		$rawOverrides = $this->getArray('pendingBehaviors');

		/** @var array<string, array<string, mixed>|null> $overrides */
		$overrides = [];
		foreach ($rawOverrides as $behavior => $options) {
			if (! is_string($behavior) || ($options !== null && ! is_array($options))) {
				throw new InvalidDefinitionDataException(sprintf(
					"Stored pending behavior override '%s' on collection '%s' must be an array or null.",
					(string) $behavior,
					$this->getName(),
				));
			}

			/** @var array<string, mixed>|null $options */
			$overrides[$behavior] = $options;
		}

		$this->remove('pendingPolicy');
		$this->remove('pendingBehaviors');

		return [
			'policy' => $policy,
			'overrides' => $overrides,
		];
	}

	/**
	 * Create or resume a relation on this collection during authoring.
	 *
	 * @template T of DefinitionNode&RelationInterface
	 * @param class-string<T>|null $type
	 * @return ($type is null ? AbstractRelation : T)
	 */
	public function relation(string $name, ?string $type = null): RelationInterface
	{
		$this->assertMutable();

		return $this->relations->createOrReturn($name, $type, HasOneRelation::class);
	}

	public function hasMany(string $name, ?string $targetCollection = null): HasManyRelation
	{
		/** @var HasManyRelation $relation */
		$relation = $this->relation($name, HasManyRelation::class);
		if ($targetCollection !== null) {
			$relation->collection($targetCollection);
		}

		return $relation;
	}

	public function hasOne(string $name, ?string $targetCollection = null): HasOneRelation
	{
		/** @var HasOneRelation $relation */
		$relation = $this->relation($name, HasOneRelation::class);
		if ($targetCollection !== null) {
			$relation->collection($targetCollection);
		}

		return $relation;
	}

	public function belongsTo(string $name, ?string $targetCollection = null): BelongsToRelation
	{
		/** @var BelongsToRelation $relation */
		$relation = $this->relation($name, BelongsToRelation::class);
		if ($targetCollection !== null) {
			$relation->collection($targetCollection);
		}

		return $relation;
	}

	public function manyToMany(string $name, ?string $targetCollection = null): M2MRelation
	{
		/** @var M2MRelation $relation */
		$relation = $this->relation($name, M2MRelation::class);
		if ($targetCollection !== null) {
			$relation->collection($targetCollection);
		}

		return $relation;
	}

	public function primaryKey(string ...$fieldNames): static
	{
		$this->assertMutable();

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

		return $this->set('primaryKey', $primaryKey);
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
		if ($this->primaryKeyColumns !== null) {
			return $this->primaryKeyColumns;
		}

		$columns = [];
		foreach ($this->getPrimaryKeyFields() as $field) {
			$columns[] = $field->getColumn();
		}

		/** @var non-empty-list<string> $columns */
		if ($this->isBuilt()) {
			$this->primaryKeyColumns = $columns;
		}

		return $columns;
	}

	public function getUniqueKeys(): array
	{
		if ($this->uniqueKeys !== null) {
			return $this->uniqueKeys;
		}

		$keys = $this->hasPrimaryKey() ? [$this->getPrimaryKey()] : [];
		foreach ($this->getIndexes() as $index) {
			if ($index['unique'] && ! in_array($index['fields'], $keys, true)) {
				$keys[] = $index['fields'];
			}
		}

		if ($this->isBuilt()) {
			$this->uniqueKeys = $keys;
		}

		return $keys;
	}

	public function getUniqueKeyColumns(): array
	{
		if ($this->uniqueKeyColumns !== null) {
			return $this->uniqueKeyColumns;
		}

		$keys = [];
		foreach ($this->getUniqueKeys() as $fields) {
			$columns = array_map(fn (string $name): string => $this->fields->get($name)->getColumn(), $fields);
			if (! in_array($columns, $keys, true)) {
				$keys[] = $columns;
			}
		}

		if ($this->isBuilt()) {
			$this->uniqueKeyColumns = $keys;
		}

		return $keys;
	}

	public function isCompositePrimaryKey(): bool
	{
		return count($this->getPrimaryKey()) > 1;
	}

	public function getKey(Key|array|string|int|float|bool $value): Key
	{
		$this->assertBuilt('Collection::getKey()');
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
						$this->getName(),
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
							count($value),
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
		$this->assertBuilt('Collection::getKeyFromRecord()');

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

	public function getFieldAliases(): array
	{
		$this->indexColumns();

		return $this->fieldAliases;
	}

	public function getFieldNameByColumn(string $columnName): string
	{
		$this->indexColumns();

		return $this->columnToField[$columnName] ?? $columnName;
	}

	private function indexColumns(): void
	{
		if ($this->columnToField !== null && $this->isBuilt()) {
			return;
		}

		$index = [];
		$groups = [];
		foreach ($this->fields as $name => $field) {
			$column = $field->getColumn();
			if (isset($index[$column])) {
				$groups[$column] ??= [$index[$column]];
				$groups[$column][] = (string) $name;
			} else {
				$index[$column] = (string) $name;
			}
		}
		$aliases = [];
		foreach ($groups as $names) {
			foreach ($names as $name) {
				$aliases[$name] = $names;
			}
		}
		$this->columnToField = $index;
		$this->fieldAliases = $aliases;
	}

	public function mapRowFromColumns(array $row): array
	{
		$mapped = [];
		foreach ($row as $column => $value) {
			$name = $this->getFieldNameByColumn((string) $column);
			$mapped[$name] = $value;
			foreach ($this->fieldAliases[$name] ?? [] as $alias) {
				$mapped[$alias] = $value;
			}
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
		return $this->getNullableString('fileLocation');
	}

	/**
	 * @param non-empty-list<string>|string $fields
	 */
	public function index(array|string $fields, ?string $name = null, bool $unique = false): static
	{
		$this->assertMutable();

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

		return $this->set('indexes', $indexes);
	}

	/**
	 * @param non-empty-list<string>|string $fields
	 */
	public function unique(array|string $fields, ?string $name = null): static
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
							$columnName,
						)
					);
				}

				if ($input[$fieldName] !== $input[$columnName]) {
					throw new InvalidPrimaryKeyException(
						sprintf(
							"Primary key record for collection '%s' contains conflicting values for field '%s' and column '%s'.",
							$this->getName(),
							$fieldName,
							$columnName,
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
							$this->getName(),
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
