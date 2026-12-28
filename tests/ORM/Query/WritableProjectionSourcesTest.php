<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Query;

use InvalidArgumentException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Representation\TrackedRepresentation;
use ON\Data\Query\Relation\RelationOutputProcessor;
use ON\Data\Query\Relation\RootLoadBranch;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationFieldRole;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use WeakMap;

final class WritableProjectionSourcesTest extends TestCase
{
	public function testAdoptionChecksEveryAvailablePartOfAnExplicitCompositeKey(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('tenant', 'id');
		$items->field('tenant', 'int')->column('tenant_id');
		$items->field('id', 'int');
		$items->field('title', 'string');
		$registry = $definitions->build();
		$items = $registry->getCollection('items');
		$key = $items->getKey(['id' => 2, 'tenant' => 1]);
		$partial = new RepresentationSchema($items);
		$partial->insert(new FieldNode('owner', $items, 'tenant'));
		$partial->insert(new FieldNode('title', $items, 'title'));
		$complete = new RepresentationSchema($items);
		$complete->insert(new FieldNode('itemId', $items, 'id'));
		$complete->insert(new FieldNode('owner', $items, 'tenant'));
		$complete->insert(new FieldNode('tenantAlias', $items, 'tenant'));
		$complete->insert(new FieldNode('title', $items, 'title'));

		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE items (tenant_id INTEGER, id INTEGER, title TEXT, PRIMARY KEY (tenant_id, id))');
		$db->exec("INSERT INTO items VALUES (1, 2, 'A'), (9, 2, 'B')");
		$session = $db->database->session($registry);
		foreach ([
			[$session->defaultSchemaFor($items), ['tenant' => 9]],
			[$session->defaultSchemaFor($items), ['id' => 3]],
			[$partial, ['owner' => 9]],
			[$complete, ['tenantAlias' => 9]],
			[$complete, ['itemId' => 2, 'owner' => 1, 'tenantAlias' => 9]],
		] as [$schema, $properties]) {
			$dto = (object) ($properties + ['title' => 'original']);

			try {
				$session->adopt($dto, $schema, $key);
				self::fail('Adoption accepted a conflicting part of the explicit key.');
			} catch (InvalidArgumentException $error) {
				self::assertStringContainsString('Conflicting identity', $error->getMessage());
			}
			self::assertNull($session->representations->trackedOf($dto));
			self::assertNull($session->records()->find($key));
			$dto->title = 'would overwrite';
			$session->flush();
			self::assertSame([['title' => 'A'], ['title' => 'B']], $db->sql->fetchAll('SELECT title FROM items ORDER BY tenant_id'));
		}

		foreach ([
			[$complete, ['itemId' => 2, 'owner' => 1]],
			[$partial, ['owner' => 1]],
			[$partial, ['owner' => null]],
			[$partial, []],
		] as [$schema, $properties]) {
			$dto = (object) ($properties + ['title' => 'original']);
			$session->adopt($dto, $schema, ['id' => 2, 'tenant' => 1]);
			$record = $session->representations->recordOf($dto);
			self::assertNotNull($record);
			self::assertSame($session->records()->find($key), $record);
		}
		$dto->title = 'edited';
		self::assertTrue($session->flush());
		self::assertSame([['title' => 'edited'], ['title' => 'B']], $db->sql->fetchAll('SELECT title FROM items ORDER BY tenant_id'));
	}

	public function testHydrationIgnoresStagedCreateWithoutConsumingIt(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$object = $this->flatUser(1, 'Acme');
		$session = SqliteMemoryHarness::create()->database->session();
		$intent = $session->create($object, $schema);

		$state = $this->attachFlatProjection($object, $schema, [
			'id' => 1,
			'name' => 'Acme',
			'company.id' => 5,
		], $session);

		self::assertSame(['id' => 1], $state->rootRecord()->fields());
		self::assertSame('Acme', $state->recordForSourceKey('company')?->get('name'));
		self::assertSame($object, $intent->targetObject());
		self::assertNotSame($state->rootRecord(), $intent->internalRecord());
	}

