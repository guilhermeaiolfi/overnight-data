<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use function array_column;
use function array_fill_keys;
use function array_filter;
use function array_key_exists;
use function array_keys;
use function array_values;
use function count;
use function in_array;
use function is_array;
use function is_object;
use ON\Data\Mapper\Attribute\Hidden;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Relation\RelationDispatcher;
use ON\Data\ORM\Representation\ProjectionTracker;
use ON\Data\ORM\Representation\Sync\PropertyAssignment;
use ON\Data\ORM\Representation\Sync\RepresentationReader;
use ON\Data\ORM\Representation\TrackedRepresentation;
use ON\Data\ORM\Sync\DiscoveredRelation;
use ON\Data\ORM\Sync\SyncObservation;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RelationLoadKnowledge as RelationCoverage;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\ServiceResolverInterface;
use ReflectionClass;
use ReflectionProperty;
use function sort;
use function spl_object_id;
use stdClass;

/**
 * Reconciliação isolada da Session:
 * - Lê a evidência por DTO fechada pelo sincronizador antes dos hooks pós-sync.
 * - Preserva edições tardias feitas após a captura para gravação no próximo flush();
 * - Respeita propriedades readonly (pula atribuição redundante e sinaliza quando o valor diverge);
 * - Nunca vaza Record interno em projeções de DTO (mesmo quando vazias ou nulas), sinalizando incompleto.
 *
 * @phpstan-type RelationBaseline array{coverage: RelationCoverage, members: list<Record>, singular: bool, filtered: bool, orderSpec: ?string, relationName?: string, storesRecords?: bool, memberClass?: class-string, occurrences?: array<int, array{Record, Record}>}
 */
final class Reconciler
{
	/**
	 * Cache por classe dos metadados das propriedades declaradas.
	 *
	 * @var array<class-string, array{declared: array<string, ReflectionProperty>, mapped: array<string, ReflectionProperty>}>
	 */
	private array $propertyMetaCache = [];

	public function __construct(private readonly ConversionGateway $gateway, private readonly ServiceResolverInterface $services)
	{
	}

	/** @param array<int, array<string, mixed>> $changes Valores finais das escritas aplicadas. */
	public function validateScalarWrites(ProjectionTracker $representations, SyncObservation $evidence, array $changes): void
	{
		if (! $changes) {
			return;
		}
		foreach ($evidence->createdDtos() as $created) {
			$this->validateScalarFields($created->dto, $created->schema, [$created->schema->getRepresentedSourceKey() => $created->record], $changes, true);
		}
		foreach ($representations->participating($evidence) as $dto => ['tracked' => $tracked]) {
			if ($tracked->hasPublishedSource($changes)) {
				$extended = $evidence->extendedFields($dto);
				$schema = $extended === [] ? $tracked->schema : $tracked->schema->withAdditionalFields(...array_values($extended));
				$this->validateScalarFields($dto, $schema, $tracked->recordsBySourceKey, $changes, false);
			}
		}
	}

	/**
	 * @param array<string|int, Record> $records
	 * @param array<int, array<string, mixed>> $changes
	 */
	private function validateScalarFields(object $dto, RepresentationSchema $schema, array $records, array $changes, bool $created): void
	{
		if ($dto::class === stdClass::class && $schema->getGroupedPaths() === []) {
			return;
		}
		foreach ($schema->getSources() as $source) {
			$record = $records[$source->getPathKey()] ?? null;
			if ($record === null || ! isset($changes[spl_object_id($record)])) {
				continue;
			}
			$values = $changes[spl_object_id($record)];
			foreach ($source->getFields() as $field) {
				$path = $field->getPath();
				[$target, $name, $offsets] = $this->scalarTarget($dto, $schema, $path);
				$prop = $target === null ? null : $this->mappedProperty($target, $name);
				if ($prop === null || (! $created && ! $field->isWritable())) {
					continue;
				}
				$initialized = $prop->isInitialized($target);
				if (! $initialized && ! $field->isPublic()) {
					continue;
				}
				$column = $field->getFieldName();
				if (! array_key_exists($column, $values)) {
					continue;
				}
				$confirmed = $offsets === [] ? PropertyAssignment::convert($prop, $values[$column]) : $values[$column];
				if (! $prop->isReadOnly()) {
					continue;
				}
				$current = $initialized ? $prop->getValue($target) : null;
				foreach ($offsets as $offset) {
					if (! is_array($current) || ! array_key_exists($offset, $current)) {
						continue 2;
					}
					$current = $current[$offset];
				}
				if (! $initialized || $current !== $confirmed) {
					throw new ReadonlyConflict($path);
				}
			}
		}
	}

