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
use function is_array;
use function is_object;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Exception\MappingException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Policy\RejectUnknownKeysPolicy;
use ON\Data\Mapper\PropertySnapshot;
use ON\Data\ORM\Relation\RelationDispatcher;
use ON\Data\ORM\Relation\RelationReadback;
use ON\Data\ORM\Representation\RepresentationAttacher;
use ON\Data\ORM\Representation\RepresentationTracker;
use ON\Data\ORM\Sync\DiscoveredRelation;
use ON\Data\ORM\Sync\SyncObservationInterface;
use ON\Data\Query\Result\MaterializedFields;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\Result\RelationBinding;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\ValueNodeInterface;
use ON\Data\Support\ServiceResolverInterface;
use function sort;
use function spl_object_id;

/**
 * Post-commit reconciliation:
 * - Reads the per-DTO evidence closed by the synchronizer before post-sync hooks.
 * - Preserves late edits made after capture for the next flush();
 * - Never leaks an internal Record into DTO projections (even when empty or null), flagging them incomplete.
 *
 * @phpstan-type RelationBaseline array{coverage: RelationCoverage, members: list<Record>, singular: bool, filtered: bool, orderSpec: ?string, relationName?: string, storesRecords?: bool, memberClass?: class-string, occurrences?: array<array-key, array{Record, Record}>}
 */
final class Reconciler
{
	public function __construct(
		private readonly ConversionGateway $gateway,
		private readonly ServiceResolverInterface $services,
		private readonly RepresentationAttacher $attacher,
		private readonly RecordStore $records,
	) {
	}

	/**
	 * Reconcile DTOs using the closed capture and publication from the same committed attempt.
	 */
	public function reconcile(
		RepresentationTracker $representations,
		RelationReadback $readback,
		PublishedRecordChanges $publication,
		SyncObservationInterface $evidence,
	): ReconciliationReport {
		/** @var list<ReconciliationIssue> $issues */
		$issues = [];
		/** @var array<int, true> $createdDtoIds */
		$createdDtoIds = [];
		$reader = new PropertySnapshot($this->gateway);

		foreach ($evidence->createdDtos() as $created) {
			$dto = $created->dto;
			$rec = $publication->getRecord($created->record);
			if ($this->records->isDeleted($rec)) {
				continue;
			}
			$tracked = $this->attacher->prepareRecord(
				$dto,
				$created->schema,
				$rec,
				reader: $reader,
				properties: $evidence->getScalars($dto),
			);
			$tracked = $this->reconcileScalars($dto, $tracked, $reader, null, $evidence, $issues);
			$representations->attach($dto, $tracked);
			$createdDtoIds[spl_object_id($dto)] = true;
		}

		$this->seedCommittedRelationBaselines($representations, $evidence->newRelations(), $publication);
		foreach ($representations->participating($evidence) as $dto => ['tracked' => $tracked]) {
			$representations->attach($dto, $this->refreshSources($tracked, $publication->fields));
		}

		foreach ($representations->participating($evidence) as $dto => ['tracked' => $tracked, 'includeRelations' => $includeRelations]) {
			$dtoOid = spl_object_id($dto);
			$reconcileRelations = $includeRelations && $tracked->getRelations() !== [];
			$reconcileScalars = ! isset($createdDtoIds[$dtoOid])
				&& array_filter($tracked->getSources(), static fn (Record $record): bool => isset($publication->fields[$record->getIdentity()])) !== [];
			if (! $reconcileScalars && ! $reconcileRelations) {
				continue;
			}

			if ($reconcileScalars) {
				$publishedExtensions = [];
				foreach ($evidence->extendedFields($dto) as $field) {
					$targetRec = $tracked->getSource($field->getSourcePathKey());
					if ($targetRec !== null && isset($publication->fields[$targetRec->getIdentity()][$field->getFieldName()])) {
						$publishedExtensions[] = $field;
					}
				}
				if ($publishedExtensions !== []) {
					$tracked = $tracked->withBindings(schema: $tracked->getSchema()->withAdditionalFields(...$publishedExtensions));
				}
				$tracked = $this->reconcileScalars($dto, $tracked, $reader, $publication->fields, $evidence, $issues);
			}

			if ($reconcileRelations) {
				$tracked = $this->reconcileRelations(
					$dto,
					$tracked,
					$reader->read($dto),
					$reader,
					$representations,
					$readback,
					$publication,
					$evidence,
					$issues,
				);
			}

			$representations->attach($dto, $tracked);
		}

		return new ReconciliationReport($issues);
	}

