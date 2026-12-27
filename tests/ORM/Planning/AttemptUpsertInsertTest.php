<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Planning;

use DateTimeImmutable;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\HookRegistry;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Relation\Planning\ManyToManyPlanner;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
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

	public function testSharedColumnAliasMatchesManagedPendingAndProvisionalWithoutAddingAliasesToWrites(): void
	{
		$pivot = $this->aliasedPivotCollection();
		$store = new RecordStore();
		$managed = $store->ingest($pivot, ['owner' => 1, 'target' => 4]);
		$attempt = new Attempt(new DateTimeImmutable(), $store);

		// Matches managed record via alias without scheduling duplicate INSERT or spurious UPDATE
		self::assertSame($managed, $attempt->upsertInsert($pivot, ['ownerId' => 1, 'target' => 4]));
		self::assertNull($attempt->upsertInsertCommand($pivot, ['ownerId' => 1, 'target' => 4]));
		self::assertCount(0, $attempt->commands());

		// Matches managed record via alias with extra payload: only writes extra, never alias key
		$update = $attempt->upsertInsertCommand($pivot, ['ownerId' => 1, 'target' => 4, 'note' => 'updated']);
		self::assertInstanceOf(Command::class, $update);
		self::assertSame(ChangeOperation::Update, $update->kind);
		self::assertSame($managed, $update->record());
		self::assertSame(['note' => 'updated'], $update->values->all());

		// Pending create supplied as owner is matched by ownerId without adding ownerId to writes
		$pending = $attempt->upsertInsertCommand($pivot, ['owner' => 2, 'target' => 5]);
		self::assertInstanceOf(Command::class, $pending);
		$coalesced = $attempt->upsertInsertCommand($pivot, ['ownerId' => 2, 'target' => 5, 'note' => 'merged']);
		self::assertSame($pending, $coalesced);
		self::assertSame(['owner' => 2, 'target' => 5, 'note' => 'merged'], $pending->values->all());
		self::assertArrayNotHasKey('ownerId', $pending->values->all());

		// Reverse direction: pending create supplied as ownerId is matched by owner without adding owner to writes
		$pendingByAlias = $attempt->upsertInsertCommand($pivot, ['ownerId' => 3, 'target' => 6]);
		self::assertInstanceOf(Command::class, $pendingByAlias);
		$coalescedReverse = $attempt->upsertInsertCommand($pivot, ['owner' => 3, 'target' => 6, 'note' => 'rev']);
		self::assertSame($pendingByAlias, $coalescedReverse);
		self::assertSame(['ownerId' => 3, 'target' => 6, 'note' => 'rev'], $pendingByAlias->values->all());
		self::assertArrayNotHasKey('owner', $pendingByAlias->values->all());

		// Provisional insert recorded under owner is matched by ownerId without duplicate INSERT
		$pending->freeze();
		$attempt->recordOutcome(new Outcome($pending, 1));
		self::assertNull($attempt->upsertInsertCommand($pivot, ['ownerId' => 2, 'target' => 5]));
		self::assertSame($pending->record(), $attempt->upsertInsert($pivot, ['ownerId' => 2, 'target' => 5]));
	}

	public function testReferencesToAliasesOfOneUnresolvedKeyIdentifyTheSamePendingLink(): void
	{
		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int')->column('owner_id');
		$owners->field('legacyId', 'int')->column('owner_id');
		$registry = $definitions->build();
		$owner = new Record($registry->getCollection('owners'));
		$pivot = $this->pivotCollection();
		$attempt = new Attempt(new DateTimeImmutable());
		$first = $attempt->upsertInsertCommand($pivot, ['owner' => $owner->ref('id'), 'target' => 10]);

		self::assertSame($first, $attempt->upsertInsertCommand($pivot, ['owner' => $owner->ref('legacyId'), 'target' => 10]));
		self::assertCount(1, $attempt->commands());
	}

	public function testSharedColumnAliasHandlesValueRefsOriginUpgradeAndConflicts(): void
	{
		$definitions = new Definitions();
		$owners = $definitions->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$pivot = $definitions->collection('pivot')->primaryKey('owner', 'target');
		$pivot->field('owner', 'int')->column('owner_id');
		$pivot->field('ownerId', 'int')->column('owner_id');
		$pivot->field('target', 'int');
		$pivot->field('note', 'string')->nullable(true)->column('note_col');
		$pivot->field('memo', 'string')->nullable(true)->column('note_col');
		$registry = $definitions->build();

		$ownersCol = $registry->getCollection('owners');
		$pivotCol = $registry->getCollection('pivot');
		$attempt = new Attempt(new DateTimeImmutable());

		$ownerRecord = new Record($ownersCol);
		$attempt->addCommand(Command::fromChangeSet(ChangeSet::create($ownerRecord)->set(['id' => 7])));

		// Pending create holds ValueRef under owner; concrete ownerId coalesces without adding ownerId
		$pending = $attempt->upsertInsertCommand($pivotCol, ['owner' => $ownerRecord->ref('id'), 'target' => 9]);
		self::assertInstanceOf(Command::class, $pending);
		$pending->values->set('note', 'same', Origin::Behavior);

		$coalesced = $attempt->upsertInsertCommand($pivotCol, ['ownerId' => 7, 'target' => 9, 'memo' => 'same']);
		self::assertSame($pending, $coalesced);
		self::assertArrayNotHasKey('ownerId', $pending->values->all());
		self::assertArrayNotHasKey('memo', $pending->values->all());
		self::assertSame(Origin::User, $pending->values->originOf('note'));

		// Conflicting value across shared aliases fails
		try {
			$attempt->upsertInsertCommand($pivotCol, ['ownerId' => 7, 'target' => 9, 'memo' => 'different']);
			self::fail('Expected conflicting alias value on coalesced insert to fail.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString("Conflicting value for 'pivot.memo'", $exception->getMessage());
		}

		// Conflicting aliases in the same input array fail
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Conflicting aliases 'owner' and 'ownerId'");
		$attempt->upsertInsertCommand($pivotCol, ['owner' => 7, 'ownerId' => 8, 'target' => 9]);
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
		$planner->plan($relation, RelationMutation::link($person, $tag1), $store, $attempt);
		self::assertCount(1, $attempt->commands());
		self::assertSame([$unrelatedPivotCmd->source], $unrelatedPivotCmd->realizedItems());

		$planner->plan($relation, RelationMutation::link($person, $tag1, ['note' => 'patched']), $store, $attempt);
		self::assertCount(2, $attempt->commands());
		$pivotUpdate = $attempt->commands()[1];
		self::assertSame(ChangeOperation::Update, $pivotUpdate->kind);
		self::assertCount(2, $pivotUpdate->realizedItems());
		self::assertSame(['note' => 'patched'], $pivotUpdate->values->all());

		// 2. Mutable join key update + duplicate link coalesces into the single pending Create and attaches after($ownerUpdate)
		$ownerUpdate = Command::fromChangeSet(ChangeSet::update($person)->set(['code' => 'new']));
		$attempt->addCommand($ownerUpdate);
		$planner->plan($relation, RelationMutation::link($person, $tag2), $store, $attempt);
		$planner->plan($relation, RelationMutation::link($person, $tag2, ['note' => 'coalesced']), $store, $attempt);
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

	private function aliasedPivotCollection(): CollectionInterface
	{
		$definitions = new Definitions();
		$pivot = $definitions->collection('pivot')->primaryKey('owner', 'target');
		$pivot->field('owner', 'int')->column('owner_id');
		$pivot->field('ownerId', 'int')->column('owner_id');
		$pivot->field('target', 'int');
		$pivot->field('note', 'string')->nullable(true);

		return $definitions->build()->getCollection('pivot');
	}
}