	public function testBuildsFlatObjectWithFieldsFromTwoCollections(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$object = $this->flatUser(1, 'Acme');
		$session = SqliteMemoryHarness::create()->database->session();

		$state = $this->attachFlatProjection($object, $schema, [
			'id' => 1,
			'name' => 'Acme',
			'company.id' => 5,
		], $session);

		self::assertNotNull($session->representations->trackedOf($object));
		self::assertSame($state, $session->representations->trackedOf($object));
		self::assertTrue($state->schema->hasField('id'));
		self::assertTrue($state->schema->hasField('name'));
	}

	public function testCreatesOneRecordPerCollection(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$session = SqliteMemoryHarness::create()->database->session();

		$this->attachFlatProjection($this->flatUser(1, 'Acme'), $schema, [
			'id' => 1,
			'name' => 'Acme',
			'company.id' => 5,
		], $session);

		$userRecord = $session->records()->find($users->getKey(1));
		$companyRecord = $session->records()->find($companies->getKey(5));

		self::assertInstanceOf(Record::class, $userRecord);
		self::assertInstanceOf(Record::class, $companyRecord);
		self::assertNotSame($userRecord, $companyRecord);
	}

	public function testTrackedProjectionBindsFieldsToBothCollections(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$session = SqliteMemoryHarness::create()->database->session();

		$state = $this->attachFlatProjection($this->flatUser(1, 'Acme'), $schema, [
			'id' => 1,
			'name' => 'Acme',
			'company.id' => 5,
		], $session);

		$idField = $state->schema->getField('id');
		$nameField = $state->schema->getField('name');

		self::assertSame('users', $state->recordForSourceKey(implode('.', $idField->getSourcePath()))->collection->getName());
		self::assertSame('companies', $state->recordForSourceKey(implode('.', $nameField->getSourcePath()))->collection->getName());
		self::assertNotSame($state->recordForSourceKey(implode('.', $idField->getSourcePath())), $state->recordForSourceKey(implode('.', $nameField->getSourcePath())));
	}

	public function testBaselinesCaptureValuesFromBothRecords(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$session = SqliteMemoryHarness::create()->database->session();

		$state = $this->attachFlatProjection($this->flatUser(1, 'Acme'), $schema, [
			'id' => 1,
			'name' => 'Acme',
			'company.id' => 5,
		], $session);

		$userRecord = $session->records()->find($users->getKey(1));
		$companyRecord = $session->records()->find($companies->getKey(5));

		self::assertInstanceOf(Record::class, $userRecord);
		self::assertInstanceOf(Record::class, $companyRecord);
		$idField = $state->schema->getField('id');
		$nameField = $state->schema->getField('name');
		self::assertSame($userRecord, $state->recordForSourceKey(implode('.', $idField->getSourcePath())));
		self::assertSame($companyRecord, $state->recordForSourceKey(implode('.', $nameField->getSourcePath())));
		self::assertSame(1, $state->fieldBaseline['id']);
		self::assertSame('Acme', $state->fieldBaseline['name']);
	}

	public function testHiddenIdentityValuesAreReadFromAssembledRow(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$object = new stdClass();
		$object->id = 1;
		$object->name = 'Acme';
		$session = SqliteMemoryHarness::create()->database->session();

		$this->attachFlatProjection($object, $schema, [
			'id' => 1,
			'company.id' => 5,
		], $session);

		$companyRecord = $session->records()->find($companies->getKey(5));
		self::assertInstanceOf(Record::class, $companyRecord);
	}

