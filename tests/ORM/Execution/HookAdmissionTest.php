<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Hook\FlushStatus;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Record\Record;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class HookAdmissionTest extends TestCase
{
	/** @return iterable<string, array{string}> */
	public static function foreignWrites(): iterable
	{
		foreach (['add', 'replace', 'dependency', 'schedule', 'relation target'] as $mode) {
			yield $mode => [$mode];
		}
	}

	#[DataProvider('foreignWrites')]
	public function testRejectsForeignHookWritesAndRestoresBatch(string $mode): void
	{
		[$database, $registry, $session] = $this->fixture();
		$local = $registry->getCollection('notes');
		$foreign = self::registry('foreign_notes')->getCollection('notes');
		$inject = true;
		$enriched = [];
		$session->on(CommandHook::Enrich, static function (Command $command) use (&$enriched): void {
			$enriched[] = $command->getCollection()->getTable();
		});
		$session->on(PlanHook::Plan, static function (ChangeSet $source, Planning $plan) use ($mode, &$inject, $foreign): void {
			if (! $inject || ! in_array($mode, ['add', 'replace', 'dependency'], true)) {
				return;
			}
			$target = new Record($foreign);
			$command = Command::derived(ChangeOperation::Create, $target, $source);
			$command->values->set('id', 2);
			if ($mode === 'dependency') {
				$command->freeze();
			}
			match ($mode) {
				'add' => $plan->addCommand($command),
				'replace' => $plan->replacePrimaryCommand($source, $command),
				'dependency' => $plan->primaryCommandFor($source->getRecord())->after($command),
			};
		});
		$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($mode, &$inject, $foreign, $database): void {
			if (! $inject || ($mode !== 'schedule' && $mode !== 'relation target')) {
				return;
			}
			self::assertSame([['id' => 1]], $database->fetchAll('SELECT id FROM local_notes'));
			$target = new Record($foreign);
			$change = $mode === 'schedule'
				? ChangeSet::create($target)->set('id', 2)
				: ChangeSet::relational($outcome->command->getRecord());
			if ($mode === 'relation target') {
				$change->replace('children', [$target]);
			}
			$after->schedule($change);
		});
		$intent = $session->create(['id' => 1], $local);

		try {
			$session->flush();
			self::fail('Expected the Session to reject the foreign Registry.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('different Registry', $error->getMessage());
		}
		self::assertNotContains('foreign_notes', $enriched);
		self::assertFalse($intent->hasKey());
		self::assertSame([], $database->fetchAll('SELECT id FROM local_notes'));
		self::assertSame([], $database->fetchAll('SELECT id FROM foreign_notes'));

		$inject = false;
		self::assertTrue($session->flush());
		self::assertSame([['id' => 1]], $database->fetchAll('SELECT id FROM local_notes'));
	}

	public function testOrderingCannotInjectAnUnplannedCommandFromTheSameRegistry(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$notes = $registry->getCollection('notes');
		$session->on(PlanHook::Plan, static function (ChangeSet $change, Planning $plan) use ($notes): void {
			$unplanned = Command::fromChangeSet(ChangeSet::create(new Record($notes))->set('id', 2));
			$unplanned->freeze();
			$plan->primaryCommandFor($change->getRecord())->after($unplanned);
		});
		$session->create(['id' => 1], $notes);

		try {
			$session->flush();
			self::fail('An ordering dependency bypassed command admission.');
		} catch (LogicException $error) {
			self::assertStringContainsString('unplanned command', $error->getMessage());
		}
		self::assertSame([], $database->fetchAll('SELECT id FROM local_notes'));
	}

	public function testPlanningCannotSkipEnrichmentByFreezingACommand(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$notes = $registry->getCollection('notes');
		$session->on(PlanHook::Plan, static function (ChangeSet $change, Planning $plan): void {
			$plan->primaryCommandFor($change->getRecord())->freeze();
		});
		$session->on(CommandHook::Enrich, static function (Command $command): void {
			$command->values->set('parent_id', 8);
		});
		$session->create(['id' => 1], $notes);

		try {
			$session->flush();
			self::fail('The planned command skipped enrichment.');
		} catch (LogicException $error) {
			self::assertStringContainsString('frozen before enrichment', $error->getMessage());
		}
		self::assertSame([], $database->fetchAll('SELECT * FROM local_notes'));
	}

	public function testEnrichRunsInsideTransactionForEveryRound(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$notes = $registry->getCollection('notes');
		$seen = [];
		$session->on(PlanHook::Plan, static function (ChangeSet $change) use ($database, &$seen): void {
			$seen[] = ['plan', $change->values->get('id'), $database->connection()->isInTransaction()];
		});
		$session->on(CommandHook::Enrich, static function (Command $command) use ($database, &$seen): void {
			$seen[] = ['enrich', $command->values->get('id'), $database->connection()->isInTransaction(), $database->fetchAll('SELECT id FROM local_notes')];
		});
		$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($notes): void {
			if ($outcome->command->values->get('id') === 1) {
				$after->schedule(ChangeSet::create(new Record($notes))->set('id', 2));
			}
		});
		$session->create(['id' => 1], $notes);

		self::assertTrue($session->flush());
		self::assertSame([
			['plan', 1, false],
			['enrich', 1, true, []],
			['plan', 2, true],
			['enrich', 2, true, [['id' => 1]]],
		], $seen);
	}

	public function testBusyConnectionRejectsBeforeFlushHooksAndAllowsRetry(): void
	{
		[$database, $registry, $session] = $this->fixture();
		$calls = 0;
		$session->on(FlushHook::Before, static function () use (&$calls): void {
			++$calls;
		});
		$session->create(['id' => 1], $registry->getCollection('notes'));

		$database->transaction(static function () use ($database, $session, &$calls): void {
			$database->sql('INSERT INTO local_notes (id) VALUES (99)');

			try {
				$session->flush();
				self::fail('Expected flush to require an idle connection.');
			} catch (LogicException $error) {
				self::assertStringContainsString('idle connection', $error->getMessage());
			}
			self::assertSame(0, $calls);
			self::assertTrue($database->connection()->isInTransaction());
			self::assertSame([['id' => 99]], $database->fetchAll('SELECT id FROM local_notes'));
		});

		self::assertTrue($session->flush());
		self::assertSame(1, $calls);
		self::assertSame([['id' => 1], ['id' => 99]], $database->fetchAll('SELECT id FROM local_notes ORDER BY id'));
	}

	public function testEmptyFlushFinishesWithoutTransactionOrCommitHook(): void
	{
		[$database, , $session] = $this->fixture();
		$session->on(ReportHook::BeforeCommit, static fn () => self::fail('Empty flush reached BeforeCommit.'));
		$events = [];
		$session->on(FinishHook::Finished, static function (bool $committed, FlushStatus $status) use ($database, &$events): void {
			$events[] = [$committed, $status->getError(), $status->getOutcomes(), $database->connection()->isInTransaction()];
		});

		self::assertTrue($session->flush(forceRollback: true));
		self::assertSame([[false, null, [], false]], $events);
	}

	/** @return array{Database, Registry, Session} */
	private function fixture(): array
	{
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE local_notes (id INTEGER PRIMARY KEY, parent_id INTEGER)');
		$database->sql('CREATE TABLE foreign_notes (id INTEGER PRIMARY KEY, parent_id INTEGER)');
		$registry = self::registry('local_notes');

		return [$database, $registry, new Session($database, $registry)];
	}

	private static function registry(string $table): Registry
	{
		$definitions = new Definitions();
		$notes = $definitions->collection('notes')->table($table)->primaryKey('id');
		$notes->field('id', 'int');
		$notes->field('parent_id', 'int')->nullable(true);
		$notes->hasMany('children', 'notes')->innerKey('id')->outerKey('parent_id')->nullable(true);

		return $definitions->build();
	}
}