	/**
	 * Reconcilia DTOs usando a captura fechada e a publicação da mesma tentativa confirmada.
	 */
	public function reconcile(
		ProjectionTracker $representations,
		RecordStore $records,
		PublishedRecordChanges $publication,
		SyncObservation $evidence,
	): ReconciliationReport {
		/** @var list<ReconciliationIssue> $issues */
		$issues = [];
		/** @var array<int, true> $createdDtoIds */
		$createdDtoIds = [];
		$reader = new RepresentationReader($this->gateway);

		foreach ($evidence->createdDtos() as $created) {
			$dto = $created->dto;
			$rec = $created->record;
			if ($rec->isDeleted()) {
				continue;
			}
			$schema = $created->schema;
			$props = $reader->projectionValues($dto, $schema);
			$tracked = new TrackedRepresentation(
				$schema,
				[$schema->getRepresentedSourceKey() => $rec],
				unselectedBaseline: TrackedRepresentation::captureUnselectedBaseline($schema, $props),
			);
			$boundFields = $this->reconcileScalars($dto, $tracked, $props, null, $evidence, $issues);
			$representations->attach($dto, $tracked, $boundFields);
			$createdDtoIds[spl_object_id($dto)] = true;
		}

		$this->seedCommittedRelationBaselines($representations, $evidence->newRelations());

		foreach ($representations->participating($evidence) as $dto => ['tracked' => $tracked, 'includeRelations' => $includeRelations]) {
			$dtoOid = spl_object_id($dto);
			$reconcileRelations = $includeRelations && $tracked->relationBaselines !== [];
			$reconcileScalars = ! isset($createdDtoIds[$dtoOid])
				&& $tracked->hasPublishedSource($publication->fields);
			if (! $reconcileScalars && ! $reconcileRelations) {
				continue;
			}

			if ($reconcileScalars) {
				$publishedExtensions = [];
				foreach ($evidence->extendedFields($dto) as $field) {
					$targetRec = $tracked->recordForSourceKey($field->getSourcePathKey());
					if ($targetRec !== null && isset($publication->fields[spl_object_id($targetRec)][$field->getFieldName()])) {
						$publishedExtensions[] = $field;
					}
				}
				if ($publishedExtensions !== []) {
					$representations->extendSchema($tracked, $publishedExtensions);
				}
				$boundFields = $this->reconcileScalars($dto, $tracked, $reader->projectionValues($dto, $tracked->schema), $publication->fields, $evidence, $issues);
				$representations->refreshFields($dto, $tracked, $boundFields);
			}

			if (! $reconcileRelations) {
				continue;
			}

			$this->reconcileRelations(
				$dto,
				$tracked,
				$reader->propertiesOf($dto),
				$reader,
				$representations,
				$records,
				$publication->unlinks,
				$evidence,
				$issues,
			);
			$representations->refreshRelations($dto, $tracked);
		}

		return new ReconciliationReport($issues);
	}

	/** @param list<DiscoveredRelation> $relations */
	private function seedCommittedRelationBaselines(ProjectionTracker $representations, array $relations): void
	{
		foreach ($relations as $relation) {
			$tracked = $representations->trackedOf($relation->dto);
			$property = $relation->property;
			if ($tracked === null || $tracked->ignored || isset($tracked->relationBaselines[$property])) {
				continue;
			}
			$members = array_filter($relation->members, static fn (Record $member): bool => ! $member->isDeleted());
			if ($members === [] && $relation->members !== []) {
				continue;
			}

			$singular = $relation->singular;
			$tracked->setRelationBaseline(
				$property,
				$singular ? RelationCoverage::Full : RelationCoverage::Partial,
				$members,
				singular: $singular,
				filtered: ! $singular,
				relationName: $relation->relationName,
			);
			$representations->refreshRelations($relation->dto, $tracked);
		}
	}

