<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation;

use function array_values;
use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Relation\ResolvedMember;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RepresentationSchema;
use function spl_object_id;

/**
 * Estado por representação (DTO) rastreada:
 * - RepresentationSchema obrigatório e compartilhado pela projeção (memoriza getSources());
 * - Mapa leve de Record canônico por origem ($recordsBySourceKey, relativo ao item iterado);
 * - Baselines próprios por caminho, cobertura relacional própria e flag ignored.
 * Zero fieldBindings duplicados por DTO, zero $record raiz redundante.
 */
final class TrackedRepresentation
{
	/**
	 * @param RepresentationSchema $schema Schema obrigatório compartilhado por todos os DTOs da mesma projeção
	 * @param array<string|int, Record> $recordsBySourceKey sourcePathKey => Record canônico no RecordStore
	 * @param array<string, mixed> $fieldBaseline Caminho/propriedade => valor baseline observado nesta projeção
	 * @param array<string, array{coverage: RelationCoverage, members: list<Record>, singular: bool, filtered: bool, orderSpec: ?string, relationName?: string, storesRecords?: bool, memberClass?: class-string, occurrences?: array<int, array{Record, Record}>}> $relationBaselines
	 * @param array<string, mixed> $unselectedBaseline Valores iniciais de propriedades fora do schema (evita escrita cega de defaults)
	 */
	public function __construct(
		public RepresentationSchema $schema,
		public readonly array $recordsBySourceKey,
		public array $fieldBaseline = [],
		public array $relationBaselines = [],
		public bool $ignored = false,
		public readonly ?Record $occurrence = null,
		public array $unselectedBaseline = [],
	) {
		if (! isset($recordsBySourceKey[$schema->getRepresentedSourceKey()])) {
			throw new InvalidArgumentException(
				"TrackedRepresentation for '{$schema->getCollectionName()}' requires the represented source key in recordsBySourceKey.",
			);
		}
	}

	/**
	 * Only keep defaults that can become writes. Holding unrelated DTO properties
	 * here would retain their object graphs for the lifetime of this attachment.
	 *
	 * @param array<array-key, mixed> $properties
	 * @return array<string, mixed>
	 */
	public static function captureUnselectedBaseline(RepresentationSchema $schema, array $properties): array
	{
		$unselected = [];
		foreach ($properties as $path => $value) {
			if (is_string($path) && self::unselectedWritableField($schema, $path) !== null) {
				$unselected[$path] = $value;
			}
		}

		return $unselected;
	}

	/** @internal Resolve a candidate in the same scope at attachment and sync. */
	public static function unselectedWritableField(RepresentationSchema $schema, string $path): ?FieldInterface
	{
		if ($schema->hasPath($path) || str_contains($path, '.')) {
			return null;
		}

		$resolved = ($schema->getOrigin() ?? $schema->getCollection())->resolveMember($path);
		if (! $resolved instanceof ResolvedMember || ! $resolved->writable || ! $resolved->member instanceof FieldInterface) {
			return null;
		}

		return $resolved->member->isHidden() ? null : $resolved->member;
	}

	public function rootRecord(): Record
	{
		return $this->recordsBySourceKey[$this->schema->getRepresentedSourceKey()]
			?? throw new LogicException("TrackedRepresentation for '{$this->schema->getCollectionName()}' has no root record.");
	}

	public function recordForField(FieldNode $field): ?Record
	{
		return $this->recordForSourceKey($field->getSourcePathKey());
	}

	public function recordForSourceKey(string|int $sourceKey): ?Record
	{
		return $this->recordsBySourceKey[$sourceKey] ?? null;
	}

	/** @param array<int, array<string, mixed>> $fields */
	public function hasPublishedSource(array $fields): bool
	{
		foreach ($this->recordsBySourceKey as $record) {
			if (isset($fields[spl_object_id($record)])) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<Record> $members
	 * @param class-string|null $memberClass
	 * @param array<int, array{Record, Record}> $occurrences Occurrence and target keyed by occurrence identity.
	 */
	public function setRelationBaseline(
		string $relation,
		RelationCoverage $coverage,
		array $members,
		bool $singular = false,
		bool $filtered = false,
		?string $orderSpec = null,
		?string $relationName = null,
		bool $storesRecords = false,
		?string $memberClass = null,
		array $occurrences = [],
	): void {
		$entry = [
			'coverage' => $coverage,
			'members' => array_values($members),
			'singular' => $singular,
			'filtered' => $filtered,
			'orderSpec' => $orderSpec,
		];
		if ($relationName !== null && $relationName !== $relation) {
			$entry['relationName'] = $relationName;
		}
		if ($storesRecords) {
			$entry['storesRecords'] = true;
		}
		if ($memberClass !== null) {
			$entry['memberClass'] = $memberClass;
		}
		if ($occurrences !== [] || (! $singular && $this->schema->hasRelation($relation)
			&& $this->schema->getRelation($relation)->getOccurrenceSource() !== null)) {
			$entry['occurrences'] = $occurrences;
		}
		$this->relationBaselines[$relation] = $entry;
	}
}
