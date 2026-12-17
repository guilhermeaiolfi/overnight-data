<?php

declare(strict_types=1);

namespace ON\Data\Repository;

use InvalidArgumentException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Relation\MembershipCollectionsInterface;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\Persistence\BaselineRequiredPlannerInterface;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlanner;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Session;
use ON\Data\Policy\PolicyGate;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use stdClass;

/**
 * Stages root and create-only nested records onto a {@see Session}, tracking child->parent
 * {@see RecordState} hashes (for post-commit hooks) and dotted validation error paths.
 *
 * Nested input declares new records. Existing identities are never inferred from input fields.
 */
final class WriteGraph
{
	/** @var list<array{child: object, parent: object}> */
	private array $parentEdges = [];

	/** @var list<array{representation: object, path: string}> */
	private array $nodePaths = [];

	public function __construct(
		private readonly Session $session,
		private readonly PolicyGate $authorization,
		private readonly bool $authorize = true,
		private readonly ?DataRuntime $baselineRuntime = null,
	) {
	}

	/**
	 * Collect all collections participating in a root + nested write (including junction/membership collections).
	 *
	 * @param array<string, mixed> $data
	 * @return list<CollectionInterface>
	 */
	public static function touchedCollections(CollectionInterface $root, array $data): array
	{
		$touched = [$root];
		$seen = [spl_object_id($root) => true];
		self::collectTouchedCollections($root, $data, $touched, $seen);

		return $touched;
	}

	/**
	 * Return a relation's target collection together with any membership/junction collections.
	 *
	 * @return list<CollectionInterface>
	 */
	public static function collectionsForRelation(RelationInterface $relation): array
	{
		$collections = [$relation->getCollection()];
		if ($relation instanceof MembershipCollectionsInterface) {
			foreach ($relation->getMembershipCollections() as $membership) {
				$collections[] = $membership;
			}
		}

		return $collections;
	}

	public function stage(
		OperationContext $context,
		?OperationContext $parent = null,
		string $pathPrefix = '',
	): object {
		$collection = $context->collection;
		[$values, $relations] = $this->splitData($collection, $context->data);

		$row = (object) $values;
		$schema = $this->schemaForFields($collection, array_keys($values));
		$ownerRecord = null;
		if ($context->operation === Action::Create) {
			$this->session->create($row, $schema);
		} else {
			$this->session->update($row, $schema)->identity($context->key);
			if ($relations !== []) {
				$this->session->sync($row);
				$ownerRecord = $this->session->getRepresentations()->get($row)?->getSingleRecord();
			}
		}

		if ($pathPrefix !== '') {
			$this->nodePaths[] = ['representation' => $row, 'path' => $pathPrefix];
		}

		$this->stageRelations($row, $ownerRecord, $collection, $relations, $context, $parent, $pathPrefix);

		return $row;
	}

	/**
	 * Apply scalar updates and create-only nested relations onto an existing writable representation.
	 *
	 * Relations whose persistence planner requires an existing-owner baseline must either already
	 * carry an authoritative baseline on the session or have an unrestricted `$baselineRuntime`
	 * configured on this {@see WriteGraph}.
	 */
	public function stageIntoExisting(
		object $rootRep,
		RecordState $rootRecord,
		OperationContext $context,
		?OperationContext $authorizedParent = null,
	): void {
		$collection = $context->collection;
		[$values, $relations] = $this->splitData($collection, $context->data);

		foreach ($values as $fieldName => $value) {
			$rootRep->{$fieldName} = $value;
		}

		$this->stageRelations($rootRep, $rootRecord, $collection, $relations, $context, $authorizedParent, '');
	}

	/** Populate child => parent RecordState hashes on the root OperationContext after Session::sync(). */
	public function populateRecordParents(OperationContext $rootContext): void
	{
		$representations = $this->session->getRepresentations();
		foreach ($this->parentEdges as $edge) {
			$childHash = $representations->get($edge['child'])?->getSingleRecord()?->getStateHash();
			$parentHash = $representations->get($edge['parent'])?->getSingleRecord()?->getStateHash();
			if ($childHash !== null && $parentHash !== null && $childHash !== $parentHash) {
				$rootContext->recordParents[$childHash] ??= $parentHash;
			}
		}
	}

	/**
	 * @return array<string, string> RecordState hash => dotted validation error path prefix
	 */
	public function pathsByHash(): array
	{
		$representations = $this->session->getRepresentations();
		$result = [];
		foreach ($this->nodePaths as $entry) {
			$hash = $representations->get($entry['representation'])?->getSingleRecord()?->getStateHash();
			if ($hash !== null) {
				$result[$hash] = $entry['path'];
			}
		}

		return $result;
	}