	/**
	 * @param array<string, mixed> $props
	 * @param array<int, array<string, true>>|null $publishedFields Nulo indica uma criação.
	 * @param list<ReconciliationIssue> $issues
	 * @return array<string, array{int|string, string}> Confirmed public field bindings for contextual reads.
	 */
	private function reconcileScalars(
		object $dto,
		TrackedRepresentation $tracked,
		array $props,
		?array $publishedFields,
		SyncObservation $evidence,
		array &$issues,
	): array {
		$created = $publishedFields === null;
		$boundFields = [];
		foreach ($tracked->schema->getSources() as $source) {
			$sourceKey = $source->getPathKey();
			$record = $tracked->recordForSourceKey($sourceKey);
			if ($record === null) {
				continue;
			}
			$published = $publishedFields[spl_object_id($record)] ?? [];
			if (! $created && $published === []) {
				continue;
			}
			foreach ($source->getFields() as $field) {
				if (! $created && ! $field->isWritable()) {
					continue;
				}
				$path = $field->getPath();
				[$target, $name, $offsets] = $this->scalarTarget($dto, $tracked->schema, $path);
				if ($target === null) {
					continue;
				}
				$property = $this->mappedProperty($target, $name);
				$present = array_key_exists($path, $props);
				if (! $present && ! ($field->isPublic() && $property !== null && ! $property->isInitialized($target))) {
					continue;
				}
				$column = $field->getFieldName();
				if (! $created && ! isset($published[$column])) {
					continue;
				}
				if (! $record->has($column)) {
					if ($created && $present) {
						$tracked->fieldBaseline[$path] = $props[$path];
					}

					continue;
				}

				$confirmed = $record->get($column);
				if ($offsets === [] && $property !== null) {
					$confirmed = PropertyAssignment::convert($property, $confirmed);
				}
				$current = $props[$path] ?? null;
				$issue = null;
				if (! $present || $current !== $confirmed) {
					if ($evidence->hasScalar($dto, $path)) {
						$lateEdit = $present && $current !== $evidence->scalar($dto, $path);
					} elseif ($evidence->observedScalars($dto)) {
						// Field was absent during sync capture and assigned afterwards.
						$lateEdit = $present;
					} else {
						$observed = array_key_exists($path, $tracked->fieldBaseline) ? $tracked->fieldBaseline[$path] : $current;
						$lateEdit = $present && $current !== $observed;
					}
					if ($lateEdit) {
						$issue = new ReconciliationIssue(
							$dto,
							$path,
							ReconciliationIssueKind::LateLocalEdit,
							"Preserved late edit on '{$path}' after sync capture; confirmed value recorded in baseline.",
							$record,
						);
					} else {
						$issue = $this->assignProperty($target, $path, $confirmed, $record, $property?->getName() ?? $name, $offsets);
						if ($issue !== null) {
							// Um valor que não entrou no DTO não deve produzir escrita no próximo flush.
							$confirmed = $current;
						}
					}
				}
				if ($present || $issue === null) {
					$tracked->fieldBaseline[$path] = $confirmed;
					if ($field->isPublic()) {
						$boundFields[$path] = [$sourceKey, $column];
					}
				}
				if ($issue !== null) {
					$issues[] = $issue;
				}
			}
		}

		return $boundFields;
	}

