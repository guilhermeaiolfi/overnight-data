<?php

declare(strict_types=1);

namespace ON\Data\ORM;

use Closure;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\RuntimeDefinition;
use ON\Data\Key;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Operation\Action;
use ON\Data\Operation\Execution;
use ON\Data\Operation\WriteBatch;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Persistence\CommandExecutorInterface;
use ON\Data\ORM\Persistence\FlushExecutor;
use ON\Data\ORM\Persistence\FlushObserverInterface;
use ON\Data\ORM\Persistence\FlushPlanTransformerInterface;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlanner;
use ON\Data\ORM\Relation\RelationEditor;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Representation\State\Query\QueryResultHydrator;
use ON\Data\ORM\Representation\State\RepresentationIdentifier;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use ON\Data\ORM\Representation\Sync\ArrayInput;
use ON\Data\ORM\Representation\Sync\RepresentationAdoptionEngine;
use ON\Data\ORM\Representation\Sync\RepresentationAttachmentMode;
use ON\Data\ORM\Representation\Sync\RepresentationIntentLifecycle;
use ON\Data\ORM\Representation\Sync\RepresentationReader;
use ON\Data\ORM\Representation\Sync\RepresentationSyncer;
use ON\Data\ORM\Representation\Sync\StagedSync;
use ON\Data\ORM\Representation\Sync\SyncResult;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Result\WritableResultHandler;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\SimpleServiceResolver;
use UnitEnum;

final class Session implements WritableResultHandler
{
	/** @var array<string, UnitEnum> */
	private array $permissions = [];
	private readonly Execution $execution;
	private SessionContext $context;
	private FlushExecutor $flusher;
	private RepresentationSyncer $syncer;
	private RepresentationAdoptionEngine $adoptionEngine;
	private QueryResultHydrator $hydrator;

	/** @param (Closure(CollectionInterface, ?ScopeContext): SelectQuery)|null $queryFactory */
	public function __construct(
		CommandExecutorInterface $executor,
		?FlushExecutor $flusher = null,
		?RepresentationSyncer $syncer = null,
		?SessionContext $context = null,
		?FlushObserverInterface $observer = null,
		private readonly ?ConversionGateway $gateway = null,
		?Execution $execution = null,
		private readonly ?Closure $queryFactory = null,
		private readonly ?ScopeContext $scopes = null,
	) {
		$this->execution = $execution ?? new Execution(new SimpleServiceResolver());
		$this->context = $context ?? new SessionContext();
		$this->hydrator = new QueryResultHydrator(
			$this->context,
			static fn (): RepresentationReader => new RepresentationReader($gateway),
		);
		$this->adoptionEngine = new RepresentationAdoptionEngine($gateway);
		$this->syncer = $syncer ?? new RepresentationSyncer(gateway: $gateway);
		$this->flusher = $flusher === null
			? new FlushExecutor($executor, $this->syncer, observer: $observer)
			: ($observer === null ? $flusher : $flusher->withObserver($observer));
	}

	public function prepare(SelectQuery $query): RepresentationSchema
	{
		return $this->hydrator->prepare($query);
	}

	public function track(
		SelectQuery $query,
		RepresentationSchema $schema,
		array $rawRows,
		array $objects,
	): void {
		$this->context->assertNoPendingFlush('track query results');
		$this->hydrator->track($query, $schema, $rawRows, $objects);
	}

	public function getRecords(): RecordStateStore
	{
		return $this->context->getRecords();
	}

	public function getRepresentations(): RepresentationStateStore
	{
		return $this->context->getRepresentations();
	}

	/**
	 * Internal extension point for ORM query result tracking.
	 */
	public function getContext(): SessionContext
	{
		return $this->context;
	}

	public function getRelations(): RelationStateStore
	{
		return $this->context->getRelations();
	}

	public function clear(): void
	{
		$this->context->clear();
		$this->permissions = [];
	}

	/**
	 * Store a ready {@see RepresentationState}. Build/walk is {@see RepresentationAdoptionEngine::attach()}.
	 */
	public function adopt(
		object $representation,
		RepresentationState $state,
		RepresentationAttachmentMode $mode = RepresentationAttachmentMode::Add,
	): RepresentationState {
		return $this->context->attachRepresentation($representation, $state, $mode);
	}

	/** @param object|array<array-key, mixed> $representation */
	public function update(
		object|array $representation,
		RepresentationSchema|CollectionInterface|null $schema = null,
	): IntentBuilder {
		return $this->stage($representation, $schema, RepresentationIntentLifecycle::Update);
	}