	/**
	 * @param array<string, mixed> $data
	 * @param list<CollectionInterface> $touched
	 * @param array<int, true> $seen
	 */
	private static function collectTouchedCollections(
		CollectionInterface $owner,
		array $data,
		array &$touched,
		array &$seen,
	): void {
		foreach ($data as $name => $value) {
			if (! is_string($name) || ! $owner->hasRelation($name)) {
				continue;
			}

			$relation = $owner->getRelation($name);
			foreach (self::collectionsForRelation($relation) as $collection) {
				$id = spl_object_id($collection);
				if (! isset($seen[$id])) {
					$seen[$id] = true;
					$touched[] = $collection;
				}
			}

			if (! is_array($value)) {
				continue;
			}

			$target = $relation->getCollection();
			$items = $relation->getCardinality()->isMany() && array_is_list($value) ? $value : [$value];
			foreach ($items as $item) {
				if (is_array($item)) {
					self::collectTouchedCollections($target, $item, $touched, $seen);
				}
			}
		}
	}

	/**
	 * @param list<string> $fieldNames
	 */
	private function schemaForFields(CollectionInterface $collection, array $fieldNames): RepresentationSchema
	{
		$schema = new RepresentationSchema($collection);
		$names = array_values(array_unique(array_filter(
			[...$collection->getPrimaryKey(), ...$fieldNames],
			static fn (string $name): bool => $collection->hasField($name),
		)));
		foreach ($names as $name) {
			$schema->addField(new RepresentationFieldSchema($name, $collection, $name));
		}

		return $schema;
	}

	/**
	 * @param array<string, mixed> $data
	 * @return array{0: array<string, mixed>, 1: array<string, array<mixed>>}
	 */
	private function splitData(CollectionInterface $collection, array $data): array
	{
		$values = [];
		$relations = [];
		foreach ($data as $name => $value) {
			if ($collection->hasField($name)) {
				$values[$name] = $value;
			} elseif ($collection->hasRelation($name) && is_array($value)) {
				$relations[$name] = $value;
			} else {
				throw new InvalidArgumentException("Invalid field or relation '$name'.");
			}
		}

		return [$values, $relations];
	}

	/**
	 * @param array<string, array<mixed>> $relations
	 */
	private function stageRelations(
		object $ownerRep,
		?RecordState $ownerRecord,
		CollectionInterface $collection,
		array $relations,
		OperationContext $context,
		?OperationContext $authorizedParent,
		string $pathPrefix,
	): void {
		foreach ($relations as $name => $value) {
			$relation = $collection->getRelation($name);
			$many = $relation->getCardinality()->isMany();
			if ($many && ! array_is_list($value)) {
				throw new InvalidArgumentException("Expected a list for relation '$name'.");
			}

			$children = [];
			foreach ($many ? $value : [$value] as $index => $input) {
				if (! is_array($input)) {
					throw new InvalidArgumentException("Expected a record for relation '$name'.");
				}
				$child = new OperationContext(
					$relation->getCollection(),
					Action::Create,
					$context->user,
					data: $input,
					parent: $authorizedParent ?? $context,
					relation: $name,
				);
				if ($this->authorize) {
					$this->authorization->authorize($child);
				}

				$segment = $many ? "{$name}.{$index}" : $name;
				$childPath = $pathPrefix === '' ? $segment : "{$pathPrefix}.{$segment}";
				$children[] = [$child, $childPath];
			}

			if ($ownerRecord !== null && ! $ownerRecord->isNew()) {
				$planner = RelationPersistencePlanner::resolvePlanner($relation);
				if (
					$planner instanceof BaselineRequiredPlannerInterface
					&& $planner->requiresBaselineForExistingOwner($relation)
				) {
					$state = $this->prepareAuthoritativeBaseline($ownerRecord, $relation);
					$planner->assertBaselineAllowsCreate($relation, $state);
				}
			}

			$editor = $this->session->relation($ownerRep, $name);
			foreach ($children as [$child, $childPath]) {
				$target = $this->stage($child, pathPrefix: $childPath);
				$this->parentEdges[] = ['child' => $target, 'parent' => $ownerRep];
				if ($many) {
					$editor->attach($target);
				} else {
					$editor->set($target);
				}
			}
		}
	}

	private function prepareAuthoritativeBaseline(
		RecordState $ownerRecord,
		RelationInterface $relation,
	): ?RelationStateInterface {
		$existingState = $this->session->getRelations()->get($ownerRecord, $relation->getName());
		if ($existingState instanceof ToOneRelationState) {
			if (
				$existingState->getBaselineTarget() !== null
				|| $existingState->getTarget() !== null
				|| $existingState->isBaselineKnown()
			) {
				return $existingState;
			}
		} elseif ($existingState instanceof ToManyRelationState && $existingState->isFullyLoaded()) {
			return $existingState;
		}

		if ($this->baselineRuntime === null || ! $ownerRecord->hasKey()) {
			return $existingState;
		}

		// A normal writable read merges the baseline and its load knowledge into
		// this session. A missing owner or a filtered relation cannot prove absence.
		$owner = $ownerRecord->getCollection();
		$query = $this->baselineRuntime->query($owner);
		$query->select(...array_map($query->field(...), $owner->getPrimaryKey()));
		$query->relation($relation->getName())->select(...$relation->getCollection()->getPrimaryKey());
		$query->to(stdClass::class)->writable($this->session)->fetchOne($ownerRecord->getKey());

		return $this->session->getRelations()->get($ownerRecord, $relation->getName());
	}
}
