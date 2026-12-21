<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;

/** Binds inbound objects and staged write intents before synchronization. */
final class RepresentationAdoptionEngine
{
	public function __construct(private readonly ?ConversionGateway $gateway = null)
	{
	}

	public function attach(
		object $representation,
		?RepresentationSchema $schema,
		SessionContext $session,
	): RepresentationState {
		$schema = $this->resolveSchema($representation, $schema, $session);

		return $session->atomic(fn (): RepresentationState => $this->attachRoot(
			$representation,
			$schema,
			$session,
			new RepresentationReader($this->gateway),
		));
	}

	public function attachPending(SessionContext $session): void
	{
		$intents = $session->getIntents();
		$pending = [];
		foreach ($intents->getAll() as $representation => $intent) {
			$pending[] = $representation;
		}
		if ($pending === []) {
			return;
		}

		$session->atomic(function () use ($session, $intents, $pending): void {
			$reader = new RepresentationReader($this->gateway);
			$representations = $session->getRepresentations();
			while ($pending !== []) {
				$before = count($pending);
				foreach ($pending as $index => $representation) {
					$intent = $intents->get($representation);
					if ($intent !== null) {
						if ($intent->getSchema() === null && ! $representations->has($representation)) {
							continue;
						}
						$this->attachDirect($representation, null, $session, $reader);
					}
					unset($pending[$index]);
				}
				if (count($pending) === $before) {
					throw new SyncException('Cannot apply pending write intents without a root RepresentationSchema. Supply a schema on update/create or stage an owning graph.');
				}
			}
		});
	}

	/** @internal Call within a session checkpoint. */
	public function attachDirect(
		object $representation,
		?RepresentationSchema $schema,
		SessionContext $session,
		?RepresentationReader $reader = null,
	): RepresentationState {
		$schema = $this->resolveSchema($representation, $schema, $session);

		return $this->attachRoot($representation, $schema, $session, $reader ?? new RepresentationReader($this->gateway));
	}

	private function resolveSchema(
		object $representation,
		?RepresentationSchema $schema,
		SessionContext $session,
	): RepresentationSchema {
		$schema ??= $session->getIntents()->get($representation)?->getSchema()
			?? $session->getRepresentations()->get($representation)?->getSchema()
			?? throw new SyncException('Cannot synchronize an untracked representation object without a root RepresentationSchema.');
		$schema->assertWritable();

		return $schema;
	}

	private function attachRoot(
		object $representation,
		RepresentationSchema $schema,
		SessionContext $session,
		RepresentationReader $reader,
	): RepresentationState {
		$intent = $session->getIntents()->get($representation);
		$visited = [];

		return $this->attachObject(
			$representation,
			$schema,
			$intent,
			$intent?->getLifecycle() ?? RepresentationIntentLifecycle::Create,
			$session,
			$reader,
			$visited,
		);
	}