	/**
	 * @param array<string, mixed> $props
	 * @param array<int, array<string, array<int, true>>> $unlinks
	 * @param list<ReconciliationIssue> $issues
	 */
	private function reconcileRelations(
		object $dto,
		TrackedRepresentation $tracked,
		array $props,
		RepresentationReader $reader,
		ProjectionTracker $representations,
		RecordStore $records,
		array $unlinks,
		SyncObservation $evidence,
		array &$issues,
	): void {
		$rec = $tracked->rootRecord();
		$ownerUnlinks = $unlinks[spl_object_id($rec)] ?? [];
		foreach ($tracked->relationBaselines as $relProp => $meta) {
			if (! array_key_exists($relProp, $props)) {
				continue;
			}

			$relName = $meta['relationName'] ?? $relProp;
			$current = $props[$relProp];
			$relDef = $rec->collection->hasRelation($relName) ? $rec->collection->getRelation($relName) : null;

			if ($relDef === null) {
				$tracked->relationBaselines[$relProp]['members'] = $this->extractProjectedRecords($current, $meta['singular'], $representations);

				continue;
			}

			$nav = RelationDispatcher::navigate($relDef, $rec, $records, $this->services);
			$hasObserved = $evidence->hasRelation($dto, $relProp);
			$observed = $hasObserved ? $evidence->relation($dto, $relProp) : null;
			$lateEdit = $hasObserved && $current !== $observed;
			$removed = $ownerUnlinks[$relName] ?? [];

			if ($meta['singular']) {
				$this->reconcileSingularRelation(
					$dto,
					$tracked,
					$relProp,
					$meta,
					$current,
					$nav,
					$lateEdit,
					$removed,
					$reader,
					$representations,
					$issues,
				);

				continue;
			}

			$this->reconcileManyRelation(
				$dto,
				$tracked,
				$relProp,
				$meta,
				$current,
				$observed,
				$evidence->replacementOrder($rec, $relName),
				$nav,
				$lateEdit,
				$removed,
				$reader,
				$representations,
				$issues,
			);
		}
	}

	/**
	 * @param RelationBaseline $meta Snapshot da baseline antes da reconciliação.
	 * @param array{members: list<Record>, coverage: RelationCoverage} $nav
	 * @param array<int, true> $removed
	 * @param list<ReconciliationIssue> $issues
	 */
	private function reconcileSingularRelation(
		object $dto,
		TrackedRepresentation $tracked,
		string $relProp,
		array $meta,
		mixed $current,
		array $nav,
		bool $lateEdit,
		array $removed,
		RepresentationReader $reader,
		ProjectionTracker $representations,
		array &$issues,
	): void {
		$currentRecord = $this->extractProjectedRecords($current, true, $representations)[0] ?? null;
		$currentMembers = $currentRecord !== null ? [$currentRecord] : [];
		$target = $nav['members'][0] ?? null;
		$navCoverage = $nav['coverage'];
		$baseline = &$tracked->relationBaselines[$relProp];
		$authoritative = $target !== null || $navCoverage === RelationCoverage::Full;
		$selectionCoverage = $meta['filtered'] ? $meta['coverage'] : $navCoverage;
		$propertyName = $this->mappedProperty($dto, $relProp)?->getName() ?? $relProp;

		if ($lateEdit) {
			if ($authoritative) {
				$baseline['members'] = $target !== null ? [$target] : [];
				$baseline['coverage'] = $selectionCoverage;
				if ($target !== null ? $currentRecord === $target : $current === null) {
					return;
				}
			} else {
				$baseline['members'] = array_values(array_filter(
					$baseline['members'],
					static fn (Record $member): bool => ! $member->isDeleted() && ! isset($removed[spl_object_id($member)]),
				));
			}

			$issue = new ReconciliationIssue(
				$dto,
				$relProp,
				ReconciliationIssueKind::LateLocalEdit,
				"Preserved late edit on singular relation '{$relProp}' after sync capture.",
				$target,
			);
			$issues[] = $issue;

			return;
		}

		// A different confirmed target disproves the old link, but may not pass the filter.
		if ($meta['filtered'] && $target !== $currentRecord) {
			$target = null;
		}
		$baseline['members'] = $currentMembers;
		if (! $authoritative
			&& ($currentRecord === null || (! $currentRecord->isDeleted() && ! isset($removed[spl_object_id($currentRecord)])))) {
			return;
		}

		$represented = $currentRecord === $target ? $current : null;
		if ($target !== null && $represented === null) {
			$schema = $this->relatedSchema($tracked, $relProp);
			$sample = $schema === null ? $this->sampleDto($current, true) : null;
			$represented = $this->representMember($target, $schema, $meta, $sample, $reader, $representations);
			if ($represented === null) {
				if ($current !== null && $this->assignProperty($dto, $relProp, null, $target, $propertyName) === null) {
					$baseline['members'] = [];
				}
				$baseline['coverage'] = RelationCoverage::Partial;
				$issue = new ReconciliationIssue(
					$dto,
					$relProp,
					ReconciliationIssueKind::UnrepresentableMember,
					"Confirmed target for singular relation '{$relProp}' has no compatible DTO projection; Record was not exposed.",
					$target,
				);
				$issues[] = $issue;

				return;
			}
		}
		if ($target === null) {
			$represented = null;
		}

		$issue = $current === $represented ? null : $this->assignProperty($dto, $relProp, $represented, $target ?? $currentRecord, $propertyName);
		if ($issue === null) {
			$baseline['members'] = $target !== null ? [$target] : [];
		}
		if ($authoritative) {
			$baseline['coverage'] = $issue === null ? $selectionCoverage : RelationCoverage::Partial;
		}
		if ($issue !== null) {
			$issues[] = $issue;
		}
	}

