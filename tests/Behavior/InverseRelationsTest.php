<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\InverseRelations;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Hook\RelationHook;
use ON\Data\ORM\Hook\RelationObservation;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Relation\Planning\RelationMutation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class InverseRelationsTest extends TestCase
{
	private Database $database;
	private Registry $registry;
	private DataRuntime $runtime;

	protected function setUp(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('companyId', 'int')->column('company_id')->nullable(true);
		$users->belongsTo('company', 'companies')->innerKey('companyId')->outerKey('id')->nullable(true);
		$companies = $definitions->collection('companies')->primaryKey('id');
		$companies->field('id', 'int');
		$companies->hasMany('users', 'users')->innerKey('id')->outerKey('companyId')->nullable(true);
		$this->registry = $definitions->build();

		$this->database = Database::sqliteMemory();
		$this->database->sql('CREATE TABLE companies (id INTEGER PRIMARY KEY)');
		$this->database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, company_id INTEGER REFERENCES companies (id))');
		$this->database->sql('INSERT INTO companies VALUES (5), (6)');
		$this->database->sql('INSERT INTO users VALUES (1, 5), (2, 5), (3, 5)');
		$this->runtime = DataRuntime::fromDatabase($this->database);
	}

	#[TestWith([null])]
	#[TestWith([[InverseRelations::class]])]
	#[TestWith([[]])]
	public function testDisablingObservationsPreservesTheWriteAndReconciliation(?array $disabled): void
	{
		$runtime = $disabled === null ? $this->runtime : $this->runtime->withoutBehaviors(...$disabled);
		$session = $runtime->session($this->registry);
		$user = $session->load($this->registry->getCollection('users'), ['id' => 1, 'companyId' => 5]);
		$session->relation($user, 'company')->set(6);
		$observed = [];
		$session->forCollection('companies')->on(PlanHook::Plan, static function (ChangeSet $change) use (&$observed): void {
			$observed[$change->getRecord()->getKey()->getValue()] = $change->getRelations()[0]->action;
		});

		self::assertTrue($session->flush());
		self::assertSame($disabled === null ? [5 => 'unlink', 6 => 'link'] : [], $observed);
		self::assertSame(6, $session->recordStore->getCurrent($user)->get('companyId'));
		self::assertSame([['company_id' => 6]], $this->database->fetchAll('SELECT company_id FROM users WHERE id = 1'));
	}

	public function testCustomObservationsAreScopedDeduplicatedAndRetainedOnCommandReplacement(): void
	{
		$session = $this->runtime->withoutBehaviors(InverseRelations::class)->session($this->registry);
		$user = $session->load($this->registry->getCollection('users'), ['id' => 1, 'companyId' => 5]);
		$session->relation($user, 'company')->set(6);
		$session->forCollection('users')->on(RelationHook::Planned, static function (RelationMutation $mutation, RelationObservation $scope) use (&$retained, $user): void {
			$retained = $scope;
			self::assertSame('company', $scope->getRelation()->getName());
			self::assertSame($user, $scope->getRecord());
			$company = $mutation->targets[0];
			$scope->observe($user, new RelationLink('company', 'link', $company));
			$scope->observe($company, new RelationLink('users', 'link', $user));
			$scope->observe($company, new RelationLink('users', 'link', $user));
		});
		$inferred = [];
		$session->on(PlanHook::Plan, static function (ChangeSet $change, Planning $scope) use (&$inferred): void {
			if ($change->origin !== Origin::Inferred) {
				return;
			}
			$inferred[] = $change;
			self::assertTrue($change->isFrozen());
			self::assertCount(1, $change->getRelations());
			$link = $change->getRelations()[0];
			self::assertSame(Origin::Inferred, $link->origin);
			self::assertSame('users', $link->relation);
			$primary = $scope->primaryCommandFor($link->target);
			$scope->replacePrimaryCommand($primary->source, Command::fromChangeSet($primary->source));
		});
		$commands = [];
		$session->on(CommandHook::Enrich, static function (Command $command) use (&$commands): void {
			$commands[] = $command->getObservedItems();
		});

		self::assertTrue($session->flush());
		self::assertCount(1, $inferred);
		self::assertSame([[$inferred[0], $inferred[0]->getRelations()[0]]], $commands);
		self::assertSame([['company_id' => 6]], $this->database->fetchAll('SELECT company_id FROM users WHERE id = 1'));
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Hook scope has expired');
		$retained->getRecord();
	}

	public function testInvalidObservationRejectsThePlanAndAllowsRetry(): void
	{
		$session = $this->runtime->session($this->registry);
		$user = $session->load($this->registry->getCollection('users'), ['id' => 1, 'companyId' => 5]);
		$session->relation($user, 'company')->set(6);
		$invalid = true;
		$session->on(RelationHook::Planned, static function (RelationMutation $mutation, RelationObservation $scope) use (&$invalid): void {
			if ($invalid) {
				$scope->observe($mutation->owner, new RelationLink('company', 'link', $mutation->owner));
			}
		});

		try {
			$session->flush();
			self::fail('Expected a user reported as a company to be rejected.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("Observation target does not belong to relation 'company'", $error->getMessage());
		}
		self::assertSame([['company_id' => 5]], $this->database->fetchAll('SELECT company_id FROM users WHERE id = 1'));
		$invalid = false;
		self::assertTrue($session->flush());
		self::assertSame(6, $session->recordStore->getCurrent($user)->get('companyId'));
	}

	public function testScheduledRoundObservesTheOwnerFromThePreviousWrite(): void
	{
		$session = $this->runtime->session($this->registry);
		$user = $session->load($this->registry->getCollection('users'), ['id' => 1, 'companyId' => 5]);
		$original = $session->load($this->registry->getCollection('companies'), ['id' => 5]);
		$session->relation($user, 'company')->set(6);
		$observed = [];
		$session->forCollection('companies')->on(PlanHook::Plan, static function (ChangeSet $change) use (&$observed): void {
			$observed[] = [$change->getRecord()->getKey()->getValue(), $change->getRelations()[0]->action];
		});
		$session->forCollection('users')->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($user, $original): void {
			if ($after->getCurrent($user)->get('companyId') === 6) {
				$change = ChangeSet::relational($user);
				$change->link('company', $original);
				$after->schedule($change);
			}
		});

		self::assertTrue($session->flush());
		self::assertSame([[5, 'unlink'], [6, 'link'], [6, 'unlink'], [5, 'link']], $observed);
		self::assertSame(5, $session->recordStore->getCurrent($user)->get('companyId'));
	}

	public function testCollectiveReplacementObservesOnlyKnownRemovedUsers(): void
	{
		$session = $this->runtime->session($this->registry);
		$company = $session->load($this->registry->getCollection('companies'), ['id' => 5]);
		$users = $this->registry->getCollection('users');
		$kept = $session->load($users, ['id' => 1, 'companyId' => 5]);
		$removed = $session->load($users, ['id' => 2, 'companyId' => 5]);
		$session->relation($company, 'users')->replace([$kept]);
		$targets = [];
		$session->forCollection('companies')->on(RelationHook::Planned, static function (RelationMutation $mutation, RelationObservation $scope) use (&$targets, $kept, $removed): void {
			$targets[] = $scope->getRecord()?->getKey()->getValue();
			$scope->observe($mutation->owner, new RelationLink('users', 'link', $kept));
			$scope->observe($mutation->owner, new RelationLink('users', 'unlink', $removed));
		});
		$inferred = [];
		$session->on(PlanHook::Plan, static function (ChangeSet $change) use (&$inferred): void {
			if ($change->origin === Origin::Inferred) {
				foreach ($change->getRelations() as $link) {
					$inferred[] = [$change->getRecord(), $link->relation, $link->action, $link->target];
				}
			}
		});

		self::assertTrue($session->flush());
		self::assertEqualsCanonicalizing([null, 1], $targets);
		self::assertSame([[$removed, 'company', 'unlink', $company]], $inferred);
		self::assertSame([['id' => 2], ['id' => 3]], $this->database->fetchAll('SELECT id FROM users WHERE company_id IS NULL ORDER BY id'));
	}
}