	/** @param array<int, true> $visited */
	private function attachObject(
		object $representation,
		RepresentationSchema $schema,
		?RepresentationIntent $intent,
		RepresentationIntentLifecycle $relatedPolicy,
		SessionContext $session,
		RepresentationReader $reader,
		array &$visited,
	): RepresentationState {
		$id = spl_object_id($representation);
		$tracked = $session->getRepresentations()->get($representation);
		if (isset($visited[$id])) {
			return $tracked ?? throw new StateException('Visited representation is missing tracked state.');
		}
		$visited[$id] = true;

		$replace = $intent !== null && ($intent->getFlatOps() !== [] || $intent->getSchema() !== null);
		if ($tracked === null || $replace) {
			$state = $this->bindSources($representation, $reader, $schema, $intent, $relatedPolicy, $session, $intent === null && count($visited) === 1);
			$session->attachRepresentation($representation, $state, $replace ? RepresentationAttachmentMode::Replace : RepresentationAttachmentMode::Add);
		} else {
			$state = $tracked;
		}

		$schema = $state->getSchema();
		$this->assertRelationOwners($schema);
		if ($tracked === null || $replace) {
			$ownerRecord = $state->requireRootRecord();
			foreach ($schema->getRelations() as $relation) {
				foreach ($reader->readRelatedObjects($representation, $relation, $this->relationError(...)) as $child) {
					$childIntent = $session->getIntents()->get($child);
					$childState = $this->attachObject(
						$child,
						$childIntent?->getSchema() ?? $relation->getRelatedSchema(),
						$childIntent,
						RepresentationIntentLifecycle::Create,
						$session,
						$reader,
						$visited,
					);
					$childRecord = $childState->requireRootRecord();
					if ($ownerRecord->isNew() || $childRecord->isNew()) {
						if ($relation->isMany()) {
							$session->getRelations()->getOrCreateMany(
								$ownerRecord,
								$relation->getRelationName(),
							)->add($childRecord);
						} else {
							$session->getRelations()->getOrCreateOne(
								$ownerRecord,
								$relation->getRelationName(),
							)->set($childRecord, nestedCreate: $childRecord->isNew());
						}
					}
				}
			}
		}

		if ($intent !== null) {
			$state->markIntentAdmitted($intent);
			$session->getIntents()->remove($representation);
		}

		return $state;
	}

	private function bindSources(
		object $representation,
		RepresentationReader $reader,
		RepresentationSchema $schema,
		?RepresentationIntent $intent,
		RepresentationIntentLifecycle $relatedPolicy,
		SessionContext $session,
		bool $implicitRoot,
	): RepresentationState {
		$sources = $schema->getSources();
		if ($sources === [] && $schema->getRelations() === []) {
			throw new StateException(
				'Cannot synchronize untracked root representation because untracked root sync needs a schema targeting one collection.',
			);
		}
		$this->assertRelationOwners($schema);

		$ops = [];
		foreach ($intent?->getFlatOps() ?? [] as $op) {
			$ops[$op->getPath()] = $op;
		}

		$rootPolicy = $intent?->getLifecycle() ?? RepresentationIntentLifecycle::Create;
		$records = $session->getRecords();
		$bound = [];
		$flatCreates = [];
		if ($sources === []) {
			$owner = $schema->getCollection();
			$identity = $intent?->getIdentity();
			if ($rootPolicy === RepresentationIntentLifecycle::Update && $identity !== null) {
				$key = $owner->getKey($identity);
				$bound[''] = $records->bindClean($key, $key->getValues());
			} else {
				$bound[''] = RecordState::new($owner);
			}
		}

		$paths = [];
		foreach ($schema->getFields() as $field) {
			$paths[] = $field->getPath();
		}
		$valuesByPath = $paths === [] ? [] : $reader->readFields($representation, $paths);

		foreach ($sources as $source) {
			$this->assertSourceFieldCollections($source);
			$path = $source->getPathKey();
			$op = $ops[$path] ?? null;
			$policy = $op?->getLifecycle() ?? ($source->isRoot() ? $rootPolicy : $relatedPolicy);
			$identity = $op?->getKey() ?? ($source->isRoot() ? $intent?->getIdentity() : null);
			$key = $identity === null ? null : $source->getCollection()->getKey($identity);
			$values = RepresentationSourceReader::agreedValues($source, $valuesByPath);
			$bound[$path] = $this->bindSource($source, $policy, $valuesByPath, $values, $key, $records, $implicitRoot && $source->isRoot());
			if (! $source->isRoot() && $op?->isCreate() === true) {
				$flatCreates[] = $source;
			}
		}

		if (isset($bound[''])) {
			foreach ($flatCreates as $source) {
				$this->registerRelationAdd($bound[''], $source, $bound[$source->getPathKey()], $session->getRelations());
			}
		}

		return RepresentationState::fromRecords($schema, $bound);
	}