	/**
	 * @param RelationBaseline $meta Snapshot da baseline antes da reconciliação.
	 * @param array{members: list<Record>, coverage: RelationCoverage} $nav
	 * @param array<int, true> $removed
	 * @param list<ReconciliationIssue> $issues
	 */
	private function reconcileManyRelation(
		object $dto,
		TrackedRepresentation $tracked,
		string $relProp,
		array $meta,
		mixed $current,
		mixed $observed,
		?array $replacementOrder,
		array $nav,
		bool $lateEdit,
		array $removed,
		RepresentationReader $reader,
		ProjectionTracker $representations,
		array &$issues,
	): void {
		$rec = $tracked->rootRecord();
		$confirmed = $nav['members'];
		$navCoverage = $nav['coverage'];
		$baseline = &$tracked->relationBaselines[$relProp];
		foreach ($meta['occurrences'] ?? [] as $id => [$occurrence, $target]) {
			if ($occurrence->isDeleted() || $target->isDeleted()
				|| (($navCoverage === RelationCoverage::Full || isset($removed[spl_object_id($target)])) && ! in_array($target, $confirmed, true))) {
				unset($baseline['occurrences'][$id]);
			}
		}
		$canAddConfirmedMembers = ! $meta['filtered'] && $meta['coverage'] === RelationCoverage::Full;
		$isFullUnfilteredDto = $canAddConfirmedMembers && $navCoverage === RelationCoverage::Full;

		if ($lateEdit) {
			// Preserva a edição tardia em $dto->{$relProp} e avança o baseline apenas com o que já estava refletido
			// e permanece confirmado (sem injetar membros novos não refletidos que gerariam unlink fantasma).
			$nextBaseline = [];
			foreach ($this->extractProjectedPairs($observed, $representations) as [$object, $memberRec]) {
				if ($memberRec->isDeleted() || $representations->trackedOf($object)?->occurrence?->isDeleted()) {
					continue;
				}
				if ((isset($removed[spl_object_id($memberRec)]) || $navCoverage === RelationCoverage::Full)
					&& ! in_array($memberRec, $confirmed, true)) {
					continue;
				}
				$nextBaseline[] = $memberRec;
			}

			$baseline['members'] = $nextBaseline;
			if ($isFullUnfilteredDto) {
				foreach ($confirmed as $memberRec) {
					if (! in_array($memberRec, $nextBaseline, true)) {
						$baseline['coverage'] = RelationCoverage::Partial;

						break;
					}
				}
			}

			$issue = new ReconciliationIssue(
				$dto,
				$relProp,
				ReconciliationIssueKind::LateLocalEdit,
				"Preserved late edit on relation '{$relProp}' after sync capture.",
				$rec,
			);
			$issues[] = $issue;

			return;
		}

		$currentPairs = $this->extractProjectedPairs($current, $representations);
		$reconciledObjects = [];
		$reconciledRecords = [];
		/** @var list<Record> $unrepresentable */
		$unrepresentable = [];

		// A replacement supersedes earlier local removals. Restore only this projection's
		// surviving items, in their observed order, even when several share a destination.
		$pairs = $currentPairs;
		if ($replacementOrder !== null && isset($baseline['occurrences'])) {
			$pairs = array_fill_keys(array_keys($baseline['occurrences']), null);
			foreach ($currentPairs as [$object, $member]) {
				$occurrence = $representations->trackedOf($object)?->occurrence;
				$pairs[spl_object_id($occurrence ?? $object)] = [$object, $member];
			}
			foreach ($baseline['occurrences'] as $id => [$occurrence, $member]) {
				if (isset($pairs[$id])) {
					continue;
				}
				$object = $this->representMember($member, $this->relatedSchema($tracked, $relProp), $meta, null, $reader, $representations, $occurrence);
				if ($object === null) {
					$unrepresentable[] = $member;
					unset($pairs[$id]);
				} else {
					$pairs[$id] = [$object, $member];
				}
			}
		}
		foreach ($pairs as [$object, $member]) {
			if (isset($meta['occurrences']) && $representations->trackedOf($object)?->occurrence?->isDeleted()) {
				continue;
			}
			$confirmedMember = in_array($member, $confirmed, true);
			if ((! $isFullUnfilteredDto && $member->isDeleted())
				|| (! $confirmedMember && (isset($removed[spl_object_id($member)]) || $navCoverage === RelationCoverage::Full))) {
				continue;
			}
			$reconciledObjects[] = $object;
			$reconciledRecords[] = $member;
		}
		if ($canAddConfirmedMembers) {
			$schema = $this->relatedSchema($tracked, $relProp);
			$sample = $schema === null ? $this->sampleDto($current, false) : null;
			foreach ($confirmed as $member) {
				if (in_array($member, $reconciledRecords, true) || in_array($member, $unrepresentable, true)) {
					continue;
				}
				$represented = $this->representMember($member, $schema, $meta, $sample, $reader, $representations);
				if ($represented === null) {
					$unrepresentable[] = $member;
				} else {
					$reconciledObjects[] = $represented;
					$reconciledRecords[] = $member;
				}
			}
		}

		if ($isFullUnfilteredDto && $replacementOrder !== null) {
			// Order only the members confirmed by navigation, never infer membership from intent.
			$byId = [];
			foreach ($reconciledRecords as $i => $record) {
				$byId[spl_object_id($record)][] = [$record, $reconciledObjects[$i]];
			}
			$ordered = [];
			foreach ($replacementOrder as $record) {
				$id = spl_object_id($record);
				if (isset($byId[$id])) {
					$ordered[$id] = $byId[$id];
				}
			}
			$pairs = array_merge(...array_values($ordered + $byId));
			$reconciledRecords = array_column($pairs, 0);
			$reconciledObjects = array_column($pairs, 1);
		}

		$propertyName = $this->mappedProperty($dto, $relProp)?->getName() ?? $relProp;
		if ($current === $reconciledObjects || ($issue = $this->assignProperty($dto, $relProp, $reconciledObjects, $rec, $propertyName)) === null) {
			$baseline['members'] = $reconciledRecords;
			if (isset($baseline['occurrences'])) {
				$baseline['occurrences'] = $representations->occurrencesOf($reconciledObjects);
			}
		} else {
			$baseline['members'] = array_column($currentPairs, 1);
			$baseline['coverage'] = RelationCoverage::Partial;

			$issues[] = $issue;
		}

		if ($unrepresentable !== []) {
			$baseline['coverage'] = RelationCoverage::Partial;
			foreach ($unrepresentable as $missingRec) {
				$issue = new ReconciliationIssue(
					$dto,
					$relProp,
					ReconciliationIssueKind::UnrepresentableMember,
					"Confirmed member for relation '{$relProp}' has no compatible DTO projection; Record was not exposed.",
					$missingRec,
				);
				$issues[] = $issue;
			}
		}
	}