	/** @param list<DiscoveredRelation> $relations */
	private function seedCommittedRelationBaselines(RepresentationTracker $representations, array $relations, PublishedRecordChanges $publication): void
	{
		foreach ($relations as $relation) {
			$tracked = $representations->getRepresentation($relation->dto);
			$property = $relation->property;
			if ($tracked === null || $representations->isIgnored($relation->dto) || $tracked->getRelation($property) !== null) {
				continue;
			}
			$members = array_filter(array_map($publication->getRecord(...), $relation->members), fn (Record $member): bool => ! $this->records->isDeleted($member));
			if ($members === [] && $relation->members !== []) {
				continue;
			}

			$singular = $relation->singular;
			$representations->trackRelation(
				$relation->dto,
				$property,
				$singular ? RelationCoverage::Full : RelationCoverage::Partial,
				$members,
				singular: $singular,
				filtered: ! $singular,
				relationName: $relation->relationName,
			);
		}
	}

	/** @param array<array-key, array<string, true>> $published */
	private function refreshSources(RecordRepresentation $view, array $published): RecordRepresentation
	{
		$current = fn (Record $record): Record => isset($published[$record->getIdentity()]) ? $this->records->getCurrent($record) : $record;
		$relations = $view->getRelationBaselines();
		foreach ($relations as $path => $entry) {
			$relations[$path]['members'] = array_map($current, $entry['members']);
			foreach ($entry['occurrences'] ?? [] as $id => $pair) {
				$relations[$path]['occurrences'][$id] = array_map($current, $pair);
			}
		}

		return $view->withBindings(
			relations: array_map(RelationBinding::fromObservation(...), $relations),
			sources: array_map($current, $view->getSources()),
		);
	}

