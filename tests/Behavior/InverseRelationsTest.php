<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use ON\Data\Behavior\InverseRelations;
use ON\Data\Behavior\WriteBehaviorInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\RelationHook;
use ON\Data\ORM\Hook\RelationObservation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationUnlink;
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
			$observed[$change->getRecord()->getKey()->getValue()] = $change->getRelations()[0]::class;
		});

		self::assertTrue($session->flush());
		self::assertSame($disabled === null ? [5 => RelationUnlink::class, 6 => RelationLink::class] : [], $observed);
		self::assertSame(6, $session->recordStore->getCurrent($user)->get('companyId'));
		self::assertSame([['company_id' => 6]], $this->database->fetchAll('SELECT company_id FROM users WHERE id = 1'));
	}

	public function testSessionsCanOmitOrReplaceInverseObservationsWithoutChangingRuntimeDefaults(): void
	{
		$defaults = $this->runtime->getBehaviors();
		$cases = [
			[$defaults->without(InverseRelations::class), []],
			[$defaults->replace(InverseRelations::class, DestinationOnly::class), [6]],
			[null, [5, 6]],
		];

		foreach ($cases as $index => [$behaviors, $expected]) {
			$session = $this->runtime->session($this->registry, behaviors: $behaviors);
			$user = $session->load($this->registry->getCollection('users'), ['id' => $index + 1, 'companyId' => 5]);
			$session->relation($user, 'company')->set(6);
			$owners = [];
			$session->forCollection('companies')->on(PlanHook::Plan, static function (ChangeSet $change) use (&$owners): void {
				$owners[] = $change->getRecord()->getKey()->getValue();
			});

			self::assertTrue($session->flush());
			self::assertSame($expected, $owners);
			self::assertSame(6, $session->recordStore->getCurrent($user)->get('companyId'));
		}
	}

	public function testCustomObserverStillRunsWhenTheDefaultIsDisabled(): void
	{
		$session = $this->runtime->withoutBehaviors(InverseRelations::class)->session($this->registry);
		$user = $session->load($this->registry->getCollection('users'), ['id' => 1, 'companyId' => 5]);
		$session->relation($user, 'company')->set(6);
		$session->forCollection('users')->on(RelationHook::Planned, static function (RelationMutationInterface $mutation, RelationObservation $scope): void {
			$scope->observe(new RelationLink($mutation->getTargets()[0], 'users', $mutation->getOwner()));
		});
		$owners = [];
		$session->forCollection('companies')->on(PlanHook::Plan, static function (ChangeSet $change) use (&$owners): void {
			self::assertSame(Origin::Inferred, $change->origin);
			$owners[] = $change->getRecord()->getKey()->getValue();
		});

		self::assertTrue($session->flush());
		self::assertSame([6], $owners);
	}
}

final class DestinationOnly implements WriteBehaviorInterface
{
	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		if ($collection->getName() === 'users') {
			$hooks->on(RelationHook::Planned, static function (RelationMutationInterface $mutation, RelationObservation $scope): void {
				$scope->observe(new RelationLink($mutation->getTargets()[0], 'users', $mutation->getOwner()));
			});
		}
	}
}
