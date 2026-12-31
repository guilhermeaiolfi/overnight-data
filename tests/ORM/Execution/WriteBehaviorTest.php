<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use Closure;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\WriteBehaviorInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Operation\Action;
use ON\Data\Operation\Execution;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Hook\OutcomeHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Record\Record;
use ON\Data\Support\SimpleServiceResolver;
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
		$services = new SimpleServiceResolver([
			AttemptWriteBehavior::class => static fn (): AttemptWriteBehavior => new AttemptWriteBehavior($trace),
			UnexpectedWriteBehavior::class => static fn () => throw new LogicException('Unused behavior was resolved.'),
		]);
		$behaviors = (new BehaviorResolver($services))
			->registerForCollection($notes, AttemptWriteBehavior::class, ['source' => 'runtime override'])
			->registerForCollection($audits, AttemptWriteBehavior::class, ['source' => 'runtime'])
			->registerForCollection('unused', UnexpectedWriteBehavior::class);
		$user = (object) ['id' => 7];
		$gateway = ConversionGateway::createDefault();
		$session = new Session($db, execution: new Execution($services, user: $user, behaviors: $behaviors), gateway: $gateway);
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
			['register', 'notes', 'runtime override', $user],
			['register', 'audits', 'runtime', $user],
			'existing notes',
			['notes', [42], [1, 2]],
			['audits', [42], [3]],
			'existing session',
		];
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([], $db->table('notes')->select('id')->fetchAll());
		self::assertSame([], $db->table('audits')->select('id')->fetchAll());
		self::assertSame([...$expected, ['rollback', 'notes'], ['rollback', 'audits']], $trace->events);

		$trace->events = [];
		self::assertTrue($session->flush());
		self::assertSame($expected, $trace->events);
		self::assertSame($trace->handlers[0], $trace->handlers[1]);
		self::assertSame($trace->handlers[2], $trace->handlers[3]);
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
		$services = new SimpleServiceResolver();
		$session = new Session($db, execution: new Execution($services, disabled: $disabled));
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
		$services = new SimpleServiceResolver([ReadMiddleware::class => $middleware]);
		$definitions->collection('notes')->use(ReadMiddleware::class);
		$notes = $definitions->build($services)->getCollection('notes');
		$session = new Session($db, services: $services);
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
		$services = new SimpleServiceResolver();
		$execution = null;
		if ($runtime) {
			$execution = new Execution($services);
			$execution->behaviors->registerForCollection($notes, NoteScope::class);
		}
		$session = new Session($db, $registry, services: $services, execution: $execution);

		self::assertSame($services, $session->services);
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

final class AttemptWriteBehavior extends Behavior implements WriteBehaviorInterface
{
	public function __construct(private readonly ?stdClass $trace = null)
	{
	}

	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$trace = $this->trace;
		$name = $collection->getName();
		$trace->events[] = ['register', $name, $options['source'], $user];
		$trace->runtimes[] = $runtime;
		$trace->handlers[] = $this;
		$lookup = $collection->getRegistry()->getCollection('lookup');
		$hooks->on(ReportHook::BeforeCommit, static function () use ($trace, $name, $runtime, $lookup, $collection): void {
			$trace->events[] = [
				$name,
				array_column($runtime->query($lookup)->fetchAll(), 'id'),
				array_column($runtime->query($collection)->fetchAll(), 'id'),
			];
		});
		$hooks->on(OutcomeHook::RolledBack, static function () use ($trace, $name): void {
			$trace->events[] = ['rollback', $name];
		});
	}
}

final class ReadMiddleware extends Behavior
{
	public int $reads = 0;

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		$this->reads++;

		return $next();
	}
}

final class UnexpectedWriteBehavior extends Behavior implements WriteBehaviorInterface
{
	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		throw new LogicException('Unexpected write hook registration.');
	}
}

final class NoteScope extends Behavior
{
	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): Scope
	{
		$id = $context->permission === Action::Delete ? 1 : 2;

		return new Scope('note', static fn (FieldSourceInterface $row) => $row->field('id')->eq($id), required: true);
	}
}

final class InternalLookupScope extends Behavior
{
	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): Scope
	{
		return new Scope('hidden lookup', static fn (FieldSourceInterface $row) => $row->field('id')->eq(0), required: true);
	}
}