	/** @param object|array<array-key, mixed> $representation */
	public function create(
		object|array $representation,
		RepresentationSchema|CollectionInterface|null $schema = null,
	): IntentBuilder {
		return $this->stage($representation, $schema, RepresentationIntentLifecycle::Create);
	}

	/** @param object|array<array-key, mixed> $representation */
	private function stage(
		object|array $representation,
		RepresentationSchema|CollectionInterface|null $schema,
		RepresentationIntentLifecycle $lifecycle,
	): IntentBuilder {
		$this->context->assertNoPendingFlush($lifecycle === RepresentationIntentLifecycle::Create ? 'stage create intent' : 'stage update intent');
		$intents = $this->context->getIntents();
		if (is_array($representation)) {
			if ($schema === null) {
				throw new SyncException('Array input requires a collection or representation schema.');
			}
			[$representation, $schema] = ArrayInput::prepare($representation, $schema);
			$intents->retain($representation);
		} elseif ($schema instanceof CollectionInterface) {
			throw new SyncException('Use a representation schema for an object input.');
		}
		$schema?->assertWritable();
		$intent = $intents->ensure($representation, $lifecycle);
		if ($schema instanceof RepresentationSchema) {
			$intent->setSchema($schema);
		}

		return new IntentBuilder($representation, $intent);
	}

	public function schemaOf(object $representation): RepresentationSchema
	{
		$state = $this->getRepresentations()->get($representation);
		if (! $state instanceof RepresentationState) {
			throw new SyncException('Cannot read schema because the representation is not tracked.');
		}

		return $state->getSchema();
	}

	public function relation(object $owner, string $relation): RelationEditor
	{
		$this->context->assertNoPendingFlush('edit relation');
		if ($owner instanceof IntentBuilder) {
			$owner = $this->context->resolveIntentBuilder($owner);
		}
		if (! $owner instanceof RecordState && $this->context->getIntents()->has($owner)) {
			return $this->context->atomic(function () use ($owner, $relation): RelationEditor {
				$state = $this->adoptionEngine->attachDirect($owner, null, $this->context);

				return $this->createRelationEditor($state->getOwnerRecord($relation), $relation);
			});
		}

		if ($owner instanceof RecordState) {
			if ($this->getRecords()->getByStateHash($owner->getStateHash()) !== $owner) {
				throw new StateException('Cannot edit relation because the owner RecordState is not managed by the session.');
			}
			$ownerRecord = $owner;
		} else {
			$ownerState = $this->getRepresentations()->get($owner);
			if (! $ownerState instanceof RepresentationState) {
				throw new SyncException('Cannot edit relation because the owner representation is not tracked.');
			}

			$ownerRecord = $ownerState->getOwnerRecord($relation);
		}

		return $this->createRelationEditor($ownerRecord, $relation);
	}

	private function createRelationEditor(RecordState $ownerRecord, string $relation): RelationEditor
	{
		if ($ownerRecord->isRemoved()) {
			throw new StateException(sprintf(
				"Cannot edit relation '%s' because owner record in collection '%s' is marked for removal.",
				$relation,
				$ownerRecord->getCollection()->getName(),
			));
		}

		$ownerCollection = $ownerRecord->getCollection();
		if (! $ownerCollection->hasRelation($relation)) {
			throw new StateException(sprintf(
				"Collection '%s' has no relation '%s'.",
				$ownerCollection->getName(),
				$relation,
			));
		}

		$definition = $ownerCollection->getRelation($relation);
		$planner = RelationPersistencePlanner::resolvePlanner($definition);

		return new RelationEditor(
			$this->context,
			$ownerRecord,
			$definition,
			$planner,
			function (object $target): void {
				$this->adoptionEngine->attachDirect($target, null, $this->context);
			},
		);
	}

	/**
	 * @param Key|array<array-key, mixed>|int|string $key
	 */
	public function identify(
		CollectionInterface $collection,
		Key|array|int|string $key,
		?object $representation = null,
		?RepresentationSchema $schema = null,
	): object {
		$this->context->assertNoPendingFlush('identify record');
		RuntimeDefinition::assertBuilt($collection, 'Session::identify()');
		$schema?->assertWritable();
		$key = $collection->getKey($key);
		$keyOnly = $representation === null && $schema === null;
		$representation ??= RepresentationSchema::representationForKey($key);
		$schema ??= RepresentationSchema::forPrimaryKey($collection);

		$existingState = $this->getRepresentations()->get($representation);
		if ($existingState instanceof RepresentationState) {
			$record = $existingState->getSingleRecord();
			if (! $record instanceof RecordState || ! $record->hasKey() || ! $record->getKey()?->equals($key)) {
				throw new StateException('Cannot identify representation because it is already tracked for a different record.');
			}

			return $representation;
		}

		if ($keyOnly) {
			$record = $this->getRecords()->bindClean($key, $key->getValues(), sprintf(
				"Cannot identify representation because key '%s' is already tracked as removed.",
				$key->getDebugString(),
			));
			$this->adopt($representation, RepresentationState::fromRecords($schema, ['' => $record]));
		} else {
			(new RepresentationIdentifier())->attach($representation, $schema, $key, $this->context, new RepresentationReader($this->gateway));
		}

		return $representation;
	}