	public function testMissingFetchedIdentityCannotComeFromObjectProperties(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$object = new stdClass();
		$object->id = 1;
		$object->name = 'Acme';
		$session = SqliteMemoryHarness::create()->database->session();

		try {
			$this->attachFlatProjection($object, $schema, ['name' => 'Acme', 'company.id' => 5], $session);
			self::fail('The DTO must not supply a missing fetched identity.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('missing primary key identity', $error->getMessage());
		}
		self::assertNull($session->records()->find($users->getKey(1)));
		self::assertNull($session->representations->trackedOf($object));
	}

	public function testSourceRowValuesTakePrecedenceOverVisibleObjectProperties(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$session = SqliteMemoryHarness::create()->database->session();

		$this->attachFlatProjection($this->flatUser(99, 'Object value'), $schema, [
			'id' => 1,
			'name' => 'Source row value',
			'company.id' => 5,
		], $session);

		self::assertInstanceOf(Record::class, $session->records()->find($users->getKey(1)));
		self::assertNull($session->records()->find($users->getKey(99)));
		self::assertSame('Source row value', $session->records()->find($companies->getKey(5))?->get('name'));
	}

	public function testHydratePreservesExplicitNullAndOmitsMissingValuesFromInitialSnapshot(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$schema->insert(new FieldNode('company_id', $users, 'company_id'));
		$session = SqliteMemoryHarness::create()->database->session();

		$object = $this->flatUser(1, 'ignored');
		$object->company_id = 999;
		$this->attachFlatProjection($object, $schema, [
			'id' => 1,
			'name' => null,
			'company.id' => 5,
		], $session);

		$company = $session->records()->find($companies->getKey(5));
		self::assertInstanceOf(Record::class, $company);
		self::assertTrue(array_key_exists('name', $company->fields()));
		self::assertNull($company->get('name'));
		$user = $session->records()->find($users->getKey(1));
		self::assertInstanceOf(Record::class, $user);
		self::assertArrayNotHasKey('company_id', $user->fields());
	}

	public function testExplicitNullSourceRowIdentityDoesNotFallBackToVisibleObjectProperty(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('missing primary key identity');

		$this->attachFlatProjection($this->flatUser(99, 'Acme'), $schema, [
			'id' => null,
			'name' => 'Acme',
			'company.id' => 5,
		], SqliteMemoryHarness::create()->database->session());
	}

	public function testThrowsWhenMapEntryIsMissingAndVisibleObjectLacksKey(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$session = SqliteMemoryHarness::create()->database->session();

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('missing primary key identity');

		$this->attachFlatProjection((object) ['name' => 'Acme'], $schema, [
			'name' => 'Acme',
		], $session);
	}

	public function testAttachBindsFlatSourcesAndWalksRelations(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$schema = $this->projectionSchema($users, $registry->getCollection('companies'));
		$schema->insert(new RelationNode(
			'company',
			$users,
			'company',
			new RepresentationSchema($registry->getCollection('companies')),
		));
		$session = SqliteMemoryHarness::create()->database->session();
		$object = $this->flatUser(1, 'Acme');
		$object->company = null;

		$state = $this->attachFlatProjection($object, $schema, [
			'id' => 1,
			'name' => 'Acme',
			'company.id' => 5,
		], $session);

		self::assertNotNull($session->representations->trackedOf($object));
		self::assertSame('users', $state->recordForSourceKey('')->collection->getName());
		self::assertSame('companies', $state->recordForSourceKey('company')->collection->getName());
	}

	public function testSameCollectionFlatProjectionAttachesFieldsToDistinctRecords(): void
	{
		$registry = $this->makeSelfRelationRegistry();
		$users = $registry->getCollection('users');
		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('id', $users, 'id', writable: false));
		$schema->insert(new FieldNode('name', $users, 'name', writable: true));
		$schema->insert(new FieldNode('managerName', $users, 'name', writable: true, sourcePath: ['manager']));
		$schema->insert(new FieldNode(
			'manager.id',
			$users,
			'id',
			writable: false,
			sourcePath: ['manager'],
			role: RepresentationFieldRole::Implicit,
		));

		$object = new stdClass();
		$object->id = 1;
		$object->name = 'Root';
		$object->managerName = 'Boss';

		$session = SqliteMemoryHarness::create()->database->session();

		$state = $this->attachFlatProjection($object, $schema, [
			'id' => 1,
			'name' => 'Root',
			'managerName' => 'Boss',
			'manager.id' => 9,
		], $session);

		$rootRecord = $session->records()->find($users->getKey(1));
		$managerRecord = $session->records()->find($users->getKey(9));

		self::assertInstanceOf(Record::class, $rootRecord);
		self::assertInstanceOf(Record::class, $managerRecord);
		self::assertNotSame($rootRecord, $managerRecord);

		$nameField = $state->schema->getField('name');
		$managerField = $state->schema->getField('managerName');

		self::assertSame('users', $state->recordForSourceKey(implode('.', $nameField->getSourcePath()))->collection->getName());
		self::assertSame('users', $state->recordForSourceKey(implode('.', $managerField->getSourcePath()))->collection->getName());
		self::assertSame($rootRecord, $state->recordForSourceKey(implode('.', $nameField->getSourcePath())));
		self::assertSame($managerRecord, $state->recordForSourceKey(implode('.', $managerField->getSourcePath())));
	}

