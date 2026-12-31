<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorSet;
use ON\Data\Behavior\On;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Operation\Action;
use ON\Data\Operation\Execution;
use ON\Data\Operation\Middleware;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\OperationHook;
use ON\Data\Operation\Scoping;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\BeforeCommit;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\FlushStatus;
use ON\Data\ORM\Hook\OutcomeHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Record\Record;
use ON\Data\Support\SimpleContainer;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;

final class WriteBehaviorTest extends TestCase
{
	public function testRegistersOnlyParticipatingCollectionsAndReinstallsOnRetry(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE audits (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE lookup (id INTEGER PRIMARY KEY)');
		$db->sql('INSERT INTO lookup VALUES (42)');
		$definitions = $this->definitions();
		$definitions->collection('notes')->use(AttemptWriteBehavior::class, ['source' => 'definition']);
		$definitions->collection('lookup')->use(InternalLookupScope::class);
		$registry = $definitions->build();
		$notes = $registry->getCollection('notes');
		$audits = $registry->getCollection('audits');
		$lookup = $registry->getCollection('lookup');
		$trace = new stdClass();
		$trace->events = [];
		$trace->handlers = [];
		$trace->runtimes = [];
		$container = new SimpleContainer([
			AttemptWriteBehavior::class => static fn (): AttemptWriteBehavior => new AttemptWriteBehavior($trace),
			UnexpectedWriteBehavior::class => static fn () => throw new LogicException('Unused behavior was resolved.'),
		]);
		$behaviors = BehaviorSet::empty()
			->forCollection($notes, AttemptWriteBehavior::class, ['source' => 'runtime override'])
			->forCollection($audits, AttemptWriteBehavior::class, ['source' => 'runtime'])
			->forCollection('unused', UnexpectedWriteBehavior::class);
		$user = (object) ['id' => 7];
		$gateway = ConversionGateway::createDefault();
		$session = new Session($db, execution: new Execution($container, user: $user, behaviors: $behaviors), gateway: $gateway);
		self::assertSame([], $session->query($lookup)->fetchAll());
		$session->forCollection($notes)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($audits): void {
			if ($outcome->command->values->get('id') !== 1) {
				return;
			}
			$after->schedule(ChangeSet::create(new Record($audits))->set(['id' => 3]));
		});
		$session->forCollection($notes)->on(ReportHook::BeforeCommit, static function () use ($trace): void {
			$trace->events[] = 'existing notes';
		});
		$session->on(ReportHook::BeforeCommit, static function () use ($trace): void {
			$trace->events[] = 'existing session';
		});
		$session->create(['id' => 1], $notes);
		$session->create(['id' => 2], $notes);

		$expected = [
			'existing notes',
			['notes', 'runtime override', $user, [42], [1, 2]],
			['audits', 'runtime', $user, [42], [3]],
			'existing session',
		];
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([], $db->table('notes')->select('id')->fetchAll());
		self::assertSame([], $db->table('audits')->select('id')->fetchAll());
		self::assertSame([...$expected, ['rollback', 'notes'], ['rollback', 'audits']], $trace->events);

		$trace->events = [];
		self::assertTrue($session->flush());
		self::assertSame($expected, $trace->events);
		self::assertNotSame($trace->handlers[0], $trace->handlers[1]);
		self::assertNotSame($trace->handlers[2], $trace->handlers[3]);
		self::assertNotSame($trace->handlers[0], $trace->handlers[2]);
		self::assertSame([1, 2], array_column($db->table('notes')->select('id')->fetchAll(), 'id'));
		self::assertSame([3], array_column($db->table('audits')->select('id')->fetchAll(), 'id'));
		self::assertSame($trace->runtimes[0], $trace->runtimes[1]);
		self::assertSame($trace->runtimes[2], $trace->runtimes[3]);
		self::assertNotSame($trace->runtimes[0], $trace->runtimes[2]);
		self::assertSame($gateway, $trace->runtimes[2]->getGateway());
	}

	#[TestWith([null])]
	#[TestWith([[UnexpectedWriteBehavior::class]])]
	public function testDisabledWriteBehaviorDoesNotRegister(?array $disabled): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
		$definitions = $this->definitions();
		$definitions->collection('notes')->use(UnexpectedWriteBehavior::class);
		$notes = $definitions->build()->getCollection('notes');
		$container = new SimpleContainer();
		$session = new Session($db, execution: new Execution($container, disabled: $disabled));
		$session->create(['id' => 1], $notes);