	/**
	 * @param array<array-key, array<string, true>>|null $publishedFields Null indicates a creation.
	 * @param list<ReconciliationIssue> $issues
	 */
	private function reconcileScalars(
		object $dto,
		RecordRepresentation $tracked,
		PropertySnapshot $reader,
		?array $publishedFields,
		SyncObservationInterface $evidence,
		array &$issues,
	): RecordRepresentation {
		$baseline = $tracked->getValues() + $tracked->getDefaults();
		$outputs = $tracked->getOutputs();
		$props = $reader->read($dto, $tracked->getSchema()->getGroupedPaths());
		$created = $publishedFields === null;
		$boundFields = [];
		$boundValues = [];
		$updates = [];
		$values = new MaterializedFields($this->gateway);
		foreach ($tracked->getSchema()->getSources() as $source) {
			$sourceKey = $source->getPathKey();
			$record = $tracked->getSource($sourceKey);
			if ($record === null) {
				continue;
			}
			$published = $publishedFields[$record->getIdentity()] ?? [];
			if (! $created && $published === []) {
				continue;
			}
			foreach ($source->getFields() as $field) {
				if (! $created && ! $field->isWritable()) {
					continue;
				}
				$path = $field->getPath();
				$present = array_key_exists($path, $props);
				if (! $present && ! ($field->isPublic() && $reader->isUninitialized($dto, $path))) {
					continue;
				}
				$column = $field->getFieldName();
				if (! $created && ! isset($published[$column])) {
					continue;
				}
				if (! $record->has($column)) {
					continue;
				}

				$confirmed = $values->get($field, $record->get($column));
				$current = $props[$path] ?? null;
				if (! $present || $current !== $confirmed) {
					if ($evidence->hasScalar($dto, $path)) {
						$lateEdit = $present && $current !== $evidence->scalar($dto, $path);
					} elseif ($evidence->observedScalars($dto)) {
						// Field was absent during sync capture and assigned afterwards.
						$lateEdit = $present;
					} else {
						$lateEdit = $present
							&& array_key_exists($path, $baseline)
							&& $current !== $baseline[$path];
					}
					if ($lateEdit) {
						$issues[] = new ReconciliationIssue(
							$dto,
							$path,
							ReconciliationIssueKind::LateLocalEdit,
							"Preserved late edit on '{$path}' after sync capture; confirmed value recorded in baseline.",
							$record,
						);
					} else {
						$updates[$path] = $confirmed;
					}
				}
				if ($field->isPublic()) {
					$boundFields[$path] = $field;
					$boundValues[$path] = $confirmed;
				}
			}
		}

		foreach ($tracked->getSchema()->getComputedNodes() as $computed) {
			$anyPublished = $created;
			$inputs = [];
			$complete = true;
			foreach ($computed->getInputs() as $inputName => $inputField) {
				$inputRecord = $tracked->getSource($inputField->getSourcePathKey());
				$fieldName = $inputField->getFieldName();
				if ($inputRecord === null) {
					if ($inputField->shouldSkipWhenMissing()) {
						$inputs[$inputName] = null;

						continue;
					}
					$complete = false;

					break;
				}
				if (! $anyPublished && isset($publishedFields[$inputRecord->getIdentity()][$fieldName])) {
					$anyPublished = true;
				}
				if (! $inputRecord->has($fieldName)) {
					$complete = false;

					break;
				}
				$inputs[$inputName] = $values->get($inputField, $inputRecord->get($fieldName));
			}
			if (! $anyPublished && $computed->isWritable()) {
				foreach ($computed->getOutputs() as $outputField) {
					$outputRecord = $tracked->getSource($outputField->getSourcePathKey());
					if ($outputRecord !== null && isset($publishedFields[$outputRecord->getIdentity()][$outputField->getFieldName()])) {
						$anyPublished = true;

						break;
					}
				}
			}
			if (! $anyPublished) {
				continue;
			}

			$path = $computed->getPath();
			if (! $complete) {
				if ($computed->isWritable() && $evidence->hasScalar($dto, $path)) {
					$observed = $evidence->scalar($dto, $path);
					$present = array_key_exists($path, $props);
					$current = $props[$path] ?? null;
					if ($present && $current !== $observed) {
						$issues[] = new ReconciliationIssue(
							$dto,
							$path,
							ReconciliationIssueKind::LateLocalEdit,
							"Preserved late edit on '{$path}' after sync capture; confirmed value recorded in baseline.",
							$tracked->getRootRecord(),
						);
					}
					$nextDecomposed = $outputs[$path] ?? [];
					foreach ($computed->getOutputs() as $outputKey => $outputField) {
						$outputRecord = $tracked->getSource($outputField->getSourcePathKey());
						if ($outputRecord !== null && $outputRecord->has($outputField->getFieldName())) {
							$nextDecomposed[$outputKey] = $values->get($outputField, $outputRecord->get($outputField->getFieldName()));
						}
					}
					$boundValues[$path] = $observed;
					$outputs[$path] = $nextDecomposed;
				}

				continue;
			}

			unset($outputs[$path]);
			$confirmed = $boundValues[$path] = $computed->evaluate($inputs);

			$present = array_key_exists($path, $props);
			if (! $present && ! $reader->isUninitialized($dto, $path)) {
				continue;
			}

			$current = $props[$path] ?? null;
			if (! $present || $current !== $confirmed) {
				if ($evidence->hasScalar($dto, $path)) {
					$lateEdit = $present && $current !== $evidence->scalar($dto, $path);
				} elseif ($evidence->observedScalars($dto)) {
					$lateEdit = $present;
				} else {
					$lateEdit = $present && array_key_exists($path, $baseline) && $current !== $baseline[$path];
				}
				if ($lateEdit) {
					$issues[] = new ReconciliationIssue(
						$dto,
						$path,
						ReconciliationIssueKind::LateLocalEdit,
						"Preserved late edit on '{$path}' after sync capture; confirmed value recorded in baseline.",
						$tracked->getRootRecord(),
					);
				} else {
					$updates[$path] = $confirmed;
				}
			}
		}

		if ($updates !== []) {
			$this->refresh($dto, $updates);

			// Baselines must reflect the values PHP actually stored, including writer conversions.
			$values = (new PropertySnapshot($this->gateway))->read($dto, array_keys($updates));
			foreach ($updates as $path => $_) {
				if (! array_key_exists($path, $values)) {
					throw new MappingException("Mapped output '{$path}' is missing after updating " . $dto::class . '.');
				}
				if (array_key_exists($path, $boundValues)) {
					$boundValues[$path] = $values[$path];
				}
			}
		}

		return $tracked->withBindings($boundFields, $boundValues, outputs: $outputs);
	}