	public function testGroupsFieldSchemasBySourcePathNotTerminalCollection(): void
	{
		$registry = $this->makeSelfRelationRegistry();
		$users = $registry->getCollection('users');
		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('id', $users, 'id', writable: false));
		$schema->insert(new FieldNode('managerName', $users, 'name', writable: true, sourcePath: ['manager']));
		$schema->insert(new FieldNode(
			'manager.id',
			$users,
			'id',
			writable: false,
			sourcePath: ['manager'],
			role: RepresentationFieldRole::Implicit,
		));

		$object = new stdClass();
		$object->id = 1;
		$object->managerName = 'Boss';

		$session = SqliteMemoryHarness::create()->database->session();

		$state = $this->attachFlatProjection($object, $schema, [
			'id' => 1,
			'managerName' => 'Boss',
			'manager.id' => 9,
		], $session);

		$idField = $state->schema->getField('id');
		$managerField = $state->schema->getField('managerName');

		self::assertNotSame($state->recordForSourceKey(implode('.', $idField->getSourcePath())), $state->recordForSourceKey(implode('.', $managerField->getSourcePath())));
		self::assertTrue($idField->isRootSource());
		self::assertSame(['manager'], $managerField->getSourcePath());
	}

	public function testSelfJoinSelectingTheSameRowBindsOneSharedRecordWithBothFieldSets(): void
	{
		$users = $this->makeSelfRelationRegistry()->getCollection('users');
		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('id', $users, 'id'));
		$schema->insert(new FieldNode('managerId', $users, 'id', sourcePath: ['manager']));
		$schema->insert(new FieldNode('managerName', $users, 'name', sourcePath: ['manager']));
		$row = ['id' => 2, 'managerId' => 2, 'managerName' => 'Ada'];
		$session = SqliteMemoryHarness::create()->database->session();

		$state = $this->attachFlatProjection((object) $row, $schema, $row, $session);
		$root = $state->rootRecord();
		self::assertSame($root, $state->recordForSourceKey('manager'));
		self::assertSame($root, $session->records()->find($users->getKey(2)));
		self::assertSame('Ada', $root->get('name'));
	}

	public function testAdoptRejectsConflictingAliasesOfTheSameRowBeforeRegisteringIt(): void
	{
		$users = $this->makeSelfRelationRegistry()->getCollection('users');
		$schema = $this->selfJoinSchema($users);
		$object = (object) ['id' => 1, 'name' => 'Ada', 'managerId' => 1, 'managerName' => 'Bob'];
		$session = SqliteMemoryHarness::create()->database->session();

		try {
			$session->adopt($object, $schema, 1);
			self::fail('Conflicting aliases must be rejected.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString("disagree on field 'name'", $exception->getMessage());
		}
		self::assertSame([], $session->records()->recordsOf($users));
		self::assertNull($session->representations->trackedOf($object));

		$object->managerName = 'Ada';
		$session->adopt($object, $schema, 1);
		self::assertTrue($session->flush());
		self::assertFalse($session->records()->find($users->getKey(1))?->has('name'));
	}

	public function testAdoptCanRetryAfterAConflictingChildWithoutLeavingAttachments(): void
	{
		$users = $this->makeSelfRelationRegistry()->getCollection('users');
		$childSchema = $this->selfJoinSchema($users);
		$parentSchema = new RepresentationSchema($users);
		$parentSchema->insert(new FieldNode('id', $users, 'id'));
		$parentSchema->insert(new RelationNode('manager', $users, 'manager', $childSchema));
		$child = (object) ['id' => 1, 'name' => 'Ada', 'managerId' => 1, 'managerName' => 'Bob'];
		$parent = (object) ['id' => 2, 'manager' => $child];
		$session = SqliteMemoryHarness::create()->database->session();

		try {
			$session->adopt($parent, $parentSchema, 2);
			self::fail('Conflicting aliases must be rejected.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString("disagree on field 'name'", $exception->getMessage());
		}

		self::assertNull($session->representations->trackedOf($parent));
		self::assertNull($session->representations->trackedOf($child));
		self::assertSame([], $session->records()->recordsOf($users));

		$child->managerName = 'Ada';
		$session->adopt($parent, $parentSchema, 2);

		self::assertNotNull($session->representations->trackedOf($parent));
		$state = $session->representations->trackedOf($child);
		self::assertInstanceOf(TrackedRepresentation::class, $state);
		self::assertSame($state->rootRecord(), $state->recordForSourceKey('manager'));
		self::assertTrue($session->flush());
	}

	public function testWritableFetchCanRetryAfterInvalidSecondRow(): void
	{
		$users = $this->makeSelfRelationRegistry()->getCollection('users');
		$session = SqliteMemoryHarness::create()->database->session();
		$executor = $this->createStub(QueryExecutorInterface::class);
		$first = ['c0' => 1, 'c1' => 'Ada', 'c2' => 1, 'c3' => 'Ada'];
		$second = ['c0' => 2, 'c1' => 'Grace', 'c2' => 2, 'c3' => 'Grace'];
		$executor->method('fetchAll')->willReturn([$first, ['c0' => null] + $second], [$first, $second]);
		$query = new SelectQuery($users, $executor);
		$query->select($query->id, $query->name, $query->manager->id->as('managerId'), $query->manager->name->as('managerName'))
			->to(stdClass::class)->writable($session);

		try {
			$query->fetchAll();
			self::fail('The second row must abort the read.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('must identify a managed record', $exception->getMessage());
		}
		self::assertSame([], $session->records()->recordsOf($users));

		$objects = $query->fetchAll();
		self::assertNotNull($session->representations->trackedOf($objects[0]));
		self::assertNotNull($session->representations->trackedOf($objects[1]));
		self::assertCount(2, $session->records()->recordsOf($users));
		self::assertTrue($session->flush());
	}

	#[TestWith([true, ['id' => 1, 'name' => 'Acme', 'company.id' => 5], 5])]
	#[TestWith([true, ['id' => 1, 'name' => null], null])]
	#[TestWith([false, ['id' => 1, 'name' => null, 'company.id' => 5], null])]
	/** @param array<string, mixed> $row */
	public function testTrackingRequiresTheSourceQualifiedIdentityPath(bool $bindIdentity, array $row, ?int $companyId): void
	{
		$definitions = new Definitions();
		$definitions->collection('companies')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('id', $users, 'id'));
		$schema->insert(new FieldNode('name', $companies, 'name', sourcePath: ['company']));
		if ($bindIdentity) {
			$schema->insert(new FieldNode(
				'company.id',
				$companies,
				'id',
				writable: false,
				sourcePath: ['company'],
				role: RepresentationFieldRole::Implicit,
			));
		}

		$session = SqliteMemoryHarness::create()->database->session($registry);
		$dto = (object) ['id' => 1, 'name' => $row['name']];
		$tracked = $this->attachFlatProjection($dto, $schema, $row, $session);
		self::assertNotNull($tracked);
		self::assertSame(
			$companyId === null ? null : ['id' => $companyId],
			$tracked->recordForSourceKey('company')?->primaryKeyMap(),
		);
	}

	public function testExternalAdoptionReusesIdentifiedRecordWithoutConfirmingDtoValues(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$session = SqliteMemoryHarness::create()->database->session();

		$session->identify($users, ['id' => 1]);
		$shared = $session->records()->find($users->getKey(1));
		self::assertInstanceOf(Record::class, $shared);
		self::assertFalse($shared->has('name'));

		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('id', $users, 'id', writable: false));
		$schema->insert(new FieldNode('name', $users, 'name', writable: true));
		$dto = $this->flatUser(1, 'Ada');

		$session->adopt($dto, $schema, 1);

		self::assertFalse($shared->has('name'));
		self::assertSame($shared, $session->representations->recordOf($dto));
		self::assertSame('Ada', $session->representations->trackedOf($dto)?->fieldBaseline['name']);
		self::assertTrue($session->flush());
	}

	public function testAnAttachedObjectCannotBeReassignedToAnotherFetchedIdentity(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$session = SqliteMemoryHarness::create()->database->session();
		$schema = (new SelectQuery($users))->select('id', 'name')->getRepresentationSchema();
		$user = $this->flatUser(1, 'Ada');
		$original = $this->attachFlatProjection($user, $schema, (array) $user, $session);

		try {
			$session->records()->atomic(fn () => $this->attachFlatProjection($user, $schema, ['id' => 2, 'name' => 'Grace'], $session));
			self::fail('The same object cannot represent two users.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting identity', $error->getMessage());
		}

		self::assertSame($original, $session->representations->trackedOf($user));
		self::assertNull($session->records()->find($users->getKey(2)));
	}

	public function testAnAttachedObjectCannotBeReassignedToDifferentJoinedSourceForSameRoot(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$session = SqliteMemoryHarness::create()->database->session();
		$user = $this->flatUser(1, 'Acme');
		$original = $this->attachFlatProjection($user, $schema, [
			'id' => 1,
			'name' => 'Acme',
			'company.id' => 10,
		], $session);

		try {
			$session->records()->atomic(fn () => $this->attachFlatProjection($user, $schema, [
				'id' => 1,
				'name' => 'Beta',
				'company.id' => 20,
			], $session));
			self::fail('The same object cannot switch joined sources for the same root.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('different fetched sources', $error->getMessage());
		}

		self::assertSame($original, $session->representations->trackedOf($user));
		self::assertSame($session->records()->find($companies->getKey(10)), $original->recordForSourceKey('company'));
		self::assertNull($session->records()->find($companies->getKey(20)));
	}

	public function testReusesExistingTrackedRecord(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$session = SqliteMemoryHarness::create()->database->session();
		$existing = $session->load($companies, ['id' => 5, 'name' => 'Existing']);

		$this->attachFlatProjection($this->flatUser(1, 'Acme'), $schema, [
			'id' => 1,
			'name' => 'Acme',
			'company.id' => 5,
		], $session);

		self::assertSame($existing, $session->records()->find($companies->getKey(5)));
	}

	/** @param array<string, mixed> $sourceRow */
	private function attachFlatProjection(
		object $object,
		RepresentationSchema $schema,
		array $sourceRow,
		Session $session,
	): TrackedRepresentation {
		$root = new RootLoadBranch(new SelectQuery($schema->getCollection()), $session->records());
		$roots = [];
		$processor = new RelationOutputProcessor();
		iterator_to_array($processor->bindFlat($root, $schema, [$sourceRow], $roots));
		$bindings = new WeakMap();
		$bindings[$object] = $roots[0];
		$session->attach($schema, [$object], $bindings);
		$tracked = $session->representations->trackedOf($object);
		self::assertInstanceOf(TrackedRepresentation::class, $tracked);

		return $tracked;
	}

	private function flatUser(int $id, string $name): stdClass
	{
		$user = new stdClass();
		$user->id = $id;
		$user->name = $name;

		return $user;
	}

	private function projectionSchema(
		CollectionInterface $users,
		CollectionInterface $companies,
	): RepresentationSchema {
		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('id', $users, 'id', writable: false));
		$schema->insert(new FieldNode('name', $companies, 'name', writable: true, sourcePath: ['company']));
		$schema->insert(new FieldNode(
			'company.id',
			$companies,
			'id',
			writable: false,
			sourcePath: ['company'],
			role: RepresentationFieldRole::Implicit,
		));

		return $schema;
	}

	private function makeSelfRelationRegistry(): Registry
	{
		$definitions = new Definitions();

		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('manager_id', 'int')->end()
			->field('name', 'string')->end();

		$definitions->getCollection('users')
			->belongsTo('manager', 'users')
			->innerKey('manager_id')
			->outerKey('id');
		$registry = $definitions->build();

		return $registry;
	}

	private function selfJoinSchema(CollectionInterface $users): RepresentationSchema
	{
		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('id', $users, 'id'));
		$schema->insert(new FieldNode('name', $users, 'name'));
		$schema->insert(new FieldNode('managerId', $users, 'id', sourcePath: ['manager']));
		$schema->insert(new FieldNode('managerName', $users, 'name', sourcePath: ['manager']));

		return $schema;
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();

		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('company_id', 'int')->end()
			->field('name', 'string')->end();

		$definitions->collection('companies')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$definitions->getCollection('users')
			->belongsTo('company', 'companies')
			->innerKey('company_id')
			->outerKey('id');
		$registry = $definitions->build();

		return $registry;
	}
}