	public function removeRecord(RecordState $record): void
	{
		$this->remove($record);
	}

	public function remove(object $target): void
	{
		$this->context->assertNoPendingFlush('remove record');
		if ($target instanceof RecordState) {
			$this->getRecords()->add($target);
			$target->markRemoved();

			return;
		}

		$state = $this->getRepresentations()->get($target);
		if (! $state instanceof RepresentationState) {
			throw new SyncException('Cannot remove an untracked representation object.');
		}

		$state->requireSingleRecord()->markRemoved();
	}

	public function sync(?object $representation = null, ?RepresentationSchema $schema = null): SyncResult
	{
		$this->context->assertNoPendingFlush('sync session');
		if ($representation !== null) {
			$this->applyIntent($representation, $schema);

			return $this->syncer->sync($this->context, $representation);
		}

		$this->applyPendingIntents();

		return $this->syncer->sync($this->context);
	}

	public function getObserver(): ?FlushObserverInterface
	{
		return $this->flusher->getObserver();
	}

	/**
	 * @param (Closure(FlushResult): void)|null $beforeCommit
	 * @param (Closure(FlushResult): void)|null $afterCommit
	 */
	public function flush(
		?string $label = null,
		?FlushPlanTransformerInterface $transformer = null,
		?Closure $beforeCommit = null,
		?Closure $afterCommit = null,
	): FlushResult {
		$this->flusher->assertCanFlush($this->context);
		$this->applyPendingIntents();
		$sync = $this->syncer->plan($this->context);
		$batch = new WriteBatch($this, $this->execution, $this->scopes ?? ScopeContext::empty(), $this->queryFactory, $this->permissions, $transformer);
		$validateAndBeforeCommit = $this->execution->validator === null && $beforeCommit === null
			? null
			: function (FlushResult $result) use ($beforeCommit): void {
				$this->execution->validator?->validateFlushResult($result);
				$beforeCommit?->__invoke($result);
			};
		$finalizeAfterCommit = function (FlushResult $result) use ($afterCommit, $batch): void {
			$this->permissions = [];
			$batch->afterCommit($result);
			$afterCommit?->__invoke($result);
		};

		return $batch->run(
			$sync,
			fn (StagedSync $staged, ?Closure $onBeforeCommit = null): FlushResult => $this->flusher->flushStaged(
				$this->context,
				$staged,
				$label,
				$batch,
				$onBeforeCommit,
				$validateAndBeforeCommit,
				$finalizeAfterCommit,
			),
			$this->applyPendingIntents(...),
		);
	}

	/** @param Key|array<string, mixed>|int|string|null $key */
	public function perform(CollectionInterface $collection, UnitEnum $permission, Key|array|int|string|null $key = null): void
	{
		$this->context->assertNoPendingFlush('stage permission');
		$action = $this->execution->behaviors->operationFor($collection, $permission);
		if (! in_array($action, [Action::Create, Action::Update, Action::Delete], true)) {
			throw AccessDeniedException::forUser($this->execution->user);
		}
		if (($action === Action::Create) !== ($key === null)) {
			throw new InvalidArgumentException("Invalid key for permission '$permission->name'.");
		}
		if ($key === null) {
			$record = RecordState::new($collection);
			$this->getRecords()->add($record);
		} else {
			$identity = $collection->getKey($key);
			$record = $this->getRecords()->bindClean($identity, $identity->getValues());
			if ($action === Action::Delete) {
				$this->removeRecord($record);
			}
		}
		$this->permissions[$record->getStateHash()] = $permission;
	}

	private function applyPendingIntents(): void
	{
		$this->adoptionEngine->attachPending($this->context);
	}

	private function applyIntent(object $representation, ?RepresentationSchema $schema): void
	{
		if ($schema === null && $this->getRepresentations()->has($representation) && ! $this->context->getIntents()->has($representation)) {
			return;
		}

		$this->adoptionEngine->attach($representation, $schema, $this->context);
	}
}