	/**
	 * @param array<string, mixed> $props
	 * @param list<ReconciliationIssue> $issues
	 */
	private function reconcileRelations(
		object $dto,
		RecordRepresentation $tracked,
		array $props,
		PropertySnapshot $reader,
		RepresentationTracker $representations,
		RelationReadback $readback,
		PublishedRecordChanges $publication,
		SyncObservationInterface $evidence,
		array &$issues,
	): RecordRepresentation {
		$baselines = $tracked->getRelationBaselines();
		$rec = $tracked->getRootRecord();
		$ownerUnlinks = $publication->unlinks[$rec->getIdentity()] ?? [];
		foreach ($baselines as $relProp => $meta) {
			if (! array_key_exists($relProp, $props)) {
				continue;
			}

			$relName = $meta['relationName'] ?? $relProp;
			$current = $props[$relProp];
			$relDef = $rec->collection->hasRelation($relName) ? $rec->collection->getRelation($relName) : null;

			if ($relDef === null) {
				$baselines[$relProp]['members'] = $this->extractProjectedRecords($current, $meta['singular'], $representations);

				continue;
			}

			$nav = $readback->getMembership($rec, $relDef);
			if ($nav === null) {
				$nav = RelationDispatcher::navigate($relDef, $rec, $this->records, $this->services);
			} else {
				$nav['members'] = array_map($this->records->getCurrent(...), $nav['members']);
				if ($meta['coverage'] === RelationCoverage::Full) {
					$baselines[$relProp]['coverage'] = $nav['coverage'];
				}
			}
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
					$baselines[$relProp],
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

			$order = $evidence->replacementOrder($rec, $relName);
			$this->reconcileManyRelation(
				$dto,
				$tracked,
				$relProp,
				$meta,
				$baselines[$relProp],
				$current,
				$observed,
				$order === null ? null : array_map($publication->getRecord(...), $order),
				$nav,
				$lateEdit,
				$removed,
				$reader,
				$representations,
				$issues,
			);
		}

		return $tracked->withBindings(relations: array_map(RelationBinding::fromObservation(...), $baselines));
	}