	/**
	 * @param array<string, mixed> $valuesByPath
	 * @param array<string, mixed> $values
	 */
	private function bindSource(
		RepresentationSource $source,
		RepresentationIntentLifecycle $policy,
		array $valuesByPath,
		array $values,
		?Key $identity,
		RecordStateStore $records,
		bool $allowTracked,
	): RecordState {
		$collection = $source->getCollection();
		foreach ($collection->getPrimaryKey() as $field) {
			if (! isset($values[$field])) {
				unset($values[$field]);
			}
		}

		if ($policy === RepresentationIntentLifecycle::Create) {
			try {
				$key = RepresentationSourceReader::resolveKey($source, $valuesByPath, $identity);
			} catch (StateException) {
				// A generated key may be absent on a new record.
				$key = null;
			}
			if ($key !== null) {
				$existing = $records->getActive($key, sprintf(
					"Cannot adopt representation for collection '%s' because key '%s' is already tracked as removed.",
					$collection->getName(),
					$key->getDebugString(),
				));
				if ($existing !== null && $allowTracked) {
					return $existing;
				}
				if ($existing !== null) {
					throw new StateException("Cannot create an already tracked record in '{$collection->getName()}'. Use an explicit update.");
				}
			}

			$record = RecordState::new($collection, $values);
			$records->add($record);

			return $record;
		}

		$key = RepresentationSourceReader::resolveKey($source, $valuesByPath, $identity)
			?? throw new StateException(sprintf(
				"Cannot adopt update representation for collection '%s' because its primary key cannot be read through the schema or intent identity.",
				$collection->getName(),
			));

		return $records->bindExisting($key, $values, sprintf(
			"Cannot bind projection source '%s' because key '%s' is already tracked as removed.",
			$source->isRoot() ? '[root]' : $source->getPathKey(),
			$key->getDebugString(),
		));
	}

	private function assertRelationOwners(RepresentationSchema $schema): void
	{
		foreach ($schema->getRelations() as $relation) {
			$this->assertCollection($relation->getPath(), $relation->getOwnerCollectionName(), $schema->getCollectionName());
		}
	}

	private function assertSourceFieldCollections(RepresentationSource $source): void
	{
		foreach ($source->getFields() as $field) {
			$this->assertCollection($field->getPath(), $field->getCollectionName(), $source->getCollection()->getName());
		}
	}

	private function assertCollection(string $path, string $collection, string $expected): void
	{
		if ($collection !== $expected) {
			throw new StateException(sprintf(
				"Cannot synchronize untracked root representation because untracked root sync needs a schema targeting one collection; path '%s' targets collection '%s' after '%s'.",
				$path,
				$collection,
				$expected,
			));
		}
	}

	private function registerRelationAdd(
		RecordState $owner,
		RepresentationSource $source,
		RecordState $relatedRecord,
		RelationStateStore $relations,
	): void {
		$path = $source->getPath();
		if ($path === [] || count($path) !== 1) {
			throw new StateException(sprintf(
				"Flat create only supports a single relation path segment; got '%s'.",
				$source->getPathKey(),
			));
		}

		$relationName = $path[0];
		$ownerCollection = $owner->getCollection();
		if (! $ownerCollection->hasRelation($relationName)) {
			throw new StateException(sprintf(
				"Cannot register flat create for '%s' because collection '%s' has no relation '%s'.",
				$source->getPathKey(),
				$ownerCollection->getName(),
				$relationName,
			));
		}

		$definition = $ownerCollection->getRelation($relationName);
		$state = $relations->getOrCreate(
			$owner,
			$relationName,
			$definition->getCardinality(),
		);

		if ($state instanceof ToManyRelationState) {
			$state->add($relatedRecord);

			return;
		}

		$state->set($relatedRecord, nestedCreate: true);
	}

	/**
	 * @param non-empty-string $message
	 */
	private function relationError(string $message): StateException
	{
		return new StateException(rtrim($message, '.') . ' during graph adoption.');
	}
}
