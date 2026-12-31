<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use InvalidArgumentException;
use LogicException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\MorphToRelation;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Hook\RelationHook;
use ON\Data\ORM\Hook\RelationObservation;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\ORM\Write\RelationUnlink;
use ON\Data\Query\SelectQuery;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[RequiresPhpExtension('pdo_sqlite')]
final class RelationObservationTest extends TestCase
{
	private Database $database;
	private Registry $registry;
	private DataRuntime $runtime;

	protected function setUp(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('kind', 'string')->nullable(true);
		$users->relation('subject', MorphToRelation::class)->discriminator('kind')->innerKey('companyId')->targets(['company' => 'companies']);
		$users->field('companyId', 'int')->column('company_id')->nullable(true);
		$users->belongsTo('company', 'companies')->innerKey('companyId')->outerKey('id')->nullable(true);
		$companies = $definitions->collection('companies')->primaryKey('id');
		$companies->field('id', 'int');
		$companies->hasMany('users', 'users')->innerKey('id')->outerKey('companyId')->nullable(true);
		$this->registry = $definitions->build();

		$this->database = Database::sqliteMemory();
		$this->database->sql('CREATE TABLE companies (id INTEGER PRIMARY KEY)');
		$this->database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, kind TEXT, company_id INTEGER REFERENCES companies (id))');
		$this->database->sql('INSERT INTO companies VALUES (5), (6)');
		$this->database->sql('INSERT INTO users (id, company_id) VALUES (1, 5), (2, 5), (3, 5)');
		$this->runtime = DataRuntime::fromDatabase($this->database);
	}

	public function testUnlinkAndNestedCreateInOneFlush(): void
	{
		$session = $this->runtime->session($this->registry);
		$companies = $this->registry->getCollection('companies');
		$query = new SelectQuery($companies);
		$query->select($query->field('id'));
		$query->relation('users')->select('id', 'kind');
		$company = (object) ['id' => 6, 'users' => [(object) ['kind' => 'company']]];
		$session->update($company, $query->getRepresentationSchema())->identity(6);
		$session->relation($session->identify($companies, 5), 'users')->detach(1);

		self::assertTrue($session->flush());
		self::assertSame(
			[['id' => 1, 'company_id' => null], ['id' => 4, 'company_id' => 6]],
			$this->database->fetchAll('SELECT id, company_id FROM users WHERE id IN (1, 4) ORDER BY id')
		);
	}

	public function testAnEndpointCannotBeUsedAsAnOccurrence(): void
	{
		$session = $this->runtime->session($this->registry);
		$user = $session->load($this->registry->getCollection('users'), ['id' => 1, 'companyId' => 5]);
		$session->relation($user, 'company')->set(6);
		$session->on(RelationHook::Planned, static function (RelationMutationInterface $mutation, RelationObservation $scope): void {
			$company = $mutation->getTargets()[0];
			$scope->observe(new RelationUnlink($mutation->getOwner(), 'company', $company, occurrence: $company));
		});

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Invalid occurrence');
		$session->flush();
	}

	public function testRelationMetadataSurvivesReplacementAndExpiresOnRetry(): void
	{
		$session = $this->runtime->session($this->registry);
		$user = $session->load($this->registry->getCollection('users'), ['id' => 1, 'companyId' => 5, 'kind' => 'company']);
		$session->relation($user, 'company')->set(6);
		$attempts = 0;
		$session->on(RelationHook::Planned, static function (RelationMutationInterface $mutation, RelationObservation $scope) use (&$attempts): void {
			self::assertSame('unset', $scope->getMetadata('audit.move', 'unset', subject: $mutation));
			$scope->metadata('audit.move', ++$attempts, subject: $mutation);
		});
		$session->forCollection('companies')->on(PlanHook::Plan, static function (ChangeSet $change, Planning $scope) use ($user): void {
			if ($change->getRecord()->getKey()->getValue() !== 6) {
				return;
			}
			$primary = $scope->primaryCommandFor($user);
			$scope->metadata('audit.reason', 'transfer', subject: $primary);
			$scope->metadata('audit.note', null, subject: $primary->source);
			$scope->metadata('audit.label', 'old', subject: $primary);
			$replacement = Command::fromChangeSet($primary->source);
			$scope->metadata('audit.label', 'new', subject: $replacement);
			$scope->replacePrimaryCommand($primary->source, $replacement);
		});
		$seen = [];
		$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $scope) use (&$seen): void {
			$command = $outcome->command;
			[$mutation] = $scope->getMutations($command);
			self::assertSame('transfer', $scope->getMetadata('audit.reason', subject: $command));
			self::assertSame('new', $scope->getMetadata('audit.label', subject: $command));
			self::assertNull($scope->getMetadata('audit.note', 'unset', subject: $command->source));
			$seen[] = $scope->getMetadata('audit.move', subject: $mutation);
			if (count($seen) === 1) {
				throw new RuntimeException('retry');
			}
		});

		try {
			$session->flush();
			self::fail('The first attempt should roll back.');
		} catch (RuntimeException $failure) {
			self::assertSame('retry', $failure->getMessage());
		}
		self::assertTrue($session->flush());
		self::assertSame([1, 2], $seen);
	}

	public function testCustomObservationsAreScopedDeduplicatedAndRetainedOnCommandReplacement(): void
	{
		$session = $this->runtime->session($this->registry);
		$user = $session->load($this->registry->getCollection('users'), ['id' => 1, 'companyId' => 5, 'kind' => 'company']);
		$session->relation($user, 'company')->set(6);
		$session->forCollection('users')->on(RelationHook::Planned, static function (RelationMutationInterface $mutation, RelationObservation $scope) use (&$retained, $user): void {
			$retained = $scope;
			self::assertSame('company', $scope->getRelation()->getName());
			self::assertSame($user, $scope->getRecord());
			$company = $mutation->getTargets()[0];
			$scope->observe(new RelationLink($user, 'company', $company));
			$scope->observe(new RelationLink($user, 'subject', $company));
			$scope->observe(new RelationLink($user, 'subject', $company));
		});
		$inferred = [];
		$session->on(PlanHook::Plan, static function (ChangeSet $change, Planning $scope) use (&$inferred): void {
			if ($change->origin !== Origin::Inferred || $change->getRecord()->collection->getName() !== 'users') {
				return;
			}
			$inferred[] = $change;
			self::assertTrue($change->isFrozen());
			self::assertCount(1, $change->getRelations());
			$link = $change->getRelations()[0];
			self::assertSame(Origin::Inferred, $link->origin);
			self::assertSame('subject', $link->relation);
			$primary = $scope->primaryCommandFor($link->owner);
			$scope->replacePrimaryCommand($primary->source, Command::fromChangeSet($primary->source));
		});
		$commands = [];
		$session->on(CommandHook::Enrich, static function (Command $command) use (&$commands): void {
			$commands[] = $command->getObservedItems();
		});

		self::assertTrue($session->flush());
		self::assertCount(1, $inferred);
		self::assertCount(1, $commands);
		self::assertCount(6, $commands[0]);
		self::assertContains($inferred[0], $commands[0]);
		self::assertContains($inferred[0]->getRelations()[0], $commands[0]);
		self::assertSame([['company_id' => 6]], $this->database->fetchAll('SELECT company_id FROM users WHERE id = 1'));
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Hook scope has expired');
		$retained->getRecord();
	}

	public function testInvalidObservationRejectsThePlanAndAllowsRetry(): void
	{
		$session = $this->runtime->session($this->registry);
		$user = $session->load($this->registry->getCollection('users'), ['id' => 1, 'companyId' => 5, 'kind' => 'company']);
		$session->relation($user, 'company')->set(6);
		$invalid = true;
		$session->on(RelationHook::Planned, static function (RelationMutationInterface $mutation, RelationObservation $scope) use (&$invalid): void {
			if ($invalid) {
				$scope->observe(new RelationLink($mutation->getOwner(), 'company', $mutation->getOwner()));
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
		$user = $session->load($this->registry->getCollection('users'), ['id' => 1, 'companyId' => 5, 'kind' => 'company']);
		$original = $session->load($this->registry->getCollection('companies'), ['id' => 5]);
		$session->relation($user, 'company')->set(6);
		$session->on(RelationHook::Planned, static function (RelationMutationInterface $mutation, RelationObservation $scope): void {
			if ($scope->getMetadata('round') === 'scheduled') {
				$scope->metadata('round', 'observed');
			}
		});
		$observed = [];
		$session->forCollection('companies')->on(PlanHook::Plan, static function (ChangeSet $change) use (&$observed): void {
			$observed[] = [$change->getRecord()->getKey()->getValue(), $change->getRelations()[0]::class];
		});
		$session->forCollection('users')->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($user, $original): void {
			if ($after->getCurrent($user)->get('companyId') === 6) {
				$change = ChangeSet::relational($user);
				$next = $change->link('company', $original);
				$after->metadata('round', 2, subject: $next);
				$after->metadata('round', 'scheduled');
				$after->schedule($change);
			} else {
				[$next] = $after->getMutations($outcome->command);
				self::assertSame(2, $after->getMetadata('round', subject: $next));
				self::assertSame('observed', $after->getMetadata('round'));
			}
		});

		self::assertTrue($session->flush());
		self::assertSame([[5, RelationUnlink::class], [6, RelationLink::class], [6, RelationUnlink::class], [5, RelationLink::class]], $observed);
		self::assertSame(5, $session->recordStore->getCurrent($user)->get('companyId'));
	}

	public function testCollectiveReplacementObservesOnlyKnownRemovedUsers(): void
	{
		$session = $this->runtime->session($this->registry);
		$company = $session->load($this->registry->getCollection('companies'), ['id' => 5]);
		$users = $this->registry->getCollection('users');
		$kept = $session->load($users, ['id' => 1, 'companyId' => 5, 'kind' => 'company']);
		$removed = $session->load($users, ['id' => 2, 'companyId' => 5]);
		$session->relation($company, 'users')->replace([$kept]);
		$targets = [];
		$session->forCollection('companies')->on(RelationHook::Planned, static function (RelationMutationInterface $mutation, RelationObservation $scope) use (&$targets, $kept, $removed): void {
			$targets[] = [$mutation::class, $scope->getRecord()?->getKey()->getValue()];
			$scope->observe(new RelationLink($mutation->getOwner(), 'users', $kept));
			$scope->observe(new RelationUnlink($mutation->getOwner(), 'users', $removed));
		});
		$inferred = [];
		$session->on(PlanHook::Plan, static function (ChangeSet $change) use (&$inferred): void {
			if ($change->origin === Origin::Inferred) {
				foreach ($change->getRelations() as $link) {
					$inferred[] = [$change->getRecord(), $link->relation, $link::class, $link->target];
				}
			}
		});

		self::assertTrue($session->flush());
		self::assertSame([[RelationReplace::class, null], [RelationLink::class, 1]], $targets);
		self::assertSame([[$removed, 'company', RelationUnlink::class, $company]], $inferred);
		self::assertSame([['id' => 2], ['id' => 3]], $this->database->fetchAll('SELECT id FROM users WHERE company_id IS NULL ORDER BY id'));
	}
}