	/**
	 * @param RelationBaseline $meta Baseline snapshot prior to reconciliation.
	 * @param array{members: list<Record>, coverage: RelationCoverage} $nav
	 * @param array<array-key, true> $removed
	 * @param list<ReconciliationIssue> $issues
	 */
	private function reconcileSingularRelation(
		object $dto,
		RecordRepresentation $tracked,
		string $relProp,
		array $meta,
		array &$baseline,
		mixed $current,
		array $nav,
		bool $lateEdit,
		array $removed,
		PropertySnapshot $reader,
		RepresentationTracker $representations,
		array &$issues,
	): void {
		$currentRecord = $this->extractProjectedRecords($current, true, $representations)[0] ?? null;
		$currentMembers = $currentRecord !== null ? [$currentRecord] : [];
		$target = $nav['members'][0] ?? null;
		$navCoverage = $nav['coverage'];
		$authoritative = $target !== null || $navCoverage === RelationCoverage::Full;
		$selectionCoverage = $meta['filtered'] ? $meta['coverage'] : $navCoverage;

		if ($lateEdit) {
			if ($authoritative) {
				$baseline['members'] = $target !== null ? [$target] : [];
				$baseline['coverage'] = $selectionCoverage;
				if ($target !== null ? $currentRecord?->getIdentity() === $target?->getIdentity() : $current === null) {
					return;
				}
			} else {
				$baseline['members'] = array_values(array_filter(
					$baseline['members'],
					fn (Record $member): bool => ! $this->records->isDeleted($member) && ! isset($removed[$member->getIdentity()]),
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
		if ($meta['filtered'] && $target?->getIdentity() !== $currentRecord?->getIdentity()) {
			$target = null;
		}
		$baseline['members'] = $currentMembers;
		if (! $authoritative
			&& ($currentRecord === null || (! $this->records->isDeleted($currentRecord) && ! isset($removed[$currentRecord->getIdentity()])))) {
			return;
		}

		$represented = $currentRecord?->getIdentity() === $target?->getIdentity() ? $current : null;
		if ($target !== null && $represented === null) {
			$schema = $this->relatedSchema($tracked, $relProp);
			$sample = $schema === null ? $this->sampleDto($current, true) : null;
			$represented = $this->representMember($target, $schema, $meta, $sample, $reader, $representations);
			if ($represented === null) {
				if ($current !== null) {
					$this->refresh($dto, [$relProp => null]);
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

		if ($current !== $represented) {
			$this->refresh($dto, [$relProp => $represented]);
		}
		$baseline['members'] = $target !== null ? [$target] : [];
		if ($authoritative) {
			$baseline['coverage'] = $selectionCoverage;
		}
	}

	/**
	 * @param RelationBaseline $meta Baseline snapshot prior to reconciliation.
	 * @param array{members: list<Record>, coverage: RelationCoverage} $nav
	 * @param array<array-key, true> $removed
	 * @param list<ReconciliationIssue> $issues
	 */
	private function reconcileManyRelation(
		object $dto,
		RecordRepresentation $tracked,
		string $relProp,
		array $meta,
		array &$baseline,
		mixed $current,
		mixed $observed,
		?array $replacementOrder,
		array $nav,
		bool $lateEdit,
		array $removed,
		PropertySnapshot $reader,
		RepresentationTracker $representations,
		array &$issues,
	): void {
		$rec = $tracked->getRootRecord();
		$confirmed = $nav['members'];
		$navCoverage = $nav['coverage'];
		foreach ($meta['occurrences'] ?? [] as $id => [$occurrence, $target]) {
			if ($this->records->isDeleted($occurrence) || $this->records->isDeleted($target)
				|| (($navCoverage === RelationCoverage::Full || isset($removed[$target->getIdentity()])) && ! $target->isIn($confirmed))) {
				unset($baseline['occurrences'][$id]);
			}
		}
		$canAddConfirmedMembers = ! $meta['filtered'] && $meta['coverage'] === RelationCoverage::Full;
		$isFullUnfilteredDto = $canAddConfirmedMembers && $navCoverage === RelationCoverage::Full;

		if ($lateEdit) {
			// Preserve the late edit on $dto->{$relProp} and advance the baseline only with what was
			// already reflected and remains confirmed (without injecting unreflected members that would cause phantom unlinks).
			$nextBaseline = [];
			foreach ($this->extractProjectedPairs($observed, $representations) as [$object, $memberRec]) {
				$occurrence = $representations->getRepresentation($object)?->getOccurrence();
				if ($this->records->isDeleted($memberRec) || ($occurrence !== null && $this->records->isDeleted($occurrence))) {
					continue;
				}
				if ((isset($removed[$memberRec->getIdentity()]) || $navCoverage === RelationCoverage::Full)
					&& ! $memberRec->isIn($confirmed)) {
					continue;
				}
				$nextBaseline[] = $memberRec;
			}

			$baseline['members'] = $nextBaseline;
			if ($isFullUnfilteredDto) {
				foreach ($confirmed as $memberRec) {
					if (! $memberRec->isIn($nextBaseline)) {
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
				$occurrence = $representations->getRepresentation($object)?->getOccurrence();
				$pairs[$occurrence?->getIdentity() ?? spl_object_id($object)] = [$object, $member];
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
			$occurrence = $representations->getRepresentation($object)?->getOccurrence();
			if ($occurrence !== null && $this->records->isDeleted($occurrence)) {
				continue;
			}
			$confirmedMember = $member->isIn($confirmed);
			if ((! $isFullUnfilteredDto && $this->records->isDeleted($member))
				|| (! $confirmedMember && (isset($removed[$member->getIdentity()]) || $navCoverage === RelationCoverage::Full))) {
				continue;
			}
			$reconciledObjects[] = $object;
			$reconciledRecords[] = $member;
		}
		if ($canAddConfirmedMembers) {
			$schema = $this->relatedSchema($tracked, $relProp);
			$sample = $schema === null ? $this->sampleDto($current, false) : null;
			foreach ($confirmed as $member) {
				if ($member->isIn($reconciledRecords) || $member->isIn($unrepresentable)) {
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
				$byId[$record->getIdentity()][] = [$record, $reconciledObjects[$i]];
			}
			$ordered = [];
			foreach ($replacementOrder as $record) {
				$id = $record->getIdentity();
				if (isset($byId[$id])) {
					$ordered[$id] = $byId[$id];
				}
			}
			$pairs = array_merge(...array_values($ordered + $byId));
			$reconciledRecords = array_column($pairs, 0);
			$reconciledObjects = array_column($pairs, 1);
		}

		if ($current !== $reconciledObjects) {
			$this->refresh($dto, [$relProp => $reconciledObjects]);
		}
		$baseline['members'] = $reconciledRecords;
		if (isset($baseline['occurrences'])) {
			$baseline['occurrences'] = $representations->getOccurrences($reconciledObjects);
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

	private function relatedSchema(RecordRepresentation $owner, string $relProp): ?RepresentationSchema
	{
		return $owner->getSchema()->hasRelation($relProp)
			? $owner->getSchema()->getRelation($relProp)->getRelatedSchema()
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
		PropertySnapshot $reader,
		RepresentationTracker $representations,
		?Record $occurrence = null,
	): ?object {
		if ($expectedSchema === null && ($meta['storesRecords'] ?? false) && $sample === null) {
			return $record;
		}

		$memberClass = $meta['memberClass'] ?? ($sample !== null ? $sample::class : null);
		$manualKeys = $sample !== null ? $this->sortedPropertyKeys($sample, $reader) : null;

		foreach ($representations->getProjections($record) as $candidate => $tracked) {
			// A shared target alone cannot establish which item's fields belong to this owner.
			if ($tracked->getOccurrence()?->getIdentity() !== $occurrence?->getIdentity()) {
				continue;
			}
			if ($memberClass !== null && $candidate::class !== $memberClass) {
				continue;
			}

			if ($expectedSchema !== null) {
				$visited = [];
				if ($this->matchesSchema($tracked->getSchema(), $expectedSchema, $visited)
					&& $this->hasProjectedProperties($candidate, $expectedSchema, $reader)) {
					return $candidate;
				}
			} elseif ($manualKeys !== null) {
				if ($this->sortedPropertyKeys($candidate, $reader) === $manualKeys) {
					return $candidate;
				}
			} elseif ($tracked->getSchema()->getCollection() === $record->collection) {
				return $candidate;
			}
		}

		return null;
	}

	/** @param array<int, array<int, true>> $visited Pairs of compared schema object IDs. */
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

		$fields = $expected->getFields(public: true);
		if (count($candidate->getFields(public: true)) !== count($fields)) {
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

		$computedNodes = $expected->getComputedNodes();
		if (count($candidate->getComputedNodes()) !== count($computedNodes)) {
			return false;
		}
		foreach ($computedNodes as $computed) {
			$path = $computed->getPath();
			$other = $candidate->find($path);
			if (! $other instanceof ComputedNode || ! $other->sameBinding($computed)) {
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

	private function hasProjectedProperties(object $candidate, RepresentationSchema $expected, PropertySnapshot $reader): bool
	{
		// Manual adoption or application-added properties may diverge from the schema.
		$properties = $reader->read($candidate);
		$paths = [];
		foreach ($expected->getNodes() as $path => $node) {
			if ($node instanceof ValueNodeInterface || ($node instanceof RelationNode && $node->isVisible())) {
				$paths[$path] = true;
			}
		}

		return count($properties) === count($paths) && array_diff_key($properties, $paths) === [];
	}

	/** @return list<string> */
	private function sortedPropertyKeys(object $dto, PropertySnapshot $reader): array
	{
		$keys = array_keys($reader->read($dto));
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
	private function extractProjectedPairs(mixed $value, RepresentationTracker $representations): array
	{
		if (! is_array($value)) {
			return [];
		}

		$out = [];
		foreach ($value as $item) {
			if ($item instanceof Record) {
				$out[] = [$item, $item];
			} elseif (is_object($item)) {
				$r = $representations->getRecord($item);
				if ($r !== null) {
					$out[] = [$item, $r];
				}
			}
		}

		return $out;
	}

	/** @return list<Record> */
	private function extractProjectedRecords(mixed $value, bool $singular, RepresentationTracker $representations): array
	{
		$pairs = $this->extractProjectedPairs($singular ? [$value] : $value, $representations);

		return array_column($pairs, 1);
	}

	private function refresh(object $dto, array $values): void
	{
		$result = map($values, gateway: $this->gateway)
			->unknownKeyPolicy(RejectUnknownKeysPolicy::class)
			->shallow()
			->to($dto);

		if ($result !== $dto) {
			throw new MappingException('Writer did not update the existing instance of ' . $dto::class . '.');
		}
	}
}