		self::assertTrue($session->flush());
		self::assertSame([1], array_column($db->table('notes')->select('id')->fetchAll(), 'id'));
	}

	public function testReadMiddlewareCanCoexistWithWrites(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
		$definitions = $this->definitions();
		$middleware = new ReadMiddleware();
		$container = new SimpleContainer([ReadMiddleware::class => $middleware]);
		$definitions->collection('notes')->use(ReadMiddleware::class);
		$notes = $definitions->build()->getCollection('notes');
		$session = new Session($db, container: $container);
		$session->create(['id' => 1], $notes);

		self::assertTrue($session->flush());
		self::assertSame(0, $middleware->reads);
		self::assertSame([['id' => 1]], $session->query($notes)->fetchAll());
		self::assertSame(1, $middleware->reads);
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testScopeOnlyBehaviorFiltersReadsAndBulkWrites(bool $runtime): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY)');
		$db->sql('INSERT INTO notes VALUES (1), (2)');
		$definitions = $this->definitions();
		if (! $runtime) {
			$definitions->collection('notes')->use(NoteScope::class);
		}
		$registry = $definitions->build();
		$notes = $registry->getCollection('notes');
		$container = new SimpleContainer();
		$execution = null;
		if ($runtime) {
			$execution = new Execution($container, behaviors: BehaviorSet::empty()->forCollection($notes, NoteScope::class));
		}
		$session = new Session($db, $registry, container: $container, execution: $execution);

		self::assertSame($container, $session->container);
		self::assertSame([2], array_column($session->query($notes)->fetchAll(), 'id'));
		$session->bulk($notes)->all()->delete();
		self::assertTrue($session->flush());
		self::assertSame([2], array_column($db->table('notes')->select('id')->fetchAll(), 'id'));
	}

	private function definitions(): Definitions
	{
		$definitions = new Definitions();
		foreach (['notes', 'audits', 'lookup', 'unused'] as $name) {
			$definitions->collection($name)->primaryKey('id')->field('id', 'int');
		}

		return $definitions;
	}
}

final class AttemptWriteBehavior extends Behavior
{
	public function __construct(private readonly ?stdClass $trace = null)
	{
	}

	#[On(ReportHook::BeforeCommit)]
	public function report(array $outcomes, BeforeCommit $scope): void
	{
		$collection = $scope->getCollection();
		$runtime = $scope->getRuntime();
		$this->trace->runtimes[] = $runtime;
		$this->trace->handlers[] = $this;
		$lookup = $collection->getRegistry()->getCollection('lookup');
		$this->trace->events[] = [
			$collection->getName(), $scope->getOptions()['source'], $scope->getUser(),
			array_column($runtime->query($lookup)->fetchAll(), 'id'),
			array_column($runtime->query($collection)->fetchAll(), 'id'),
		];
	}

	#[On(OutcomeHook::RolledBack)]
	public function rollback(mixed $error, FlushStatus $scope): void
	{
		$this->trace->events[] = ['rollback', $scope->getCollection()->getName()];
	}
}

final class ReadMiddleware extends Behavior
{
	public int $reads = 0;

	#[On(OperationHook::Handle)]
	public function handle(OperationContext $context, Middleware $scope): mixed
	{
		$this->reads++;

		return $scope->next();
	}
}

final class UnexpectedWriteBehavior extends Behavior
{
	#[On(CommandHook::Enrich)]
	public function fail(Command $command, Enrichment $scope): void
	{
		throw new LogicException('Unexpected write hook registration.');
	}
}

final class NoteScope extends Behavior
{
	#[On(OperationHook::Scope)]
	public function filter(CollectionInterface $collection, Scoping $scope): ?Scope
	{
		$context = $scope->getOperation();
		if ($context === null) {
			return null;
		}

		$id = $context->permission === Action::Delete ? 1 : 2;

		return new Scope('note', static fn (FieldSourceInterface $row) => $row->field('id')->eq($id), required: true);
	}
}

final class InternalLookupScope extends Behavior
{
	#[On(OperationHook::Scope)]
	public function filter(CollectionInterface $collection, Scoping $scope): ?Scope
	{
		$context = $scope->getOperation();
		if ($context === null) {
			return null;
		}

		return new Scope('hidden lookup', static fn (FieldSourceInterface $row) => $row->field('id')->eq(0), required: true);
	}
}