	private function relatedSchema(TrackedRepresentation $owner, string $relProp): ?RepresentationSchema
	{
		return $owner->schema->hasRelation($relProp)
			? $owner->schema->getRelation($relProp)->getRelatedSchema()
			: null;
	}

	/**
	 * @param RelationBaseline $meta
	 */
	private function representMember(
		Record $record,
		?RepresentationSchema $expectedSchema,
		array $meta,
		?object $sample,
		RepresentationReader $reader,
		ProjectionTracker $representations,
		?Record $occurrence = null,
	): ?object {
		if ($expectedSchema === null && ($meta['storesRecords'] ?? false) && $sample === null) {
			return $record;
		}

		$memberClass = $meta['memberClass'] ?? ($sample !== null ? $sample::class : null);
		$manualKeys = $sample !== null ? $this->sortedPropertyKeys($sample, $reader) : null;

		foreach ($representations->projectionsOf($record) as $candidate => $tracked) {
			// A shared target alone cannot establish which item's fields belong to this owner.
			if ($tracked->occurrence !== $occurrence) {
				continue;
			}
			if ($memberClass !== null && $candidate::class !== $memberClass) {
				continue;
			}

			if ($expectedSchema !== null) {
				$visited = [];
				if ($this->matchesSchema($tracked->schema, $expectedSchema, $visited)
					&& $this->hasProjectedProperties($candidate, $expectedSchema, $reader)) {
					return $candidate;
				}
			} elseif ($manualKeys !== null) {
				if ($this->sortedPropertyKeys($candidate, $reader) === $manualKeys) {
					return $candidate;
				}
			} elseif ($tracked->schema->getCollection() === $record->collection) {
				return $candidate;
			}
		}

		return null;
	}

