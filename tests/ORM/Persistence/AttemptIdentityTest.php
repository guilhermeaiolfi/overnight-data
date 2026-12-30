<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Sync\Synchronizer;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[RequiresPhpExtension('pdo_sqlite')]
final class AttemptIdentityTest extends TestCase
{
	public function testCreateRetriesWithTheCurrentDtoPrimaryKey(): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$users = $registry->getCollection('users');
		$dto = (object) ['id' => 1];
		$intent = $session->create($dto, $users);

		try {
			$session->flush();
			self::fail('Expected the duplicate primary key to fail.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString('UNIQUE constraint failed: users.id', $failure->getMessage());
		}
		self::assertFalse($intent->hasKey());

		$dto->id = 2;

		self::assertTrue($session->flush());
		self::assertSame(2, $intent->getKey()->getValue());
		self::assertSame([['id' => 1], ['id' => 2], ['id' => 3]], $database->fetchAll('SELECT id FROM users ORDER BY id'));
	}

	public function testCreateRejectsAnExplicitIdentityThatDisagreesWithTheDto(): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$intent = $session->create((object) ['id' => 1], $registry->getCollection('users'));

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Conflicting identity');
		$intent->identity(2);
	}

	public function testCreateRejectsADtoEditThatDisagreesWithItsExplicitIdentity(): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$dto = (object) ['id' => 2];
		$session->create($dto, $registry->getCollection('users'))->identity(2);
		$dto->id = 4;

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Conflicting identity');
		$session->flush();
	}

	public function testUpdateRejectsADtoPrimaryKeyEdit(): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$dto = (object) ['id' => 1];
		$session->update($dto, $registry->getCollection('users'));
		$dto->id = 2;

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Cannot modify primary key column');
		$session->flush();
	}

	public function testInversePlanningDeduplicatesAnUnloadedPreviousOwnerWithoutPublishingIt(): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$next = $session->load($companies, ['id' => 6, 'name' => 'New company']);
		foreach ([1, 3] as $id) {
			$user = $session->load($users, ['id' => $id, 'companyId' => 5]);
			$session->relation($user, 'company')->set($next);
		}
		$previousOwners = [];
		$veto = new RuntimeException('Planning vetoed');
		$session->forCollection($companies)->on(PlanHook::Plan, static function (ChangeSet $change) use (&$previousOwners, $veto): void {
			$owner = $change->getRecord();
			if ($owner?->getKey()?->getValue() !== 5) {
				return;
			}
			$previousOwners[] = $owner;
			self::assertCount(2, $change->getRelations());
			if (count($previousOwners) === 1) {
				throw $veto;
			}
		});

		try {
			$session->flush();
			self::fail('Expected the planning veto.');
		} catch (RuntimeException $failure) {
			self::assertSame($veto, $failure);
		}
		self::assertSame(1, $session->recordStore->query($companies)->count());
		self::assertNull($session->recordStore->find($companies->getKey(['id' => 5])));

		self::assertTrue($session->flush());
		self::assertCount(2, $previousOwners);
		self::assertNotSame($previousOwners[0], $previousOwners[1]);
		self::assertSame([['company_id' => 6], ['company_id' => 6]], $database->fetchAll('SELECT company_id FROM users ORDER BY id'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testFlatRelatedUpdatesShareARecordAndPublishItOnlyOnCommit(bool $alreadyLoaded): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$key = $companies->getKey(5);
		$known = $alreadyLoaded ? $session->load($companies, ['id' => 5, 'name' => 'Old company']) : null;
		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('id', $users, 'id'));
		$schema->insert(new FieldNode('companyName', $companies, 'name', sourcePath: ['company']));
		$session->update(['id' => 1, 'companyName' => 'First edit'], $schema)->update('company', 5);
		$session->update(['id' => 3, 'companyName' => 'Final edit'], $schema)->update('company', 5);
		$targets = [];
		$session->forCollection($companies)->on(PlanHook::Plan, static function (ChangeSet $change) use (&$targets): void {
			$targets[] = $change->getRecord();
		});

		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame($alreadyLoaded ? 1 : 0, $session->recordStore->query($companies)->count());
		self::assertSame($known, $session->recordStore->find($key));
		self::assertSame(['name' => 'Old company'], $database->fetchOne('SELECT name FROM companies WHERE id = 5'));

		self::assertTrue($session->flush());
		self::assertCount(2, $targets);
		self::assertInstanceOf(Record::class, $targets[1]);
		self::assertSame($targets[1]->getIdentity(), $session->recordStore->find($key)->getIdentity());
		if ($known !== null) {
			self::assertSame([$known, $known], $targets);
		} else {
			self::assertNotSame($targets[0], $targets[1]);
		}
		self::assertSame(1, $session->recordStore->query($companies)->count());
		self::assertSame('Final edit', $session->recordStore->find($key)->get('name'));
		self::assertSame(['name' => 'Final edit'], $database->fetchOne('SELECT name FROM companies WHERE id = 5'));
	}

	public function testInversePlanningReusesTheTargetOfAFlatUpdate(): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$user = $session->load($users, ['id' => 1, 'companyId' => 5]);
		$next = $session->load($companies, ['id' => 6, 'name' => 'New company']);
		$session->relation($user, 'company')->set($next);
		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('id', $users, 'id'));
		$schema->insert(new FieldNode('companyName', $companies, 'name', sourcePath: ['company']));
		$session->update(['id' => 3, 'companyName' => 'Renamed'], $schema)->update('company', 5);
		$targets = [];
		$session->forCollection($companies)->on(PlanHook::Plan, static function (ChangeSet $change) use (&$targets): void {
			$record = $change->getRecord();
			if ($record?->getKey()?->getValue() === 5) {
				$targets[] = $record;
			}
		});

		self::assertFalse($session->flush(forceRollback: true));
		self::assertCount(2, $targets);
		self::assertSame($targets[0], $targets[1]);
		self::assertSame([$next], $session->recordStore->query($companies)->getAll());

		self::assertTrue($session->flush());
		self::assertCount(4, $targets);
		self::assertSame($targets[2], $targets[3]);
		self::assertSame($targets[2]->getIdentity(), $session->recordStore->find($companies->getKey(['id' => 5]))->getIdentity());
		self::assertSame(['company_id' => 6], $database->fetchOne('SELECT company_id FROM users WHERE id = 1'));
		self::assertSame(['name' => 'Renamed'], $database->fetchOne('SELECT name FROM companies WHERE id = 5'));
	}

	public function testStandaloneSynchronizationDeduplicatesReferencesPerRun(): void
	{
		[$database, $registry] = $this->fixture();
		$session = new Session($database, $registry);
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('id', $users, 'id'));
		$schema->insert(new FieldNode('companyName', $companies, 'name', sourcePath: ['company']));
		$updates = [
			$session->update(['id' => 1, 'companyName' => 'First edit'], $schema)->update('company', 5),
			$session->update(['id' => 3, 'companyName' => 'Final edit'], $schema)->update('company', 5),
		];
		$synchronizer = new Synchronizer();

		$first = $synchronizer->synchronize($session->representations, $updates);
		$second = $synchronizer->synchronize($session->representations, $updates);

		self::assertCount(1, $first);
		self::assertCount(1, $second);
		self::assertInstanceOf(Record::class, $first[0]->getRecord());
		self::assertInstanceOf(Record::class, $second[0]->getRecord());
		self::assertNotSame($first[0]->getRecord(), $second[0]->getRecord());
		self::assertSame(0, $session->recordStore->query($companies)->count());
	}

	/** @return array{Database, Registry} */
	private function fixture(): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('companyId', 'int')->column('company_id')->nullable(true);
		$users->belongsTo('company', 'companies')->innerKey('companyId')->outerKey('id');
		$companies = $definitions->collection('companies')->primaryKey('id');
		$companies->field('id', 'int');
		$companies->field('name', 'string');
		$companies->hasMany('users', 'users')->innerKey('id')->outerKey('companyId');

		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE companies (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, company_id INTEGER REFERENCES companies (id))');
		$database->sql("INSERT INTO companies VALUES (5, 'Old company'), (6, 'New company')");
		$database->sql('INSERT INTO users VALUES (1, 5), (3, 5)');

		return [$database, $definitions->build()];
	}
}
