<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\Action;
use ON\Data\Operation\Execution;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class LegacyWriteBehaviorTest extends TestCase
{
	#[TestWith(['collection'])]
	#[TestWith(['collection', true])]
	#[TestWith(['runtime collection'])]
	#[TestWith(['registry'])]
	#[TestWith(['runtime registry'])]
	public function testActiveLegacyWriteRegistrationsRejectPhysicalDeletes(string $registration, bool $bulk = false): void
	{
		$database = $this->database();
		$definitions = $this->definitions();
		$services = new SimpleServiceResolver();
		$behaviors = new BehaviorResolver($services);
		$class = LegacySoftDeletes::class;
		if ($registration === 'collection') {
			$definitions->collection('notes')->use($class);
		} elseif ($registration === 'runtime collection') {
			$behaviors->registerForCollection('notes', $class);
		} else {
			$class = LegacyRegistryTransform::class;
			if ($registration === 'registry') {
				$definitions->use($class);
			} else {
				$behaviors->registerForRegistry($class);
			}
		}
		$registry = $definitions->build();
		$notes = $registry->getCollection('notes');
		$execution = $registration === 'collection' ? null : new Execution($services, behaviors: $behaviors);
		$session = new Session($database, $registry, execution: $execution);

		$database->sql("CREATE TRIGGER reject_physical_delete BEFORE DELETE ON notes BEGIN SELECT RAISE(ABORT, 'physical delete attempted'); END");
		if ($bulk) {
			$session->bulk($notes)->all()->delete();
		} else {
			$session->delete($session->identify($notes, 1));
		}
		$this->assertBlocked($session, 'notes', $class);
		self::assertCount(2, $database->table('notes')->select('id')->fetchAll());
	}

	#[TestWith([null])]
	#[TestWith([[LegacySoftDeletes::class]])]
	public function testDisabledRuntimeBehaviorAllowsBulkDelete(?array $disabled): void
	{
		$database = $this->database();
		$registry = $this->definitions()->build();
		$services = new SimpleServiceResolver();
		$behaviors = (new BehaviorResolver($services))->registerForCollection('notes', LegacySoftDeletes::class);
		$session = new Session($database, $registry, execution: new Execution($services, disabled: $disabled, behaviors: $behaviors));

		$session->bulk($registry->getCollection('notes'))->all()->delete();
		self::assertTrue($session->flush());
		self::assertSame([], $database->table('notes')->select('id')->fetchAll());
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testScopeOnlyBehaviorStillFiltersReadsAndBulkWrites(bool $direct): void
	{
		$database = $this->database();
		$definitions = $this->definitions();
		if ($direct) {
			$definitions->collection('notes')->use(LegacyNoteScope::class);
		}
		$registry = $definitions->build();
		$notes = $registry->getCollection('notes');
		$services = new SimpleServiceResolver();
		$behaviors = (new BehaviorResolver($services))->registerForCollection($notes, LegacyNoteScope::class);
		$execution = $direct ? null : new Execution($services, behaviors: $behaviors);
		$session = new Session($database, $registry, services: $services, execution: $execution);

		self::assertSame($services, $session->services);
		self::assertSame([2], array_column($session->query($notes)->fetchAll(), 'id'));
		$session->bulk($notes)->all()->delete();
		self::assertTrue($session->flush());
		self::assertSame([2], array_column($database->table('notes')->select('id')->fetchAll(), 'id'));
	}

	public function testHookScheduledWriteCannotBypassGuardAndFlushRollsBack(): void
	{
		$database = $this->database();
		$definitions = $this->definitions();
		$definitions->collection('archived_notes')->primaryKey('id')->field('id', 'int');
		$definitions->collection('archived_notes')->use(LegacySoftDeletes::class);
		$registry = $definitions->build();
		$notes = $registry->getCollection('notes');
		$archived = $registry->getCollection('archived_notes');
		$session = new Session($database, $registry);
		$session->forCollection($notes)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($archived): void {
			$after->schedule(ChangeSet::create(new Record($archived))->set(['id' => 3]));
		});

		$session->bulk($notes)->all()->delete();
		$this->assertBlocked($session, 'archived_notes', LegacySoftDeletes::class);
		self::assertCount(2, $database->table('notes')->select('id')->fetchAll());
	}

	public function testNestedWriteChecksTheChildCollection(): void
	{
		$database = $this->database();
		$database->sql('CREATE TABLE archived_notes (id INTEGER PRIMARY KEY, note_id INTEGER NOT NULL, deleted_at TEXT)');
		$definitions = $this->definitions();
		$definitions->collection('notes')->hasMany('archives', 'archived_notes')->innerKey('id')->outerKey('note_id')->exclusive(true);
		$archivedNotes = $definitions->collection('archived_notes')->primaryKey('id')->use(LegacySoftDeletes::class);
		$archivedNotes->field('id', 'int');
		$archivedNotes->field('note_id', 'int');
		$registry = $definitions->build();
		$notes = $registry->getCollection('notes');
		$session = new Session($database, $registry);
		$query = new SelectQuery($notes);
		$query->select($query->field('id'));
		$query->relation('archives')->select('id');
		$session->update((object) ['id' => 1, 'archives' => [(object) []]], $query->getRepresentationSchema())->identity(1);

		$this->assertBlocked($session, 'archived_notes', LegacySoftDeletes::class);
		self::assertSame([], $database->table('archived_notes')->select('id')->fetchAll());
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testAllCollectionsInRoundAreCheckedBeforeFirstWrite(bool $scheduled): void
	{
		$database = $this->database();
		$definitions = $this->definitions();
		$definitions->collection('archived_notes')->primaryKey('id')->field('id', 'int');
		$definitions->collection('archived_notes')->use(LegacySoftDeletes::class);
		$registry = $definitions->build();
		$notes = $registry->getCollection('notes');
		$archived = $registry->getCollection('archived_notes');
		$session = new Session($database, $registry);

		if ($scheduled) {
			$database->sql("CREATE TRIGGER reject_first_write BEFORE INSERT ON notes BEGIN SELECT RAISE(ABORT, 'first write attempted'); END");
			$session->forCollection($notes)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($notes, $archived): void {
				$after->schedule(ChangeSet::create(new Record($notes))->set(['id' => 3]));
				$after->schedule(ChangeSet::create(new Record($archived))->set(['id' => 3]));
			});
		} else {
			$database->sql("CREATE TRIGGER reject_first_write BEFORE DELETE ON notes BEGIN SELECT RAISE(ABORT, 'first write attempted'); END");
		}

		$session->bulk($notes)->all()->delete();
		if (! $scheduled) {
			$session->bulk($archived)->all()->delete();
		}

		$this->assertBlocked($session, 'archived_notes', LegacySoftDeletes::class);
		self::assertCount(2, $database->table('notes')->select('id')->fetchAll());
	}

	private function assertBlocked(Session $session, string $collection, string $behavior): void
	{
		try {
			$session->flush();
			self::fail('Expected the legacy write behavior to block the flush.');
		} catch (LogicException $failure) {
			self::assertStringContainsString("'{$collection}'", $failure->getMessage());
			self::assertStringContainsString($behavior . '::', $failure->getMessage());
		}
	}

	private function definitions(): Definitions
	{
		$definitions = new Definitions();
		$notes = $definitions->collection('notes')->primaryKey('id');
		$notes->field('id', 'int');
		$notes->field('deleted_at', 'datetime')->nullable(true);

		return $definitions;
	}

	private function database(): Database
	{
		$database = Database::sqliteMemory();
		$database->connection()->execute('CREATE TABLE notes (id INTEGER PRIMARY KEY, deleted_at TEXT)');
		$database->connection()->execute('INSERT INTO notes (id) VALUES (1), (2)');

		return $database;
	}
}

final class LegacySoftDeletes extends Behavior
{
	public function transform(): void
	{
	}
}

final class LegacyRegistryTransform extends RegistryBehavior
{
	public function transform(): void
	{
	}
}

final class LegacyNoteScope extends Behavior
{
	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): Scope
	{
		$id = $context->permission === Action::Delete ? 1 : 2;

		return new Scope('note', static fn (FieldSourceInterface $row) => $row->field('id')->eq($id), required: true);
	}
}