	/** @param array<int, array<int, true>> $visited Pares de identidades dos schemas comparados. */
	private function matchesSchema(RepresentationSchema $candidate, RepresentationSchema $expected, array &$visited): bool
	{
		if ($candidate === $expected) {
			return true;
		}
		if ($candidate->getCollection() !== $expected->getCollection()
			|| $candidate->getExpressions() !== [] || $expected->getExpressions() !== []) {
			return false;
		}

		$candidateId = spl_object_id($candidate);
		$expectedId = spl_object_id($expected);
		if (isset($visited[$candidateId][$expectedId])) {
			return true;
		}
		$visited[$candidateId][$expectedId] = true;

		$fields = $expected->getPublicFields();
		if (count($candidate->getPublicFields()) !== count($fields)) {
			return false;
		}
		foreach ($fields as $field) {
			$path = $field->getPath();
			if (! $candidate->hasField($path)) {
				return false;
			}
			$other = $candidate->getField($path);
			if (! $other->isPublic()
				|| $other->getCollection() !== $field->getCollection()
				|| $other->getFieldName() !== $field->getFieldName()
				|| $other->isWritable() !== $field->isWritable()
				|| $other->getSelectionPath() !== $field->getSelectionPath()
				|| ($field->getSelectionPath() === null && $candidate->getOrigin() !== $expected->getOrigin())) {
				return false;
			}
		}

		$visible = static fn (RelationNode $relation): bool => $relation->isVisible();
		$relations = array_filter($expected->getRelations(), $visible);
		if (count(array_filter($candidate->getRelations(), $visible)) !== count($relations)) {
			return false;
		}
		foreach ($relations as $relation) {
			$path = $relation->getPath();
			if (! $candidate->hasRelation($path)) {
				return false;
			}
			$other = $candidate->getRelation($path);
			if (! $other->isVisible()
				|| $other->getDefinition() !== $relation->getDefinition()
				|| $other->requiresQueryConstraints() !== $relation->requiresQueryConstraints()
				|| ! $this->matchesSchema($other->getRelatedSchema(), $relation->getRelatedSchema(), $visited)) {
				return false;
			}
		}

		return true;
	}

	private function hasProjectedProperties(object $candidate, RepresentationSchema $expected, RepresentationReader $reader): bool
	{
		// Adoção manual ou propriedades adicionadas pela aplicação podem divergir do schema.
		$properties = $reader->propertiesOf($candidate);
		$paths = array_fill_keys($expected->getPublicScalarPaths(), true);
		foreach ($expected->getRelations() as $relation) {
			if ($relation->isVisible()) {
				$paths[$relation->getPath()] = true;
			}
		}

		return count($properties) === count($paths) && array_diff_key($properties, $paths) === [];
	}

	/** @return list<string> */
	private function sortedPropertyKeys(object $dto, RepresentationReader $reader): array
	{
		$keys = array_keys($reader->propertiesOf($dto));
		sort($keys);

		return $keys;
	}

	private function sampleDto(mixed $current, bool $singular): ?object
	{
		if ($singular) {
			return is_object($current) && ! $current instanceof Record ? $current : null;
		}
		if (is_array($current)) {
			foreach ($current as $item) {
				if (is_object($item) && ! $item instanceof Record) {
					return $item;
				}
			}
		}

		return null;
	}

