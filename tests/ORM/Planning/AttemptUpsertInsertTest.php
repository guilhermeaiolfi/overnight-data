<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Planning;

use DateTimeImmutable;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Execution\FlushExecutor;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Execution\RecordPublication;
use ON\Data\ORM\Execution\StorageValues;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use ON\Data\ORM\Relation\Planning\HasManyPlanner;
use ON\Data\ORM\Relation\Planning\HasOnePlanner;
use ON\Data\ORM\Relation\Planning\ManyToManyPlanner;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\ORM\Relation\Planning\RelationPlannerInterface;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class AttemptUpsertInsertTest extends TestCase
{
	public function testUpsertInsertCommandSelectsCreatedMergedUpdatedNoOpAndSkipsFrozen(): void
	{
		$pivot = $this->pivotCollection();
		$store = new RecordStore();
		$managed = $store->ingest($pivot, ['owner' => 10, 'target' => 20, 'note' => 'initial']);
		$attempt = new Attempt(new DateTimeImmutable(), $store);

		// 1. New create
		$created = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2], agreements: [['owner', 1]], ignoreIfExists: true);
		self::assertInstanceOf(Command::class, $created);
		self::assertSame(ChangeOperation::Create, $created->kind);
		self::assertTrue($created->ignoresIfExists());
		self::assertSame([['owner', 1]], $created->agreements());
		self::assertCount(1, $attempt->commands());

		// 2. Merged pending create (even if primaryCommandFor points to another unfrozen command)
		$extraUpdate = Command::fromChangeSet(ChangeSet::update($created->record())->set(['note' => 'later']));
		$attempt->addCommand($extraUpdate);
		$merged = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2, 'note' => 'merged'], agreements: [['target', 2]]);
		self::assertSame($created, $merged);
		self::assertSame(['owner' => 1, 'target' => 2, 'note' => 'merged'], $created->values->all());
		self::assertSame([['owner', 1], ['target', 2]], $created->agreements());
		self::assertCount(2, $attempt->commands());

		// 3. Managed record no-op returns null even if an unfrozen command exists for that record
		$unrelated = Command::fromChangeSet(ChangeSet::update($managed)->set(['note' => 'unrelated']));
		$attempt->addCommand($unrelated);
		self::assertNull($attempt->upsertInsertCommand($pivot, ['owner' => 10, 'target' => 20]));
		self::assertSame($managed, $attempt->upsertInsert($pivot, ['owner' => 10, 'target' => 20]));
		self::assertCount(3, $attempt->commands());

		// 4. Managed record with extra payload creates and returns a new mutable Update
		$updated = $attempt->upsertInsertCommand($pivot, ['owner' => 10, 'target' => 20, 'note' => 'changed'], agreements: [['owner', 10]]);
		self::assertInstanceOf(Command::class, $updated);
		self::assertNotSame($unrelated, $updated);
		self::assertSame(ChangeOperation::Update, $updated->kind);
		self::assertSame($managed, $updated->record());
		self::assertSame(['note' => 'changed'], $updated->values->all());
		self::assertSame([['owner', 10]], $updated->agreements());
		self::assertCount(4, $attempt->commands());

		// 5. Frozen pending create (not yet applied as provisional outcome) is skipped and a new Create is returned
		$created->freeze();
		$afterFrozen = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2]);
		self::assertInstanceOf(Command::class, $afterFrozen);
		self::assertNotSame($created, $afterFrozen);
		self::assertFalse($afterFrozen->isFrozen());
		self::assertSame(ChangeOperation::Create, $afterFrozen->kind);
		self::assertCount(5, $attempt->commands());

		// 6. Provisional insert (applied frozen Create): no-op returns null, extra payload creates mutable Update
		$attempt->recordOutcome(new Outcome($created, 1));
		self::assertNull($attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2]));
		self::assertSame($created->record(), $attempt->upsertInsert($pivot, ['owner' => 1, 'target' => 2]));

		$provisionalUpdate = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2, 'note' => 'post-insert'], agreements: [['target', 2]]);
		self::assertInstanceOf(Command::class, $provisionalUpdate);
		self::assertFalse($provisionalUpdate->isFrozen());
		self::assertSame(ChangeOperation::Update, $provisionalUpdate->kind);
		self::assertSame($created->record(), $provisionalUpdate->record());
		self::assertSame(['note' => 'post-insert'], $provisionalUpdate->values->all());
		self::assertSame([['target', 2]], $provisionalUpdate->agreements());
	}

	public function testCoalescedConflictDoesNotPartiallyMutatePendingCommand(): void
	{
		$pivot = $this->pivotCollection();
		$attempt = new Attempt(new DateTimeImmutable());
		$cmd = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2, 'note' => 'keep']);
		self::assertInstanceOf(Command::class, $cmd);

		try {
			$attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2, 'extra' => 'must-not-stick', 'note' => 'conflict']);
			self::fail('Expected conflicting coalesced payload to fail.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString("Conflicting value for 'pivot.note'", $exception->getMessage());
		}

		self::assertSame(['owner' => 1, 'target' => 2, 'note' => 'keep'], $cmd->values->all());
		self::assertFalse($cmd->values->has('extra'));
	}

	public function testMatchesManagedPendingAndProvisionalWithoutAddingKeysToUpdates(): void
	{
		$pivot = $this->pivotCollection();
		$store = new RecordStore();
		$managed = $store->ingest($pivot, ['owner' => 1, 'target' => 4]);
		$attempt = new Attempt(new DateTimeImmutable(), $store);

		self::assertSame($managed, $attempt->upsertInsert($pivot, ['owner' => 1, 'target' => 4]));
		self::assertNull($attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 4]));
		self::assertCount(0, $attempt->commands());

		$update = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 4, 'note' => 'updated']);
		self::assertInstanceOf(Command::class, $update);
		self::assertSame(ChangeOperation::Update, $update->kind);
		self::assertSame($managed, $update->record());
		self::assertSame(['note' => 'updated'], $update->values->all());

		$pending = $attempt->upsertInsertCommand($pivot, ['owner' => 2, 'target' => 5]);
		self::assertInstanceOf(Command::class, $pending);
		$coalesced = $attempt->upsertInsertCommand($pivot, ['owner' => 2, 'target' => 5, 'note' => 'merged']);
		self::assertSame($pending, $coalesced);
		self::assertSame(['owner' => 2, 'target' => 5, 'note' => 'merged'], $pending->values->all());
		$pending->freeze();
		$attempt->recordOutcome(new Outcome($pending, 1));
		self::assertNull($attempt->upsertInsertCommand($pivot, ['owner' => 2, 'target' => 5]));
		self::assertSame($pending->record(), $attempt->upsertInsert($pivot, ['owner' => 2, 'target' => 5]));
	}

	public function testCoalescingResolvesReferencesAndPreservesOriginAndConflictChecks(): void
	{
		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$pivot = $definitions->collection('pivot')->primaryKey('owner', 'target');
		$pivot->field('owner', 'int')->column('owner_id');
		$pivot->field('target', 'int');
		$pivot->field('note', 'string')->nullable(true)->column('note_col');
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$pivotCol = $registry->getCollection('pivot');
		$attempt = new Attempt(new DateTimeImmutable());

		$ownerRecord = new Record($ownersCol);
		$attempt->addCommand(Command::fromChangeSet(ChangeSet::create($ownerRecord)->set(['id' => 7])));

		$pending = $attempt->upsertInsertCommand($pivotCol, ['owner' => $ownerRecord->ref('id'), 'target' => 9]);
		self::assertInstanceOf(Command::class, $pending);
		$pending->values->set('note', 'same', Origin::Behavior);

		$coalesced = $attempt->upsertInsertCommand($pivotCol, ['owner' => 7, 'target' => 9, 'note' => 'same']);
		self::assertSame($pending, $coalesced);
		self::assertSame(Origin::User, $pending->values->originOf('note'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage("Conflicting value for 'pivot.note'");
		$attempt->upsertInsertCommand($pivotCol, ['owner' => 7, 'target' => 9, 'note' => 'different']);
	}

	public function testNullPartialAndGeneratedIdentityKeysNeverFalselyCoalesce(): void
	{
		$definitions = new Definitions();
		$parents = $definitions->collection('parents')->primaryKey('id');
		$parents->field('id', 'int')->autoIncrement(true);
		$links = $definitions->collection('links')->primaryKey('id');
		$links->field('id', 'int')->autoIncrement(true);
		$links->field('parent_id', 'int')->nullable(true);
		$links->field('tag_id', 'int')->nullable(true);
		$links->field('note', 'string')->nullable(true);
		$links->unique(['parent_id', 'tag_id']);
		$registry = $definitions->build();

		$parentsCol = $registry->getCollection('parents');
		$linksCol = $registry->getCollection('links');
		$attempt = new Attempt(new DateTimeImmutable());

		// Null primary-key placeholders with distinct unique keys must not coalesce on id=null
		$first = $attempt->upsertInsertCommand($linksCol, ['id' => null, 'parent_id' => 1, 'tag_id' => 10, 'note' => null]);
		$second = $attempt->upsertInsertCommand($linksCol, ['id' => null, 'parent_id' => 1, 'tag_id' => 20, 'note' => null]);
		self::assertNotSame($first, $second);

		// Matching unique key with matching null non-key payload still coalesces
		$merged = $attempt->upsertInsertCommand($linksCol, ['parent_id' => 1, 'tag_id' => 10, 'note' => null]);
		self::assertSame($first, $merged);

		// Nullable unique key components (tag_id=null) must not coalesce
		$nullKeyA = $attempt->upsertInsertCommand($linksCol, ['parent_id' => 1, 'tag_id' => null]);
		$nullKeyB = $attempt->upsertInsertCommand($linksCol, ['parent_id' => 1, 'tag_id' => null]);
		self::assertNotSame($nullKeyA, $nullKeyB);

		// Partial composite unique keys must not coalesce
		$partialA = $attempt->upsertInsertCommand($linksCol, ['parent_id' => 1]);
		$partialB = $attempt->upsertInsertCommand($linksCol, ['parent_id' => 1]);
		self::assertNotSame($partialA, $partialB);

		// Generated identity ValueRefs: same new record coalesces, distinct new records do not
		$parentA = new Record($parentsCol);
		$parentB = new Record($parentsCol);
		$attempt->addCommand(Command::fromChangeSet(ChangeSet::create($parentA)->set(['id' => null])));
		$attempt->addCommand(Command::fromChangeSet(ChangeSet::create($parentB)->set(['id' => null])));

		$refA1 = $attempt->upsertInsertCommand($linksCol, ['parent_id' => $parentA->ref('id'), 'tag_id' => 5]);
		$refA2 = $attempt->upsertInsertCommand($linksCol, ['parent_id' => $parentA->ref('id'), 'tag_id' => 5, 'note' => 'ok']);
		$refB1 = $attempt->upsertInsertCommand($linksCol, ['parent_id' => $parentB->ref('id'), 'tag_id' => 5]);
		self::assertSame($refA1, $refA2);
		self::assertNotSame($refA1, $refB1);
		self::assertSame('ok', $refA1?->values->get('note'));
	}

	public function testManyToManyPlannerAttachesRealizesAndDependenciesToSelectedCommand(): void
	{
		$definitions = new Definitions();
		$people = $definitions->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$people->field('code', 'string');
		$tags = $definitions->collection('tags')->primaryKey('id');
		$tags->field('id', 'int');
		$pivot = $definitions->collection('person_tag')->primaryKey('person_code', 'tag_id');
		$pivot->field('person_code', 'string');
		$pivot->field('tag_id', 'int');
		$pivot->field('note', 'string')->nullable(true);
		$people->relation('tags', M2MRelation::class)->collection('tags')->innerKey('code')->outerKey('id')
			->through('person_tag')->innerKey('person_code')->outerKey('tag_id');
		$registry = $definitions->build();

		$peopleCol = $registry->getCollection('people');
		$tagsCol = $registry->getCollection('tags');
		$pivotCol = $registry->getCollection('person_tag');
		$relation = $peopleCol->getRelation('tags');
		$planner = new ManyToManyPlanner();

		$store = new RecordStore();
		$person = $store->ingest($peopleCol, ['id' => 1, 'code' => 'old']);
		$tag1 = $store->ingest($tagsCol, ['id' => 1]);
		$tag2 = $store->ingest($tagsCol, ['id' => 2]);
		$managedPivot = $store->ingest($pivotCol, ['person_code' => 'old', 'tag_id' => 1, 'note' => 'existing']);

		// 1. Existing managed pivot: no-op must not touch an unrelated unfrozen command; payload creates Update with realizes()
		$attempt = new Attempt(new DateTimeImmutable(), $store);
		$unrelatedPivotCmd = Command::fromChangeSet(ChangeSet::update($managedPivot)->set(['note' => 'unrelated']));
		$attempt->addCommand($unrelatedPivotCmd);
		$planner->plan($relation, RelationMutation::link($person, $tag1), $attempt);
		self::assertCount(1, $attempt->commands());
		self::assertSame([$unrelatedPivotCmd->source], $unrelatedPivotCmd->realizedItems());

		$planner->plan($relation, RelationMutation::link($person, $tag1, ['note' => 'patched']), $attempt);
		self::assertCount(2, $attempt->commands());
		$pivotUpdate = $attempt->commands()[1];
		self::assertSame(ChangeOperation::Update, $pivotUpdate->kind);
		self::assertCount(2, $pivotUpdate->realizedItems());
		self::assertSame(['note' => 'patched'], $pivotUpdate->values->all());

		// 2. Mutable join key update + duplicate link coalesces into the single pending Create and attaches after($ownerUpdate)
		$ownerUpdate = Command::fromChangeSet(ChangeSet::update($person)->set(['code' => 'new']));
		$attempt->addCommand($ownerUpdate);
		$planner->plan($relation, RelationMutation::link($person, $tag2), $attempt);
		$planner->plan($relation, RelationMutation::link($person, $tag2, ['note' => 'coalesced']), $attempt);
		self::assertCount(4, $attempt->commands());
		$pivotCreate = $attempt->commands()[3];
		self::assertSame(ChangeOperation::Create, $pivotCreate->kind);
		self::assertSame(['note' => 'coalesced'], array_intersect_key($pivotCreate->values->all(), ['note' => true]));
		self::assertSame([$ownerUpdate], $pivotCreate->dependencies());
		self::assertCount(3, $pivotCreate->realizedItems()); // source ChangeSet + 2 RelationLinks
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testManyToManyPlannerEndToEndWithMergedLinksAndProvisionalRoundTwo(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('PRAGMA foreign_keys = ON');
		$db->sql('CREATE TABLE people (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE person_tag (person_code TEXT NOT NULL REFERENCES people(code) ON UPDATE CASCADE, tag_id INTEGER NOT NULL REFERENCES tags(id), note TEXT, PRIMARY KEY (person_code, tag_id))');
		$db->sql("INSERT INTO people VALUES (1, 'old')");
		$db->sql('INSERT INTO tags VALUES (1), (2)');
		$db->sql("INSERT INTO person_tag VALUES ('old', 1, 'before')");

		$definitions = new Definitions();
		$people = $definitions->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$people->field('code', 'string');
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int');
		$pivot = $definitions->collection('person_tag')->primaryKey('person_code', 'tag_id');
		$pivot->field('person_code', 'string');
		$pivot->field('tag_id', 'int');
		$pivot->field('note', 'string')->nullable(true);
		$people->relation('tags', M2MRelation::class)->collection('tags')->innerKey('code')->outerKey('id')
			->through('person_tag')->innerKey('person_code')->outerKey('tag_id');
		$registry = $definitions->build();

		$session = new Session($db, $registry);
		$peopleCol = $registry->getCollection('people');
		$tagsCol = $registry->getCollection('tags');
		$pivotCol = $registry->getCollection('person_tag');

		$session->records()->ingest($pivotCol, ['person_code' => 'old', 'tag_id' => 1, 'note' => 'before']);
		$person = $session->query($peopleCol)->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $person);

		$person->code = 'new';
		$tag2 = $session->identify($tagsCol, 2);
		$session->relation($person, 'tags')->attach($tag2, $tag2);

		// In round 2 (AfterExecution on person_tag), schedule another link to the same provisional insert:
		// must treat the frozen Create as a no-op rather than attempting to mutate it.
		$scheduled = false;
		$session->forCollection($pivotCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use (&$scheduled, $peopleCol, $tagsCol, $session): void {
			if ($scheduled || $outcome->command->kind !== ChangeOperation::Create) {
				return;
			}
			$scheduled = true;
			$personRecord = $session->records()->find($peopleCol->getKey(1));
			$tag2Record = $session->identify($tagsCol, 2)->internalRecord();
			if ($personRecord !== null) {
				$cs = ChangeSet::relational($personRecord);
				$cs->link('tags', $tag2Record);
				$after->schedule($cs);
			}
		});

		self::assertTrue($session->flush());
		self::assertTrue($scheduled);
		self::assertSame([
			['person_code' => 'new', 'tag_id' => 1, 'note' => 'before'],
			['person_code' => 'new', 'tag_id' => 2, 'note' => null],
		], $db->fetchAll('SELECT person_code, tag_id, note FROM person_tag ORDER BY tag_id'));
	}

	public function testPendingCreatesReflectExternalCommandMutationAndPlanHooks(): void
	{
		$pivot = $this->pivotCollection();
		$attempt = new Attempt(new DateTimeImmutable());

		$cmd = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2]);
		self::assertInstanceOf(Command::class, $cmd);
		$other = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 3]);
		self::assertNotSame($cmd, $other);

		$cmd->values->set('owner', 99);

		// Old tuple must no longer match; new tuple must match $cmd
		$recreatedOld = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2]);
		self::assertNotSame($cmd, $recreatedOld);
		$matchedMutated = $attempt->upsertInsertCommand($pivot, ['owner' => 99, 'target' => 2, 'note' => 'found']);
		self::assertSame($cmd, $matchedMutated);
		self::assertSame('found', $cmd->values->get('note'));

		$partial = Command::fromChangeSet(ChangeSet::create(new Record($pivot))->set(['owner' => 5]));
		$attempt->addCommand($partial);
		$attempt->upsertInsertCommand($pivot, ['owner' => 5, 'target' => 7]);
		$partial->values->set('target', 6);
		self::assertSame($partial, $attempt->upsertInsertCommand($pivot, ['owner' => 5, 'target' => 6]));

		// PlanHook mutating a pending create before ManyToManyPlanner runs
		$definitions = new Definitions();
		$people = $definitions->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$tags = $definitions->collection('tags')->primaryKey('id');
		$tags->field('id', 'int');
		$links = $definitions->collection('person_tag')->primaryKey('person_id', 'tag_id');
		$links->field('person_id', 'int');
		$links->field('tag_id', 'int');
		$links->field('note', 'string')->nullable(true);
		$people->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('person_tag')->innerKey('person_id')->outerKey('tag_id');
		$registry = $definitions->build();

		$peopleCol = $registry->getCollection('people');
		$tagsCol = $registry->getCollection('tags');
		$linksCol = $registry->getCollection('person_tag');

		$hooks = new HookRegistry();
		$hooks->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			$rec = $change->record();
			if ($rec !== null) {
				$planning->primaryCommandFor($rec)?->values->set('tag_id', 42);
			}
		}, 'person_tag');

		$planAttempt = new Attempt(new DateTimeImmutable());
		$planAttempt->upsertInsertCommand($linksCol, ['person_id' => 1, 'tag_id' => 99]);

		$draftPivot = ChangeSet::create(new Record($linksCol))->set(['person_id' => 1, 'tag_id' => 1, 'note' => 'from-hook']);
		$person = new Record($peopleCol, $peopleCol->getKey(1));
		$tag42 = new Record($tagsCol, $tagsCol->getKey(42));
		$linkChange = ChangeSet::relational($person);
		$linkChange->link('tags', $tag42);

		$produced = $planAttempt->plan([$draftPivot, $linkChange], $hooks);
		self::assertCount(1, $produced);
		self::assertSame(['person_id' => 1, 'tag_id' => 42, 'note' => 'from-hook'], $produced[0]->values->all());
	}

	public function testPendingCreatesSkipFrozenCommandsAndHonorReplacements(): void
	{
		$pivot = $this->pivotCollection();
		$attempt = new Attempt(new DateTimeImmutable());

		$cmd1 = Command::fromChangeSet(ChangeSet::create(new Record($pivot))->set(['owner' => 1, 'target' => 2]));
		$cmd2 = Command::fromChangeSet(ChangeSet::create(new Record($pivot))->set(['owner' => 1, 'target' => 2]));
		$attempt->addCommand($cmd1);
		$attempt->addCommand($cmd2);

		// First unfrozen command wins
		self::assertSame($cmd1, $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2]));

		$cmd1->freeze();
		self::assertSame($cmd2, $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2]));

		// Freezing cmd2 must create cmd3
		$cmd2->freeze();
		$cmd3 = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2]);
		self::assertNotSame($cmd1, $cmd3);
		self::assertNotSame($cmd2, $cmd3);

		$sourceCs = $cmd3->source;
		$replacementCreate = Command::fromChangeSet($sourceCs);
		$replacementCreate->values->set('target', 3);
		$attempt->replacePrimaryCommand($sourceCs, $replacementCreate);

		self::assertSame($replacementCreate, $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 3]));
		$freshOldKey = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2]);
		self::assertNotSame($cmd3, $freshOldKey);
		self::assertNotSame($replacementCreate, $freshOldKey);
	}

	public function testPendingCreatesPreserveFirstMatchAcrossUniqueKeysAndReferences(): void
	{
		$definitions = new Definitions();
		$sources = $definitions->collection('sources')->primaryKey('id');
		$sources->field('id', 'int')->autoIncrement(true);
		$sources->field('a', 'int')->nullable(true);
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int')->autoIncrement(true);
		$items->field('a', 'int')->nullable(true);
		$items->field('b', 'int')->nullable(true);
		$items->unique(['a']);
		$items->unique(['b']);
		$registry = $definitions->build();
		$sourcesCol = $registry->getCollection('sources');
		$itemsCol = $registry->getCollection('items');

		// 1. Multiple concrete unique keys: cmd1 (pos 0, matches uk1) must win over cmd2 (pos 1, matches uk0)
		$attempt = new Attempt(new DateTimeImmutable());
		$cmd1 = $attempt->upsertInsertCommand($itemsCol, ['b' => 2]);
		$cmd2 = $attempt->upsertInsertCommand($itemsCol, ['a' => 1]);
		self::assertInstanceOf(Command::class, $cmd1);
		self::assertInstanceOf(Command::class, $cmd2);

		$matched = $attempt->upsertInsertCommand($itemsCol, ['a' => 1, 'b' => 2]);
		self::assertSame($cmd1, $matched);
		// Because cmd1 gained a=1 during coalescing, a subsequent lookup on a=1 must match cmd1 (pos 0 < pos 1)
		self::assertSame($cmd1, $attempt->upsertInsertCommand($itemsCol, ['a' => 1]));

		// 2. Reference (pos 0) before concrete (pos 1) must pick pos 0
		$attempt2 = new Attempt(new DateTimeImmutable());
		$src = new Record($sourcesCol);
		$attempt2->addCommand(Command::fromChangeSet(ChangeSet::create($src)->set(['a' => 10])));
		$referenceFirst = $attempt2->upsertInsertCommand($itemsCol, ['a' => $src->ref('a')]);
		$concreteSecond = $attempt2->upsertInsertCommand($itemsCol, ['b' => 20]);
		self::assertSame($referenceFirst, $attempt2->upsertInsertCommand($itemsCol, ['a' => 10, 'b' => 20]));

		// 3. Concrete (pos 0) before reference (pos 1) must pick pos 0
		$attempt3 = new Attempt(new DateTimeImmutable());
		$src3 = new Record($sourcesCol);
		$attempt3->addCommand(Command::fromChangeSet(ChangeSet::create($src3)->set(['a' => 10])));
		$concreteFirst = $attempt3->upsertInsertCommand($itemsCol, ['b' => 20]);
		$referenceSecond = $attempt3->upsertInsertCommand($itemsCol, ['a' => $src3->ref('a')]);
		self::assertNotSame($concreteFirst, $referenceSecond);
		self::assertSame($concreteFirst, $attempt3->upsertInsertCommand($itemsCol, ['a' => 10, 'b' => 20]));

		// 4. Coalescing an incoming ValueRef onto an existing concrete Create preserves the concrete value (no self-ref cycle)
		$attempt4 = new Attempt(new DateTimeImmutable());
		$selfRec = new Record($itemsCol);
		$selfCmd = Command::fromChangeSet(ChangeSet::create($selfRec)->set(['a' => 10]));
		$attempt4->addCommand($selfCmd);
		self::assertSame($selfCmd, $attempt4->upsertInsertCommand($itemsCol, ['a' => $selfRec->ref('a')]));
		self::assertSame(10, $selfCmd->values->get('a'));
		self::assertSame($selfCmd, $attempt4->upsertInsertCommand($itemsCol, ['a' => 10]));
	}

	public function testPendingCreatesResolveReferencesAndDistinguishScalarTypes(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('code', 'string')->nullable(true);
		$links = $definitions->collection('links')->primaryKey('code');
		$links->field('code', 'string');
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$linksCol = $registry->getCollection('links');
		$attempt = new Attempt(new DateTimeImmutable());

		// Item create starts without 'code'; link holds unresolved ValueRef
		$item = new Record($itemsCol);
		$itemCmd = Command::fromChangeSet(ChangeSet::create($item)->set(['id' => 1]));
		$attempt->addCommand($itemCmd);
		$linkCmd = $attempt->upsertInsertCommand($linksCol, ['code' => $item->ref('code')]);
		self::assertInstanceOf(Command::class, $linkCmd);

		$itemCmd->values->set('code', 'Z');
		self::assertSame($linkCmd, $attempt->upsertInsertCommand($linksCol, ['code' => 'Z']));

		$item2 = new Record($itemsCol);
		$attempt->addCommand(Command::fromChangeSet(ChangeSet::create($item2)->set(['id' => 2, 'code' => 'K'])));
		$concreteLink = $attempt->upsertInsertCommand($linksCol, ['code' => 'K']);
		self::assertSame($concreteLink, $attempt->upsertInsertCommand($linksCol, ['code' => $item2->ref('code')]));

		// Standalone Record::confirmValues() mutation also resolves reference ValueRef
		$externalItem = new Record($itemsCol);
		$extLink = $attempt->upsertInsertCommand($linksCol, ['code' => $externalItem->ref('code')]);
		$externalItem->confirmValues(['code' => 'C']);
		self::assertSame($extLink, $attempt->upsertInsertCommand($linksCol, ['code' => 'C']));

		$mixedDefs = new Definitions();
		$mixed = $mixedDefs->collection('mixed')->primaryKey('key');
		$mixed->field('key', 'string');
		$mixedCol = $mixedDefs->build()->getCollection('mixed');
		$typedAttempt = new Attempt(new DateTimeImmutable());
		$intCmd = $typedAttempt->upsertInsertCommand($mixedCol, ['key' => 16]);
		$strCmd = $typedAttempt->upsertInsertCommand($mixedCol, ['key' => '16']);
		self::assertNotSame($intCmd, $strCmd);
		self::assertSame($intCmd, $typedAttempt->upsertInsertCommand($mixedCol, ['key' => 16]));
		self::assertSame($strCmd, $typedAttempt->upsertInsertCommand($mixedCol, ['key' => '16']));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testPendingCreatesRespectRoundAndRollbackBoundaries(): void
	{
		$pivot = $this->pivotCollection();
		$attempt = new Attempt(new DateTimeImmutable());
		$round1 = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2]);
		self::assertInstanceOf(Command::class, $round1);
		$attempt->preparePendingCommands(static function (Command $cmd): void {
			$cmd->freeze();
		});
		$round2 = $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2]);
		self::assertNotSame($round1, $round2);
		self::assertSame($round2, $attempt->upsertInsertCommand($pivot, ['owner' => 1, 'target' => 2]));

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE post_tags (post_id INTEGER, tag_id INTEGER, PRIMARY KEY (post_id, tag_id))');
		$db->sql('INSERT INTO posts VALUES (1)');
		$db->sql('INSERT INTO tags VALUES (1), (2), (3)');

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int');
		$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('post_id')->outerKey('tag_id');
		$registry = $definitions->build();

		$session = new Session($db, $registry);
		$post = $session->identify($registry->getCollection('posts'), 1);
		$session->relation($post, 'tags')->attach(1, 2, 2, 3);

		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([], $db->fetchAll('SELECT * FROM post_tags'));

		self::assertTrue($session->flush());
		self::assertSame([
			['post_id' => 1, 'tag_id' => 1],
			['post_id' => 1, 'tag_id' => 2],
			['post_id' => 1, 'tag_id' => 3],
		], $db->fetchAll('SELECT post_id, tag_id FROM post_tags ORDER BY tag_id'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	#[TestWith([false])]
	#[TestWith([true])]
	public function testDeleteThenRelinkProducesIdenticalResultWhetherPivotIsPreloadedOrCold(bool $preload): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE articles (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE article_tags (articleId INTEGER NOT NULL, tagId INTEGER NOT NULL, PRIMARY KEY (articleId, tagId))');
		$db->sql('INSERT INTO articles VALUES (1)');
		$db->sql('INSERT INTO tags VALUES (10)');
		$db->sql('INSERT INTO article_tags VALUES (1, 10)');

		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->primaryKey('id');
		$articles->field('id', 'int');
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int');
		$pivot = $definitions->collection('article_tags')->primaryKey('articleId', 'tagId');
		$pivot->field('articleId', 'int');
		$pivot->field('tagId', 'int');
		$articles->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('article_tags')->innerKey('articleId')->outerKey('tagId');
		$registry = $definitions->build();

		$session = new Session($db, $registry);
		$article = $session->load($registry->getCollection('articles'), ['id' => 1]);
		$tag = $session->load($registry->getCollection('tags'), ['id' => 10]);
		$pivotCol = $registry->getCollection('article_tags');
		$preloadedPivot = $preload ? $session->load($pivotCol, ['articleId' => 1, 'tagId' => 10]) : null;

		$commands = [];
		$session->forCollection($pivotCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($article, $tag, &$commands): void {
			$commands[] = $outcome->command->kind->value;
			if ($outcome->command->kind === ChangeOperation::Delete) {
				$next = ChangeSet::relational($article);
				$next->link('tags', $tag);
				$after->schedule($next);
			}
		});

		$session->relation($article, 'tags')->detach($tag);
		self::assertTrue($session->flush());
		self::assertSame(['delete', 'create'], $commands);
		self::assertSame([['articleId' => 1, 'tagId' => 10]], $db->fetchAll('SELECT articleId, tagId FROM article_tags'));
		$published = $session->records()->findUnique($pivotCol, ['articleId', 'tagId'], [1, 10]);
		self::assertInstanceOf(Record::class, $published);
		if ($preloadedPivot !== null) {
			self::assertTrue($preloadedPivot->isDeleted());
			self::assertNotSame($preloadedPivot, $published);
		}
	}

	public function testGeneratedEndpointReferencesAndConcreteIdsMatchAcrossRounds(): void
	{
		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->primaryKey('id');
		$articles->field('id', 'int')->autoIncrement(true);
		$tags = $definitions->collection('tags')->primaryKey('id');
		$tags->field('id', 'int')->autoIncrement(true);
		$pivot = $definitions->collection('article_tags')->primaryKey('articleId', 'tagId');
		$pivot->field('articleId', 'int');
		$pivot->field('tagId', 'int');
		$pivot->field('note', 'string')->nullable(true);
		$registry = $definitions->build();

		$article = new Record($registry->getCollection('articles'));
		$tag = new Record($registry->getCollection('tags'));
		$pivotCol = $registry->getCollection('article_tags');
		$attempt = new Attempt(new DateTimeImmutable());

		$articleCreate = Command::fromChangeSet(ChangeSet::create($article)->set(['id' => null]));
		$tagCreate = Command::fromChangeSet(ChangeSet::create($tag)->set(['id' => null]));
		$articleCreate->freeze();
		$tagCreate->freeze();
		$attempt->recordOutcome(new Outcome($articleCreate, 1, generatedKey: $article->collection->getKey(7)));
		$attempt->recordOutcome(new Outcome($tagCreate, 1, generatedKey: $tag->collection->getKey(42)));

		$byRef = $attempt->upsertInsertCommand($pivotCol, ['articleId' => $article->ref('id'), 'tagId' => $tag->ref('id')]);
		$byId = $attempt->upsertInsertCommand($pivotCol, ['articleId' => 7, 'tagId' => 42, 'note' => 'same']);
		self::assertNotNull($byRef);
		self::assertSame($byRef, $byId);
		self::assertSame('same', $byRef->values->get('note'));

		$byRef->freeze();
		$attempt->recordOutcome(new Outcome($byRef, 1, rows: [['articleId' => 7, 'tagId' => 42, 'note' => 'same']]));
		self::assertNull($attempt->upsertInsertCommand($pivotCol, ['articleId' => $article->ref('id'), 'tagId' => $tag->ref('id')]));
		self::assertSame($byRef->record(), $attempt->upsertInsert($pivotCol, ['articleId' => 7, 'tagId' => 42]));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testChangedUniqueKeyInRoundOneMovesLookupAndPreservesRecordIdentity(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, label TEXT)');
		$db->sql("INSERT INTO items (id, code, label) VALUES (1, 'old', 'initial')");

		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int')->autoIncrement(true);
		$items->field('code', 'string');
		$items->field('label', 'string')->nullable(true);
		$items->unique('code');
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$store = new RecordStore();
		$record = $store->ingest($itemsCol, ['id' => 1, 'code' => 'old', 'label' => 'initial']);
		$attempt = new Attempt(new DateTimeImmutable(), $store);
		$rename = Command::fromChangeSet(ChangeSet::update($record)->set(['code' => 'new']));
		$rename->freeze();
		$attempt->recordOutcome(new Outcome($rename, 1, rows: [['id' => 1, 'code' => 'new', 'label' => 'initial']]));

		$matchedNew = $attempt->upsertInsertCommand($itemsCol, ['code' => 'new', 'label' => 'updated']);
		$insertedOld = $attempt->upsertInsertCommand($itemsCol, ['code' => 'old', 'label' => 'reused']);
		self::assertNotNull($matchedNew);
		self::assertSame(ChangeOperation::Update, $matchedNew->kind);
		self::assertSame($record, $matchedNew->record());
		self::assertNotNull($insertedOld);
		self::assertSame(ChangeOperation::Create, $insertedOld->kind);
		self::assertNotSame($record, $insertedOld->record());

		$session = new Session($db, $registry);
		$existing = $session->load($itemsCol, ['id' => 1, 'code' => 'old', 'label' => 'initial']);
		$session->update(['code' => 'new'], $itemsCol)->identity(1);
		$veto = new RuntimeException('veto');
		$attempts = 0;
		$session->on(ReportHook::BeforeCommit, static function () use ($veto, &$attempts): void {
			if (++$attempts === 1) {
				throw $veto;
			}
		});

		try {
			$session->flush();
			self::fail('Expected vetoed flush to roll back.');
		} catch (RuntimeException $error) {
			self::assertSame($veto, $error);
		}
		self::assertSame($existing, $session->records()->findUnique($itemsCol, ['code'], ['old']));
		self::assertNull($session->records()->findUnique($itemsCol, ['code'], ['new']));
		self::assertTrue($session->flush());
		self::assertSame($existing, $session->records()->findUnique($itemsCol, ['code'], ['new']));
		self::assertNull($session->records()->findUnique($itemsCol, ['code'], ['old']));
	}

	public function testEqualValueObjectsCoalesceWhileConflictsPreservePendingCommandAndOrigins(): void
	{
		$definitions = new Definitions();
		$events = $definitions->collection('events')->primaryKey('id');
		$events->field('id', 'int')->autoIncrement(true);
		$events->field('slug', 'string');
		$events->field('at', 'datetime')->nullable(true);
		$events->unique('slug');
		$registry = $definitions->build();

		$eventsCol = $registry->getCollection('events');
		$attempt = new Attempt(new DateTimeImmutable());
		$cmd = $attempt->upsertInsertCommand($eventsCol, ['slug' => 'launch', 'at' => new DateTimeImmutable('2026-01-01 12:00:00')]);
		self::assertInstanceOf(Command::class, $cmd);
		$cmd->values->set('at', new DateTimeImmutable('2026-01-01 12:00:00'), Origin::Behavior);

		$coalesced = $attempt->upsertInsertCommand($eventsCol, ['slug' => 'launch', 'at' => new DateTimeImmutable('2026-01-01 12:00:00')]);
		self::assertSame($cmd, $coalesced);
		self::assertSame(Origin::User, $cmd->values->originOf('at'));

		try {
			$attempt->upsertInsertCommand($eventsCol, ['slug' => 'launch', 'at' => new DateTimeImmutable('2026-01-02 12:00:00')]);
			self::fail('Expected conflicting DateTimeImmutable payload to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString("Conflicting value for 'events.at'", $error->getMessage());
		}
		self::assertEquals(new DateTimeImmutable('2026-01-01 12:00:00'), $cmd->values->get('at'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testManyToManyReplaceAndHasOneRoundTwoSeeAppliedDeletions(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE articles (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE article_tags (articleId INTEGER NOT NULL, tagId INTEGER NOT NULL, PRIMARY KEY (articleId, tagId))');
		$db->sql('INSERT INTO articles VALUES (1)');
		$db->sql('INSERT INTO tags VALUES (10)');
		$db->sql('INSERT INTO article_tags VALUES (1, 10)');

		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->primaryKey('id');
		$articles->field('id', 'int');
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int');
		$pivot = $definitions->collection('article_tags')->primaryKey('articleId', 'tagId');
		$pivot->field('articleId', 'int');
		$pivot->field('tagId', 'int');
		$articles->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('article_tags')->innerKey('articleId')->outerKey('tagId');
		$registry = $definitions->build();

		$session = new Session($db, $registry);
		$article = $session->load($registry->getCollection('articles'), ['id' => 1]);
		$tag = $session->load($registry->getCollection('tags'), ['id' => 10]);
		$pivotCol = $registry->getCollection('article_tags');
		$session->load($pivotCol, ['articleId' => 1, 'tagId' => 10]);
		$scheduled = false;
		$session->forCollection($pivotCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($article, $tag, &$scheduled): void {
			if (! $scheduled && $outcome->command->kind === ChangeOperation::Delete) {
				$scheduled = true;
				$next = ChangeSet::relational($article);
				$next->replace('tags', [$tag]);
				$after->schedule($next);
			}
		});
		$session->relation($article, 'tags')->detach($tag);
		self::assertTrue($session->flush());
		self::assertSame([['articleId' => 1, 'tagId' => 10]], $db->fetchAll('SELECT articleId, tagId FROM article_tags'));

		$oneDefs = new Definitions();
		$users = $oneDefs->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true)->exclusive(true);
		$profiles = $oneDefs->collection('profiles')->primaryKey('id');
		$profiles->field('id', 'int');
		$profiles->field('user_id', 'int')->nullable(true);
		$profiles->unique('user_id');
		$oneReg = $oneDefs->build();

		$store = new RecordStore();
		$user = $store->ingest($oneReg->getCollection('users'), ['id' => 1]);
		$oldProfile = $store->ingest($oneReg->getCollection('profiles'), ['id' => 10, 'user_id' => 1]);
		$newProfile = $store->ingest($oneReg->getCollection('profiles'), ['id' => 20, 'user_id' => null]);
		$store->markCoverage($oneReg->getCollection('profiles'), ['user_id'], [1], RelationLoadKnowledge::Full);

		$attempt = new Attempt(new DateTimeImmutable(), $store);
		$deleteOld = Command::fromChangeSet(ChangeSet::delete($oldProfile));
		$deleteOld->freeze();
		$attempt->recordOutcome(new Outcome($deleteOld, 1));

		$rel = $oneReg->getCollection('users')->getRelation('profile');
		self::assertInstanceOf(HasOneRelation::class, $rel);
		(new HasOnePlanner())->plan($rel, RelationMutation::replace($user, [$newProfile]), $attempt);
		self::assertCount(1, $attempt->commands());
		self::assertSame($newProfile, $attempt->commands()[0]->record());
		self::assertSame(['user_id' => 1], $attempt->commands()[0]->values->all());
	}

	public function testIgnoredInsertAliasesCanonicalRecordWithoutGrantingNewOwnerCoverage(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);
		$profiles = $definitions->collection('profiles')->primaryKey('id');
		$profiles->field('id', 'int');
		$profiles->field('user_id', 'int')->nullable(true);
		$profiles->unique('user_id');
		$registry = $definitions->build();

		$usersCol = $registry->getCollection('users');
		$store = new RecordStore();
		$known = $store->ingest($usersCol, ['id' => 1, 'name' => 'old']);
		$provisional = new Record($usersCol);
		$attempt = new Attempt(new DateTimeImmutable(), $store);

		$ignored = Command::fromChangeSet(ChangeSet::create($provisional)->set(['id' => 1, 'name' => 'old']));
		$ignored->ignoreIfExists(true)->freeze();
		$attempt->recordOutcome(new Outcome($ignored, affectedRows: 0, matchedRows: 1, rows: [['id' => 1, 'name' => 'old']]));

		// Subsequent updates to either the canonical record or its provisional alias route to the canonical record.
		$attempt->stageUpdate($known, ['name' => 'updated']);
		self::assertSame('updated', $attempt->readReference($provisional->ref('name')));
		$attempt->stageUpdate($provisional, ['name' => 'via-alias']);
		self::assertSame('via-alias', $attempt->readReference($known->ref('name')));
		self::assertSame('via-alias', $attempt->readReference($provisional->ref('name')));
		self::assertSame($known->key()->getValues(), $attempt->provisionalKey($provisional)?->getValues());

		// An ignored insert must not treat the existing owner as newly created with Full empty coverage.
		$profileRel = $usersCol->getRelation('profile');
		self::assertInstanceOf(HasOneRelation::class, $profileRel);
		self::assertSame(RelationLoadKnowledge::Unknown, $attempt->follow($provisional, $profileRel->resolveSchema())['coverage']);
	}

	public function testRoundTwoRequiredHasManyReplaceRejectsOrphaningRoundOneChild(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int')->autoIncrement(true);
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(false)->exclusive(false);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('user_id', 'int');
		$registry = $definitions->build();

		$usersCol = $registry->getCollection('users');
		$postsCol = $registry->getCollection('posts');
		$owner = new Record($usersCol);
		$child = new Record($postsCol);
		$attempt = new Attempt(new DateTimeImmutable());

		$createOwner = Command::fromChangeSet(ChangeSet::create($owner)->set(['id' => null]));
		$createOwner->freeze();
		$attempt->recordOutcome(new Outcome($createOwner, 1, generatedKey: $usersCol->getKey(5)));

		$createChild = Command::fromChangeSet(ChangeSet::create($child)->set(['id' => 9, 'user_id' => 5]));
		$createChild->freeze();
		$attempt->recordOutcome(new Outcome($createChild, 1, rows: [['id' => 9, 'user_id' => 5]]));

		$relation = $usersCol->getRelation('posts');
		self::assertInstanceOf(HasManyRelation::class, $relation);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('not nullable');
		(new HasManyPlanner())->plan($relation, RelationMutation::replace($owner, []), $attempt);
	}

	public function testEvictionAfterStagedKeyChangeInvalidatesStagedSlice(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('group', 'string');
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$store = new RecordStore();
		$item = $store->ingest($itemsCol, ['id' => 1, 'group' => 'old']);
		$store->markCoverage($itemsCol, ['group'], ['old'], RelationLoadKnowledge::Full);
		$store->markCoverage($itemsCol, ['group'], ['new'], RelationLoadKnowledge::Full);

		$attempt = new Attempt(new DateTimeImmutable(), $store);
		$attempt->stageUpdate($item, ['group' => 'new']);
		$attempt->stageRemoval($item, 'evict');

		self::assertSame([], $attempt->findBy($itemsCol, ['group'], ['new']));
		self::assertSame(RelationLoadKnowledge::Unknown, $attempt->coverage($itemsCol, ['group'], ['old']));
		self::assertSame(RelationLoadKnowledge::Unknown, $attempt->coverage($itemsCol, ['group'], ['new']));

		$publication = new RecordPublication(Database::sqliteMemory(), $attempt, new StorageValues(ConversionGateway::createDefault()));
		$publication->publish();

		self::assertSame(RelationLoadKnowledge::Unknown, $store->coverage($itemsCol, ['group'], ['old']));
		self::assertSame(RelationLoadKnowledge::Unknown, $store->coverage($itemsCol, ['group'], ['new']));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testIgnoredInsertWithExplicitPrimaryKeyPublishesStoredRow(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
		$db->sql("INSERT INTO items VALUES (1, 'stored')");

		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('label', 'string');
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$session = new Session($db, $registry);
		$existing = $session->load($itemsCol, ['id' => 1, 'label' => 'stored']);
		$session->forCollection($itemsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});

		$session->create(['id' => 1, 'label' => 'ignored'], $itemsCol);
		self::assertTrue($session->flush());
		self::assertSame('stored', $existing->get('label'));
		self::assertSame('stored', $db->fetchOne('SELECT label FROM items WHERE id = 1')['label']);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testIgnoredInsertReconcilesCreatedDtoToCanonicalRecord(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, label TEXT NOT NULL)');
		$db->sql("INSERT INTO items VALUES (1, 'a', 'stored')");

		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int')->autoIncrement(true);
		$items->field('code', 'string');
		$items->field('label', 'string');
		$items->unique('code');
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$session = new Session($db, $registry);
		$known = $session->load($itemsCol, ['id' => 1, 'code' => 'a', 'label' => 'stored']);
		$session->forCollection($itemsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});

		$dto = (object) ['id' => null, 'code' => 'a', 'label' => 'ignored'];
		$intent = $session->create($dto, $itemsCol);
		self::assertTrue($session->flush());
		self::assertSame($known, $session->representations->recordOf($dto));
		self::assertTrue($intent->hasKey());
		self::assertSame(['id' => 1], $intent->key()->getValues());
		self::assertSame(1, $dto->id);
		self::assertSame('stored', $dto->label);

		$dto->label = 'updated';
		self::assertTrue($session->flush());
		self::assertSame('updated', $db->fetchOne('SELECT label FROM items WHERE id = 1')['label']);

		$session->delete($intent);
		self::assertTrue($session->flush());
		self::assertSame([], $db->fetchAll('SELECT * FROM items'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testIgnoredInsertRejectsRecoveredRowWithConflictingPrimaryKeyBeforeAnyUpdate(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, label TEXT NOT NULL)');
		$db->sql("INSERT INTO items VALUES (1, 'a', 'orig1')");

		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int')->autoIncrement(true);
		$items->field('code', 'string');
		$items->field('label', 'string');
		$items->unique('code');
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$session = new Session($db, $registry);
		$record1 = $session->load($itemsCol, ['id' => 1, 'code' => 'a', 'label' => 'orig1']);
		$db->sql("UPDATE items SET code = 'b' WHERE id = 1");
		$db->sql("INSERT INTO items VALUES (2, 'a', 'orig2')");

		$session->forCollection($itemsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});
		$updated = false;
		$session->forCollection($itemsCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($record1, &$updated): void {
			if (! $updated && $outcome->command->kind === ChangeOperation::Create) {
				$updated = true;
				$after->schedule(ChangeSet::update($record1)->set(['label' => 'wrong']));
			}
		});

		$session->create(['code' => 'a', 'label' => 'ignored'], $itemsCol);

		try {
			$session->flush();
			self::fail('Expected recovered row PK mismatch to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('Identity collision', $error->getMessage());
		}
		self::assertSame([
			['id' => 1, 'code' => 'b', 'label' => 'orig1'],
			['id' => 2, 'code' => 'a', 'label' => 'orig2'],
		], $db->fetchAll('SELECT id, code, label FROM items ORDER BY id'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testIgnoredInsertWithoutRecoverableRowFailsBeforeCommit(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int')->autoIncrement(true);
		$items->field('code', 'string');
		$items->field('label', 'string');
		$items->unique('code');
		$registry = $definitions->build();
		$itemsCol = $registry->getCollection('items');

		// Case A: BEFORE INSERT trigger suppresses insertion via RAISE(IGNORE).
		$dbA = Database::sqliteMemory();
		$dbA->sql('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, label TEXT NOT NULL)');
		$dbA->sql('CREATE TRIGGER skip_insert BEFORE INSERT ON items BEGIN SELECT RAISE(IGNORE); END');
		$sessionA = new Session($dbA, $registry);
		$sessionA->forCollection($itemsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});
		$dtoA = (object) ['id' => null, 'code' => 'x', 'label' => 'ignored'];
		$sessionA->create($dtoA, $itemsCol);

		try {
			$sessionA->flush();
			self::fail('Expected unrecoverable RAISE(IGNORE) insert to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('could not recover', $error->getMessage());
		}
		self::assertNull($sessionA->representations->trackedOf($dtoA));

		// Case B: Omitted unique column with DB default hits an existing row.
		$dbB = Database::sqliteMemory();
		$dbB->sql("CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE DEFAULT 'auto', label TEXT NOT NULL)");
		$dbB->sql("INSERT INTO items VALUES (1, 'auto', 'stored')");
		$sessionB = new Session($dbB, $registry);
		$sessionB->forCollection($itemsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});
		$dtoB = (object) ['id' => null, 'label' => 'ignored'];
		$sessionB->create($dtoB, $itemsCol);

		try {
			$sessionB->flush();
			self::fail('Expected unrecoverable unique-default ignored insert to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('could not recover', $error->getMessage());
		}
		self::assertNull($sessionB->representations->trackedOf($dtoB));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testIgnoredOwnerInsertDoesNotGrantFullCoverageForRequiredHasManyReplace(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER NOT NULL)');
		$db->sql("INSERT INTO owners VALUES (1, 'a')");
		$db->sql('INSERT INTO posts VALUES (10, 1)');

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int')->autoIncrement(true);
		$owners->field('code', 'string');
		$owners->unique('code');
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(false)->exclusive(false);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('owner_id', 'int');
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$postsCol = $registry->getCollection('posts');
		$session = new Session($db, $registry);
		$session->forCollection($ownersCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});

		$owner = $session->create(['code' => 'a'], $ownersCol);
		$session->relation($owner, 'posts')->replace([]);

		try {
			$session->flush();
			self::fail('Expected ignored owner insert with required HasMany replace([]) to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('not fully known', $error->getMessage());
		}
		self::assertNotSame(RelationLoadKnowledge::Full, $session->records()->coverage($postsCol, ['owner_id'], [1]));

		// Direct Attempt check: if a planner relied on expectsNewInsert(), affectedRows === 0 must reject.
		$directOwner = new Record($ownersCol);
		$attempt = new Attempt(new DateTimeImmutable());
		$create = Command::fromChangeSet(ChangeSet::create($directOwner)->set(['code' => 'a']));
		$attempt->addCommand($create);
		self::assertTrue($attempt->expectsNewInsert($directOwner));
		$create->freeze();

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('did not insert a new row');
		$attempt->recordOutcome(new Outcome($create, affectedRows: 0, matchedRows: 1, rows: [['id' => 1, 'code' => 'a']]));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSubsequentBulkEvictionOverridesEarlierReplaceFullCoverage(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER)');
		$db->sql('INSERT INTO owners VALUES (1)');
		$db->sql('INSERT INTO posts VALUES (10, 1)');

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(true);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('owner_id', 'int')->nullable(true);
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$postsCol = $registry->getCollection('posts');
		$session = new Session($db, $registry);
		$owner = $session->load($ownersCol, ['id' => 1]);
		$post10 = $session->load($postsCol, ['id' => 10, 'owner_id' => 1]);
		$session->records()->markCoverage($postsCol, ['owner_id'], [1], RelationLoadKnowledge::Full);

		$scheduled = false;
		$session->forCollection($postsCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($postsCol, &$scheduled): void {
			if (! $scheduled && $outcome->command->kind === ChangeOperation::Update) {
				$scheduled = true;
				$bulk = ChangeSet::update($postsCol)->set(['id' => 99]);
				$bulk->where($bulk->field('id')->eq(10));
				$after->schedule($bulk);
			}
		});

		$session->relation($owner, 'posts')->replace([$post10]);
		self::assertTrue($session->flush());
		self::assertTrue($scheduled);
		self::assertSame([['id' => 99, 'owner_id' => 1]], $db->fetchAll('SELECT id, owner_id FROM posts'));
		self::assertSame(RelationLoadKnowledge::Unknown, $session->records()->coverage($postsCol, ['owner_id'], [1]));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testDeletingNewlyCreatedOwnerInAfterHookDiscardsObsoleteCoverageMark(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY AUTOINCREMENT)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER)');

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int')->autoIncrement(true);
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(true);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('owner_id', 'int')->nullable(true);
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$session = new Session($db, $registry);
		$owner = $session->create([], $ownersCol);
		$session->relation($owner, 'posts')->replace([]);

		$scheduled = false;
		$session->forCollection($ownersCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use (&$scheduled): void {
			if (! $scheduled && $outcome->command->kind === ChangeOperation::Create && ($record = $outcome->command->record()) !== null) {
				$scheduled = true;
				$after->schedule(ChangeSet::delete($record));
			}
		});

		self::assertTrue($session->flush());
		self::assertTrue($scheduled);
		self::assertSame([], $db->fetchAll('SELECT * FROM owners'));
		self::assertSame(RelationLoadKnowledge::Unknown, $session->records()->coverage($registry->getCollection('posts'), ['owner_id'], [1]));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testIgnoredInsertRejectsExplicitPrimaryKeyDisagreeingWithRecoveredRow(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER)');
		$db->sql("INSERT INTO owners VALUES (1, 'a')");
		$db->sql('INSERT INTO posts VALUES (10, 1)');

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$owners->field('code', 'string');
		$owners->unique('code');
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(true);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('owner_id', 'int')->nullable(true);
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$session = new Session($db, $registry);
		$session->forCollection($ownersCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});

		$owner = $session->create(['code' => 'a'], $ownersCol)->identity(9);
		$session->relation($owner, 'posts')->replace([]);

		try {
			$session->flush();
			self::fail('Expected ignored insert with conflicting explicit PK to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('Identity collision', $error->getMessage());
		}
		self::assertSame([['id' => 10, 'owner_id' => 1]], $db->fetchAll('SELECT id, owner_id FROM posts'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testIgnoredChildInsertStillLinksRecoveredChildInsteadOfDiscardingRelationship(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER, code TEXT NOT NULL UNIQUE)');
		$db->sql('INSERT INTO owners VALUES (1), (2)');
		$db->sql("INSERT INTO posts VALUES (10, 1, 'p10'), (11, 2, 'p11')");

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(true);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int')->autoIncrement(true);
		$posts->field('owner_id', 'int')->nullable(true);
		$posts->field('code', 'string');
		$posts->unique('code');
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$postsCol = $registry->getCollection('posts');
		$session = new Session($db, $registry);
		$owner1 = $session->load($ownersCol, ['id' => 1]);
		$session->forCollection($postsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});

		$newChild = $session->create(['code' => 'p11'], $postsCol);
		$session->relation($owner1, 'posts')->replace([$newChild]);

		self::assertTrue($session->flush());
		self::assertSame([
			['id' => 10, 'owner_id' => null, 'code' => 'p10'],
			['id' => 11, 'owner_id' => 1, 'code' => 'p11'],
		], $db->fetchAll('SELECT id, owner_id, code FROM posts ORDER BY id'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSameRoundBulkUpdateAfterReplaceInvalidatesFullCoverage(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER)');
		$db->sql('INSERT INTO owners VALUES (1)');
		$db->sql('INSERT INTO posts VALUES (10, 2)');

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(true);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('owner_id', 'int')->nullable(true);
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$postsCol = $registry->getCollection('posts');
		$session = new Session($db, $registry);
		$owner1 = $session->load($ownersCol, ['id' => 1]);
		$session->records()->markCoverage($postsCol, ['owner_id'], [1], RelationLoadKnowledge::Full);

		$session->relation($owner1, 'posts')->replace([]);
		$bulk = $session->bulk($postsCol);
		$bulk->where($bulk->field('id')->eq(10))->update(['owner_id' => 1]);
		self::assertTrue($session->flush());
		self::assertSame([['id' => 10, 'owner_id' => 1]], $db->fetchAll('SELECT id, owner_id FROM posts'));
		self::assertSame(RelationLoadKnowledge::Unknown, $session->records()->coverage($postsCol, ['owner_id'], [1]));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testCrossRoundBulkUpdateOnColdIndexInvalidatesStagedFullCoverage(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY AUTOINCREMENT)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER NOT NULL)');
		$db->sql('INSERT INTO posts VALUES (10, 2)');

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int')->autoIncrement(true);
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(false)->exclusive(false);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('owner_id', 'int');
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$postsCol = $registry->getCollection('posts');
		$session = new Session($db, $registry);
		$owner = $session->create([], $ownersCol);
		$session->relation($owner, 'posts')->replace([]);

		$scheduled = false;
		$session->forCollection($ownersCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($postsCol, &$scheduled): void {
			if (! $scheduled && $outcome->command->kind === ChangeOperation::Create && $outcome->generatedKey !== null) {
				$scheduled = true;
				$bulk = ChangeSet::update($postsCol)->set(['owner_id' => $outcome->generatedKey->getValues()['id']]);
				$bulk->where($bulk->field('id')->eq(10));
				$after->schedule($bulk);
			}
		});

		self::assertTrue($session->flush());
		self::assertTrue($scheduled);
		$ownerId = $owner->key()->getValues()['id'];
		self::assertSame([['id' => 10, 'owner_id' => $ownerId]], $db->fetchAll('SELECT id, owner_id FROM posts'));
		self::assertSame(RelationLoadKnowledge::Unknown, $session->records()->coverage($postsCol, ['owner_id'], [$ownerId]));

		$session->relation($owner, 'posts')->replace([]);

		try {
			$session->flush();
			self::fail('Expected subsequent required replace([]) to fail with Unknown coverage.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('not fully known', $error->getMessage());
		}
		self::assertSame([['id' => 10, 'owner_id' => $ownerId]], $db->fetchAll('SELECT id, owner_id FROM posts'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testDeferredDeleteOnIgnoredCreationIntentQueuedInAfterHookUsesCanonicalRecord(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, label TEXT NOT NULL)');
		$db->sql("INSERT INTO items VALUES (1, 'a', 'stored')");

		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int')->autoIncrement(true);
		$items->field('code', 'string');
		$items->field('label', 'string');
		$items->unique('code');
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$session = new Session($db, $registry);
		$session->load($itemsCol, ['id' => 1, 'code' => 'a', 'label' => 'stored']);
		$session->forCollection($itemsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});

		$intent = $session->create(['code' => 'a', 'label' => 'ignored'], $itemsCol);
		$queued = false;
		$session->forCollection($itemsCol)->on(ExecutionHook::After, static function (Outcome $outcome) use ($session, $intent, &$queued): void {
			if (! $queued && $outcome->command->kind === ChangeOperation::Create) {
				$queued = true;
				$session->delete($intent);
			}
		});

		self::assertTrue($session->flush());
		self::assertTrue($queued);
		self::assertSame(['id' => 1], $intent->key()->getValues());
		self::assertTrue($session->flush());
		self::assertSame([], $db->fetchAll('SELECT * FROM items'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testUnappliedCreateWithZeroOrOneCannotBypassMustInsertGuarantee(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY AUTOINCREMENT)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER NOT NULL)');
		$db->sql('CREATE TRIGGER skip_owner BEFORE INSERT ON owners BEGIN SELECT RAISE(IGNORE); END');

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int')->autoIncrement(true);
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(false)->exclusive(false);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('owner_id', 'int');
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$session = new Session($db, $registry);
		$session->forCollection($ownersCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->expect(ExpectedAffectedRows::zeroOrOne());
			}
		});

		$ownerDto = (object) ['id' => null];
		$owner = $session->create($ownerDto, $ownersCol);
		$session->relation($owner, 'posts')->replace([]);

		try {
			$session->flush();
			self::fail('Expected unapplied create with zeroOrOne to fail mustInsert guarantee.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('did not insert a new row', $error->getMessage());
		}
		self::assertNull($session->representations->trackedOf($ownerDto));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testIgnoredChildInsertPreservesNotNullForeignKeyAndRejectsConflictingAssignment(): void
	{
		// Part A: NOT NULL FK works for both new and existing ignored child creates.
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER NOT NULL, code TEXT NOT NULL UNIQUE)');
		$db->sql('INSERT INTO owners VALUES (1), (2)');
		$db->sql("INSERT INTO posts VALUES (11, 2, 'p11')");

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(false)->exclusive(false);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int')->autoIncrement(true);
		$posts->field('owner_id', 'int')->nullable(false);
		$posts->field('code', 'string');
		$posts->unique('code');
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$postsCol = $registry->getCollection('posts');
		$session = new Session($db, $registry);
		$owner1 = $session->load($ownersCol, ['id' => 1]);
		$session->records()->markCoverage($postsCol, ['owner_id'], [1], RelationLoadKnowledge::Full);
		$session->forCollection($postsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});

		$fresh = $session->create(['code' => 'fresh'], $postsCol);
		$existing = $session->create(['code' => 'p11'], $postsCol);
		$session->relation($owner1, 'posts')->replace([$fresh, $existing]);

		self::assertTrue($session->flush());
		self::assertSame([
			['owner_id' => 1, 'code' => 'fresh'],
			['owner_id' => 1, 'code' => 'p11'],
		], $db->fetchAll('SELECT owner_id, code FROM posts ORDER BY code'));

		// Part B: nullable FK rejects contradictory explicit owner_id on ignored child create.
		$dbB = Database::sqliteMemory();
		$dbB->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$dbB->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER, code TEXT NOT NULL UNIQUE)');
		$dbB->sql('INSERT INTO owners VALUES (1), (2)');

		$defsB = new Definitions();
		$ownersB = $defsB->collection('owners')->primaryKey('id');
		$ownersB->field('id', 'int');
		$ownersB->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(true);
		$postsB = $defsB->collection('posts')->primaryKey('id');
		$postsB->field('id', 'int')->autoIncrement(true);
		$postsB->field('owner_id', 'int')->nullable(true);
		$postsB->field('code', 'string');
		$postsB->unique('code');
		$regB = $defsB->build();

		$sessionB = new Session($dbB, $regB);
		$owner1B = $sessionB->load($regB->getCollection('owners'), ['id' => 1]);
		$sessionB->forCollection($regB->getCollection('posts'))->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});

		$conflict = $sessionB->create(['owner_id' => 2, 'code' => 'conflict'], $regB->getCollection('posts'));
		$sessionB->relation($owner1B, 'posts')->replace([$conflict]);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Shared column agreement failed');
		$sessionB->flush();
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testColdIndexBulkUpdateBetweenOwnerCreateAndRoundThreeReplaceInvalidatesImplicitFullCoverage(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY AUTOINCREMENT)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER NOT NULL)');
		$db->sql('INSERT INTO posts VALUES (10, 2)');

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int')->autoIncrement(true);
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(false)->exclusive(false);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('owner_id', 'int');
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$postsCol = $registry->getCollection('posts');
		$session = new Session($db, $registry);
		$owner = $session->create([], $ownersCol);
		$ownerRecord = null;
		$bulkScheduled = false;
		$replaceScheduled = false;

		$session->forCollection($ownersCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($postsCol, &$ownerRecord, &$bulkScheduled): void {
			if (! $bulkScheduled && $outcome->command->kind === ChangeOperation::Create && $outcome->generatedKey !== null) {
				$bulkScheduled = true;
				$ownerRecord = $outcome->command->record();
				$bulk = ChangeSet::update($postsCol)->set(['owner_id' => $outcome->generatedKey->getValues()['id']]);
				$bulk->where($bulk->field('id')->eq(10));
				$after->schedule($bulk);
			}
		});
		$session->forCollection($postsCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use (&$ownerRecord, &$replaceScheduled): void {
			if (! $replaceScheduled && $outcome->command->kind === ChangeOperation::Update && $ownerRecord !== null) {
				$replaceScheduled = true;
				$replace = ChangeSet::relational($ownerRecord);
				$replace->replace('posts', []);
				$after->schedule($replace);
			}
		});

		try {
			$session->flush();
			self::fail('Expected round-three required replace([]) after cold-index bulk update to fail.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('not fully known', $error->getMessage());
		}
		self::assertTrue($bulkScheduled);
		self::assertTrue($replaceScheduled);
		self::assertNotSame(RelationLoadKnowledge::Full, $session->records()->coverage($postsCol, ['owner_id'], [1]));
		self::assertSame([['id' => 10, 'owner_id' => 2]], $db->fetchAll('SELECT id, owner_id FROM posts'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testDeletingLoadedOwnerInAfterHookDiscardsEarlierReplaceFullCoverage(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER)');
		$db->sql('INSERT INTO owners VALUES (1)');
		$db->sql('INSERT INTO posts VALUES (10, 1)');

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(true);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('owner_id', 'int')->nullable(true);
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$postsCol = $registry->getCollection('posts');
		$session = new Session($db, $registry);
		$owner = $session->load($ownersCol, ['id' => 1]);
		$session->load($postsCol, ['id' => 10, 'owner_id' => 1]);

		$scheduled = false;
		$session->forCollection($postsCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($owner, &$scheduled): void {
			if (! $scheduled && $outcome->command->kind === ChangeOperation::Update) {
				$scheduled = true;
				$after->schedule(ChangeSet::delete($owner));
			}
		});

		$session->relation($owner, 'posts')->replace([]);
		self::assertTrue($session->flush());
		self::assertTrue($scheduled);
		self::assertSame([], $db->fetchAll('SELECT * FROM owners'));
		self::assertSame(RelationLoadKnowledge::Unknown, $session->records()->coverage($postsCol, ['owner_id'], [1]));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testUnappliedStandaloneCreateWithZeroOrOneDoesNotAttachNonexistentRecord(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$db->sql('CREATE TRIGGER skip_post BEFORE INSERT ON posts BEGIN SELECT RAISE(IGNORE); END');

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int')->autoIncrement(true);
		$posts->field('title', 'string');
		$registry = $definitions->build();

		$postsCol = $registry->getCollection('posts');
		$session = new Session($db, $registry);
		$session->forCollection($postsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->expect(ExpectedAffectedRows::zeroOrOne());
			}
		});

		$dto = (object) ['id' => null, 'title' => 'skip'];
		$session->create($dto, $postsCol);
		self::assertTrue($session->flush());
		self::assertSame([], $db->fetchAll('SELECT * FROM posts'));
		self::assertNull($session->representations->trackedOf($dto));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	#[TestWith([false])]
	#[TestWith([true])]
	public function testHasOneReplaceWithIgnoredCreateUnlinksOldProfileBeforeInsert(bool $exclusive): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER UNIQUE, bio TEXT NOT NULL)');
		$db->sql('INSERT INTO users VALUES (1)');
		$db->sql("INSERT INTO profiles VALUES (10, 1, 'old')");

		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true)->exclusive($exclusive);
		$profiles = $definitions->collection('profiles')->primaryKey('id');
		$profiles->field('id', 'int')->autoIncrement(true);
		$profiles->field('user_id', 'int')->nullable(true);
		$profiles->field('bio', 'string');
		$profiles->unique('user_id');
		$registry = $definitions->build();

		$usersCol = $registry->getCollection('users');
		$profilesCol = $registry->getCollection('profiles');
		$session = new Session($db, $registry);
		$user = $session->load($usersCol, ['id' => 1]);
		$session->load($profilesCol, ['id' => 10, 'user_id' => 1, 'bio' => 'old']);
		$session->records()->markCoverage($profilesCol, ['user_id'], [1], RelationLoadKnowledge::Full);
		$session->forCollection($profilesCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});

		$newProfile = $session->create(['bio' => 'new'], $profilesCol);
		$session->relation($user, 'profile')->replace([$newProfile]);

		self::assertTrue($session->flush());
		self::assertSame([['user_id' => 1, 'bio' => 'new']], $db->fetchAll('SELECT user_id, bio FROM profiles WHERE user_id = 1'));
		if ($exclusive) {
			self::assertSame([], $db->fetchAll('SELECT * FROM profiles WHERE id = 10'));
		} else {
			self::assertSame([['id' => 10, 'user_id' => null, 'bio' => 'old']], $db->fetchAll('SELECT id, user_id, bio FROM profiles WHERE id = 10'));
		}
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testFieldLevelBulkInvalidationPreservesUnrelatedFullCoverageAtPublication(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER NOT NULL, tag_id INTEGER NOT NULL)');
		$db->sql('INSERT INTO owners VALUES (1)');
		$db->sql('INSERT INTO posts VALUES (10, 1, 5)');

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(false)->exclusive(false);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('owner_id', 'int');
		$posts->field('tag_id', 'int');
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$postsCol = $registry->getCollection('posts');
		$session = new Session($db, $registry);
		$owner = $session->load($ownersCol, ['id' => 1]);
		$post10 = $session->load($postsCol, ['id' => 10, 'owner_id' => 1, 'tag_id' => 5]);
		$session->records()->markCoverage($postsCol, ['owner_id'], [1], RelationLoadKnowledge::Full);
		self::assertSame([$post10], $session->records()->findBy($postsCol, ['tag_id'], [5]));

		$bulk = $session->bulk($postsCol);
		$bulk->where($bulk->field('id')->eq(10))->update(['tag_id' => 6]);
		self::assertTrue($session->flush());
		self::assertSame(RelationLoadKnowledge::Full, $session->records()->coverage($postsCol, ['owner_id'], [1]));

		$session->relation($owner, 'posts')->replace([$post10]);
		self::assertTrue($session->flush());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testStandaloneAttemptAppliesBulkUpdateToSubsequentDependentInsert(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
		$db->sql('CREATE TABLE copies (id INTEGER PRIMARY KEY, copied_label TEXT NOT NULL)');

		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('label', 'string');
		$copies = $definitions->collection('copies')->primaryKey('id');
		$copies->field('id', 'int');
		$copies->field('copied_label', 'string');
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$copiesCol = $registry->getCollection('copies');
		$attempt = new Attempt(new DateTimeImmutable());
		$item = new Record($itemsCol);
		$attempt->plan([ChangeSet::create($item)->set(['id' => 1, 'label' => 'old'])]);

		$hooks = new HookRegistry();
		$bulkScheduled = false;
		$copyScheduled = false;
		$hooks->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($itemsCol, $copiesCol, $item, &$bulkScheduled, &$copyScheduled): void {
			if (! $bulkScheduled && $outcome->command->kind === ChangeOperation::Create) {
				$bulkScheduled = true;
				$bulk = ChangeSet::update($itemsCol)->set(['label' => 'new']);
				$bulk->where($bulk->field('id')->eq(1));
				$after->schedule($bulk);
			} elseif (! $copyScheduled && $outcome->command->kind === ChangeOperation::Update) {
				$copyScheduled = true;
				$after->schedule(ChangeSet::create(new Record($copiesCol))->set(['id' => 1, 'copied_label' => $item->ref('label')]));
			}
		}, 'items');

		self::assertTrue((new FlushExecutor($db))->execute($attempt, hooks: $hooks));
		self::assertTrue($bulkScheduled);
		self::assertTrue($copyScheduled);
		self::assertSame('new', $db->fetchOne('SELECT copied_label FROM copies WHERE id = 1')['copied_label']);
	}

	public function testCancelledIntentAndCustomPlannerConfirmedViewRemainIsolated(): void
	{
		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('owner_id', 'int')->nullable(true);
		$owners->hasMany('items', 'items')->innerKey('id')->outerKey('owner_id')->nullable(true);
		$registry = $definitions->build();

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, owner_id INTEGER)');
		$db->sql('INSERT INTO owners VALUES (1)');
		$db->sql('INSERT INTO items VALUES (10, 1)');

		$session = new Session($db, $registry);
		$session->load($registry->getCollection('owners'), ['id' => 1]);
		$session->load($registry->getCollection('items'), ['id' => 10, 'owner_id' => 1]);
		$cancelled = $session->create(['id' => 20, 'owner_id' => 1], $registry->getCollection('items'));

		try {
			$cancelled->identity(99);
			self::fail('Expected conflicting identity to invalidate the pending create.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting identity', $error->getMessage());
		}
		self::assertTrue($cancelled->isInvalidated());
		self::assertTrue($session->flush());
		self::assertSame([['id' => 10, 'owner_id' => 1]], $db->fetchAll('SELECT id, owner_id FROM items'));

		$store = new RecordStore();
		$ownerRec = $store->ingest($registry->getCollection('owners'), ['id' => 1]);
		$itemRec = $store->ingest($registry->getCollection('items'), ['id' => 10, 'owner_id' => 1]);
		$attempt = new Attempt(new DateTimeImmutable(), $store);
		$del = Command::fromChangeSet(ChangeSet::delete($itemRec));
		$del->freeze();
		$attempt->recordOutcome(new Outcome($del, 1));

		$observed = [];
		$planner = new class ($observed) implements RelationPlannerInterface {
			/** @param array<string, mixed> $observed */
			public function __construct(private array &$observed)
			{
			}

			public function plan(RelationInterface $relation, RelationMutation $mutation, Attempt $attempt): void
			{
				$this->observed['effective'] = $attempt->findBy($mutation->targets[0]->collection, ['id'], [10]);
				$this->observed['confirmed'] = $attempt->records()?->findBy($mutation->targets[0]->collection, ['id'], [10]);
			}
		};
		$planner->plan($registry->getCollection('owners')->getRelation('items'), RelationMutation::link($ownerRec, $itemRec), $attempt);
		self::assertSame([], $observed['effective']);
		self::assertSame([$itemRec], $observed['confirmed']);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	#[TestWith([true, false])]
	#[TestWith([true, true])]
	#[TestWith([false, false])]
	#[TestWith([false, true])]
	public function testIgnoredInsertRejectsAmbiguousMatchesAcrossDeclaredUniqueKeys(bool $codeFirst, bool $preload): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE, slug TEXT NOT NULL UNIQUE)');
		$db->sql("INSERT INTO items (id, code, slug) VALUES (1, 'A', 'one'), (2, 'B', 'two')");

		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int')->autoIncrement(true);
		$items->field('code', 'string');
		$items->field('slug', 'string');
		foreach ($codeFirst ? ['code', 'slug'] : ['slug', 'code'] as $uniqueField) {
			$items->unique($uniqueField);
		}
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$session = new Session($db, $registry);
		if ($preload) {
			$session->load($itemsCol, ['id' => 1, 'code' => 'A', 'slug' => 'one']);
			$session->load($itemsCol, ['id' => 2, 'code' => 'B', 'slug' => 'two']);
		}
		$session->forCollection($itemsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});

		$dto = (object) ['id' => null, 'code' => 'A', 'slug' => 'two'];
		$session->create($dto, $itemsCol);

		try {
			$session->flush();
			self::fail('Expected ambiguous ignored INSERT to throw RuntimeException.');
		} catch (RuntimeException $e) {
			self::assertStringContainsString('conflicting existing rows', $e->getMessage());
		}
		self::assertSame([
			['id' => 1, 'code' => 'A', 'slug' => 'one'],
			['id' => 2, 'code' => 'B', 'slug' => 'two'],
		], $db->fetchAll('SELECT id, code, slug FROM items ORDER BY id'));

		$okSession = new Session($db, $registry);
		if ($preload) {
			$okSession->load($itemsCol, ['id' => 1, 'code' => 'A', 'slug' => 'one']);
			$okSession->load($itemsCol, ['id' => 2, 'code' => 'B', 'slug' => 'two']);
		}
		$okSession->forCollection($itemsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});
		$intent = $okSession->create((object) ['id' => null, 'code' => 'A', 'slug' => 'one'], $itemsCol);
		self::assertTrue($okSession->flush());
		self::assertSame(['id' => 1], $intent->key()->getValues());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testScheduledRelationPlannersResolveProvisionalAliasesFromAfterHook(): void
	{
		// HasOne unlink using provisional ignored-insert record from ExecutionHook::After.
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER UNIQUE, bio TEXT NOT NULL UNIQUE)');
		$db->sql('INSERT INTO users VALUES (1)');
		$db->sql("INSERT INTO profiles VALUES (10, 1, 'old')");

		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);
		$profiles = $definitions->collection('profiles')->primaryKey('id');
		$profiles->field('id', 'int')->autoIncrement(true);
		$profiles->field('user_id', 'int')->nullable(true);
		$profiles->field('bio', 'string');
		$profiles->unique('user_id');
		$profiles->unique('bio');
		$registry = $definitions->build();

		$usersCol = $registry->getCollection('users');
		$profilesCol = $registry->getCollection('profiles');
		$session = new Session($db, $registry);
		$user = $session->load($usersCol, ['id' => 1]);
		$session->load($profilesCol, ['id' => 10, 'user_id' => 1, 'bio' => 'old']);
		$session->records()->markCoverage($profilesCol, ['user_id'], [1], RelationLoadKnowledge::Full);
		$session->forCollection($profilesCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});
		$unlinked = false;
		$session->forCollection($profilesCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($user, &$unlinked): void {
			if (! $unlinked && $outcome->command->kind === ChangeOperation::Create && ($record = $outcome->command->record()) !== null) {
				$unlinked = true;
				$change = ChangeSet::relational($user);
				$change->unlink('profile', $record);
				$after->schedule($change);
			}
		});
		$session->create(['user_id' => 1, 'bio' => 'old'], $profilesCol);
		self::assertTrue($session->flush());
		self::assertTrue($unlinked);
		self::assertSame([['id' => 10, 'user_id' => null, 'bio' => 'old']], $db->fetchAll('SELECT id, user_id, bio FROM profiles'));

		// Required non-exclusive HasMany replace retaining the provisional alias.
		$db2 = Database::sqliteMemory();
		$db2->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$db2->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER NOT NULL, slug TEXT NOT NULL UNIQUE)');
		$db2->sql('INSERT INTO owners VALUES (1)');
		$db2->sql("INSERT INTO posts VALUES (10, 1, 'alpha')");

		$defs2 = new Definitions();
		$owners = $defs2->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(false)->exclusive(false);
		$posts = $defs2->collection('posts')->primaryKey('id');
		$posts->field('id', 'int')->autoIncrement(true);
		$posts->field('owner_id', 'int');
		$posts->field('slug', 'string');
		$posts->unique('slug');
		$reg2 = $defs2->build();

		$ownersCol = $reg2->getCollection('owners');
		$postsCol = $reg2->getCollection('posts');
		$session2 = new Session($db2, $reg2);
		$owner = $session2->load($ownersCol, ['id' => 1]);
		$session2->load($postsCol, ['id' => 10, 'owner_id' => 1, 'slug' => 'alpha']);
		$session2->records()->markCoverage($postsCol, ['owner_id'], [1], RelationLoadKnowledge::Full);
		$session2->forCollection($postsCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});
		$replaced = false;
		$session2->forCollection($postsCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($owner, &$replaced): void {
			if (! $replaced && $outcome->command->kind === ChangeOperation::Create && ($record = $outcome->command->record()) !== null) {
				$replaced = true;
				$change = ChangeSet::relational($owner);
				$change->replace('posts', [$record]);
				$after->schedule($change);
			}
		});
		$session2->create(['owner_id' => 1, 'slug' => 'alpha'], $postsCol);
		self::assertTrue($session2->flush());
		self::assertTrue($replaced);
		self::assertSame([['id' => 10, 'owner_id' => 1, 'slug' => 'alpha']], $db2->fetchAll('SELECT id, owner_id, slug FROM posts'));
		self::assertSame(RelationLoadKnowledge::Full, $session2->records()->coverage($postsCol, ['owner_id'], [1]));
	}

	public function testRemovingUnrelatedOwnerDoesNotInvalidatePendingCoverageEffectOffset(): void
	{
		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('owner_id', 'int');
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$itemsCol = $registry->getCollection('items');
		$store = new RecordStore();
		$ownerA = $store->ingest($ownersCol, ['id' => 1]);
		$ownerB = $store->ingest($ownersCol, ['id' => 2]);
		$childB = $store->ingest($itemsCol, ['id' => 20, 'owner_id' => 2]);

		$attempt = new Attempt(new DateTimeImmutable(), $store);
		$attempt->markCoverageOnCommit($itemsCol, ['owner_id'], [1], RelationLoadKnowledge::Full, owner: $ownerA);
		$attempt->completeRound();

		$attempt->markCoverageOnCommit($itemsCol, ['owner_id'], [2], RelationLoadKnowledge::Full, owner: $ownerB);
		$attempt->stageRemoval($childB, 'evict');
		$attempt->stageRemoval($ownerA, 'remove');
		$attempt->completeRound();

		self::assertSame(RelationLoadKnowledge::Unknown, $attempt->coverage($itemsCol, ['owner_id'], [2]));

		$publication = new RecordPublication(Database::sqliteMemory(), $attempt, new StorageValues(ConversionGateway::createDefault()));
		$publication->publish();

		self::assertSame(RelationLoadKnowledge::Unknown, $store->coverage($itemsCol, ['owner_id'], [2]));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testRequiredHasManyReplaceRejectsOmittedChildWhenReassignedToAliasedOwnerRef(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY AUTOINCREMENT, code TEXT NOT NULL UNIQUE)');
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, owner_id INTEGER NOT NULL)');
		$db->sql("INSERT INTO owners (id, code) VALUES (1, 'o1')");
		$db->sql('INSERT INTO posts (id, owner_id) VALUES (10, 1)');

		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int')->autoIncrement(true);
		$owners->field('code', 'string');
		$owners->unique('code');
		$owners->hasMany('posts', 'posts')->innerKey('id')->outerKey('owner_id')->nullable(false)->exclusive(false);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('owner_id', 'int');
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$postsCol = $registry->getCollection('posts');
		$session = new Session($db, $registry);
		$owner = $session->load($ownersCol, ['id' => 1, 'code' => 'o1']);
		$post = $session->load($postsCol, ['id' => 10, 'owner_id' => 1]);
		$session->records()->markCoverage($postsCol, ['owner_id'], [1], RelationLoadKnowledge::Full);
		$session->forCollection($ownersCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});
		$scheduled = false;
		$session->forCollection($ownersCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($owner, $post, &$scheduled): void {
			if (! $scheduled && $outcome->command->kind === ChangeOperation::Create && ($alias = $outcome->command->record()) !== null) {
				$scheduled = true;
				$after->schedule(ChangeSet::update($post)->set(['owner_id' => $alias->ref('id')]));
				$rel = ChangeSet::relational($owner);
				$rel->replace('posts', []);
				$after->schedule($rel);
			}
		});

		$session->create(['code' => 'o1'], $ownersCol);

		try {
			$session->flush();
			self::fail('Expected required HasMany replace omitting reassigned-to-same-owner alias to throw.');
		} catch (RuntimeException $e) {
			self::assertStringContainsString('cannot replace targets by nulling foreign keys', $e->getMessage());
		}
		self::assertTrue($scheduled);
		self::assertSame([['id' => 10, 'owner_id' => 1]], $db->fetchAll('SELECT id, owner_id FROM posts'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	#[TestWith([false])]
	#[TestWith([true])]
	public function testManyToManyUnlinkByOccurrenceAcceptsProvisionalPivotAlias(bool $preloadPivot): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE people (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE person_tag (id INTEGER PRIMARY KEY AUTOINCREMENT, person_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, UNIQUE(person_id, tag_id))');
		$db->sql('INSERT INTO people VALUES (1)');
		$db->sql('INSERT INTO tags VALUES (10)');
		$db->sql('INSERT INTO person_tag (id, person_id, tag_id) VALUES (7, 1, 10)');

		$definitions = new Definitions();
		$people = $definitions->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int');
		$pivot = $definitions->collection('person_tag')->primaryKey('id');
		$pivot->field('id', 'int')->autoIncrement(true);
		$pivot->field('person_id', 'int');
		$pivot->field('tag_id', 'int');
		$pivot->unique(['person_id', 'tag_id']);
		$people->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('person_tag')->innerKey('person_id')->outerKey('tag_id');
		$registry = $definitions->build();

		$peopleCol = $registry->getCollection('people');
		$tagsCol = $registry->getCollection('tags');
		$pivotCol = $registry->getCollection('person_tag');
		$session = new Session($db, $registry);
		$person = $session->load($peopleCol, ['id' => 1]);
		$tag = $session->load($tagsCol, ['id' => 10]);
		if ($preloadPivot) {
			$session->load($pivotCol, ['id' => 7, 'person_id' => 1, 'tag_id' => 10]);
		}
		$session->forCollection($pivotCol)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			if ($change->operation === ChangeOperation::Create && ($record = $change->record()) !== null) {
				$planning->primaryCommandFor($record)?->ignoreIfExists(true);
			}
		});
		$unlinked = false;
		$session->forCollection($pivotCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($person, $tag, &$unlinked): void {
			if (! $unlinked && $outcome->command->kind === ChangeOperation::Create && ($alias = $outcome->command->record()) !== null) {
				$unlinked = true;
				$rel = ChangeSet::relational($person);
				$rel->unlink('tags', $tag, occurrence: $alias);
				$after->schedule($rel);
			}
		});

		$session->create(['person_id' => 1, 'tag_id' => 10], $pivotCol);
		self::assertTrue($session->flush());
		self::assertTrue($unlinked);
		self::assertSame([], $db->fetchAll('SELECT * FROM person_tag'));
	}

	public function testUpsertInsertCoalescingResolvesPendingUpdateTargetingAliasedRecord(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('name', 'string');
		$items->unique('name');
		$tags = $definitions->collection('tags')->primaryKey('id');
		$tags->field('id', 'int')->autoIncrement(true);
		$tags->field('item_name', 'string');
		$tags->unique('item_name');
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$tagsCol = $registry->getCollection('tags');
		$store = new RecordStore();
		$canonical = $store->ingest($itemsCol, ['id' => 1, 'name' => 'old']);

		$attempt = new Attempt(new DateTimeImmutable(), $store);
		$alias = new Record($itemsCol);
		$ignored = Command::fromChangeSet(ChangeSet::create($alias)->set(['name' => 'old']))->ignoreIfExists(true);
		$ignored->freeze();
		$attempt->recordOutcome(new Outcome($ignored, affectedRows: 0, matchedRows: 1, rows: [['id' => 1, 'name' => 'old']]));
		self::assertSame($canonical, $attempt->canonical($alias));

		$attempt->addCommand(Command::fromChangeSet(ChangeSet::update($alias)->set(['name' => 'new'])));

		$cmdByRef = $attempt->upsertInsertCommand($tagsCol, ['item_name' => $alias->ref('name')]);
		$cmdByNew = $attempt->upsertInsertCommand($tagsCol, ['item_name' => 'new']);
		$cmdByOld = $attempt->upsertInsertCommand($tagsCol, ['item_name' => 'old']);

		self::assertNotNull($cmdByRef);
		self::assertSame($cmdByRef, $cmdByNew);
		self::assertNotSame($cmdByRef, $cmdByOld);
	}

	private function pivotCollection(): CollectionInterface
	{
		$definitions = new Definitions();
		$pivot = $definitions->collection('pivot')->primaryKey('owner', 'target');
		$pivot->field('owner', 'int');
		$pivot->field('target', 'int');
		$pivot->field('note', 'string')->nullable(true);
		$pivot->field('extra', 'string')->nullable(true);

		return $definitions->build()->getCollection('pivot');
	}
}