	/**
	 * @return list<array{0: object, 1: Record}>
	 */
	private function extractProjectedPairs(mixed $value, ProjectionTracker $representations): array
	{
		if (! is_array($value)) {
			return [];
		}

		$out = [];
		foreach ($value as $item) {
			if ($item instanceof Record) {
				$out[] = [$item, $item];
			} elseif (is_object($item)) {
				$r = $representations->recordOf($item);
				if ($r !== null) {
					$out[] = [$item, $r];
				}
			}
		}

		return $out;
	}

	/** @return list<Record> */
	private function extractProjectedRecords(mixed $value, bool $singular, ProjectionTracker $representations): array
	{
		$pairs = $this->extractProjectedPairs($singular ? [$value] : $value, $representations);

		return array_column($pairs, 1);
	}

	/** @return array{?object, string, list<string>} The innermost object, its property and any offsets inside it. */
	private function scalarTarget(object $dto, RepresentationSchema $schema, string $path): array
	{
		$segments = $schema->getGroupedPaths()[$path] ?? null;
		if ($segments === null) {
			return [$dto, $path, []];
		}

		$current = $dto;
		$offsets = [];
		$name = $path;
		foreach ($segments as $segment) {
			if (is_object($current)) {
				$dto = $current;
				$name = $segment;
				$offsets = [];
				$property = $this->mappedProperty($dto, $name)?->getName() ?? $name;
				$current = $dto->{$property} ?? null;
			} elseif (is_array($current)) {
				$offsets[] = $segment;
				$current = $current[$segment] ?? null;
			} else {
				return [null, $path, []];
			}
		}

		return [$dto, $name, $offsets];
	}

	private function mappedProperty(object $dto, string $path): ?ReflectionProperty
	{
		return $this->propertyMetadata($dto)['mapped'][$path] ?? null;
	}

	/** @param list<string> $offsets */
	private function assignProperty(object $dto, string $path, mixed $value, ?Record $record, ?string $propertyName = null, array $offsets = []): ?ReconciliationIssue
	{
		$propertyName ??= $path;
		$property = $this->propertyMetadata($dto)['declared'][$propertyName] ?? null;
		if ($property !== null) {
			if ($property->isPublic() && $property->isReadOnly()) {
				return new ReconciliationIssue(
					$dto,
					$path,
					ReconciliationIssueKind::ReadOnlyProperty,
					"Cannot assign confirmed value to initialized readonly property '{$path}'.",
					$record,
				);
			}
			if (! $property->isPublic() || ($offsets === [] && $value === null && $property->getType()?->allowsNull() === false)) {
				return new ReconciliationIssue(
					$dto,
					$path,
					ReconciliationIssueKind::NonNullableProperty,
					"Cannot clear non-nullable property '{$path}' on DTO.",
					$record,
				);
			}
		}

		if ($offsets === []) {
			$dto->{$propertyName} = $value;
		} else {
			$entry = &$dto->{$propertyName};
			foreach ($offsets as $offset) {
				$entry = &$entry[$offset];
			}
			$entry = $value;
		}

		return null;
	}

	/**
	 * @return array{declared: array<string, ReflectionProperty>, mapped: array<string, ReflectionProperty>}
	 */
	private function propertyMetadata(object $dto): array
	{
		$class = $dto::class;
		if (! isset($this->propertyMetaCache[$class])) {
			$map = [];
			$mapped = [];
			$rc = new ReflectionClass($class);
			foreach ($rc->getProperties() as $prop) {
				if ($prop->isStatic()) {
					continue;
				}
				if ($prop->isPublic() && $prop->getAttributes(Hidden::class) === []) {
					$alias = $prop->getAttributes(MapTo::class)[0] ?? null;
					$mapped[$alias?->newInstance()->getName() ?? $prop->getName()] ??= $prop;
				}
				$map[$prop->getName()] = $prop;
			}
			$this->propertyMetaCache[$class] = ['declared' => $map, 'mapped' => $mapped];
		}

		return $this->propertyMetaCache[$class];
	}
}
