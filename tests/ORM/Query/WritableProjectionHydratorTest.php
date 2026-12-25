<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Query;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Representation\TrackedRepresentation;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationFieldRole;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

final class WritableProjectionHydratorTest extends TestCase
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
		$partial->addField(new FieldNode('owner', $items, 'tenant'));
		$partial->addField(new FieldNode('title', $items, 'title'));
		$complete = new RepresentationSchema($items);
		$complete->addField(new FieldNode('itemId', $items, 'id'));
		$complete->addField(new FieldNode('owner', $items, 'tenant'));
		$complete->addField(new FieldNode('tenantAlias', $items, 'tenant'));
		$complete->addField(new FieldNode('title', $items, 'title'));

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

		$state = $this->trackFlatProjection($object, $schema, [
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

		$state = $this->trackFlatProjection($object, $schema, [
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

		$this->trackFlatProjection($this->flatUser(1, 'Acme'), $schema, [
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

		$state = $this->trackFlatProjection($this->flatUser(1, 'Acme'), $schema, [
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

		$state = $this->trackFlatProjection($this->flatUser(1, 'Acme'), $schema, [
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

		$this->trackFlatProjection($object, $schema, [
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
			$this->trackFlatProjection($object, $schema, ['name' => 'Acme', 'company.id' => 5], $session);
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

		$this->trackFlatProjection($this->flatUser(99, 'Object value'), $schema, [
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
		$schema->addField(new FieldNode('company_id', $users, 'company_id'));
		$session = SqliteMemoryHarness::create()->database->session();

		$object = $this->flatUser(1, 'ignored');
		$object->company_id = 999;
		$this->trackFlatProjection($object, $schema, [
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

		$this->trackFlatProjection($this->flatUser(99, 'Acme'), $schema, [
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

		$this->trackFlatProjection((object) ['name' => 'Acme'], $schema, [
			'name' => 'Acme',
		], $session);
	}

	public function testAttachBindsFlatSourcesAndWalksRelations(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$schema = $this->projectionSchema($users, $registry->getCollection('companies'));
		$schema->addRelation(new RelationNode(
			'company',
			$users,
			'company',
			new RepresentationSchema($registry->getCollection('companies')),
		));
		$session = SqliteMemoryHarness::create()->database->session();
		$object = $this->flatUser(1, 'Acme');
		$object->company = null;

		$state = $this->trackFlatProjection($object, $schema, [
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
		$schema->addField(new FieldNode('id', $users, 'id', writable: false));
		$schema->addField(new FieldNode('name', $users, 'name', writable: true));
		$schema->addField(new FieldNode('managerName', $users, 'name', writable: true, sourcePath: ['manager']));
		$schema->addField(new FieldNode(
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

		$state = $this->trackFlatProjection($object, $schema, [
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
		$schema->addField(new FieldNode('id', $users, 'id', writable: false));
		$schema->addField(new FieldNode('managerName', $users, 'name', writable: true, sourcePath: ['manager']));
		$schema->addField(new FieldNode(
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

		$state = $this->trackFlatProjection($object, $schema, [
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
		$schema->addField(new FieldNode('id', $users, 'id'));
		$schema->addField(new FieldNode('managerId', $users, 'id', sourcePath: ['manager']));
		$schema->addField(new FieldNode('managerName', $users, 'name', sourcePath: ['manager']));
		$row = ['id' => 2, 'managerId' => 2, 'managerName' => 'Ada'];
		$session = SqliteMemoryHarness::create()->database->session();

		$state = $this->trackFlatProjection((object) $row, $schema, $row, $session);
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
		$parentSchema->addField(new FieldNode('id', $users, 'id'));
		$parentSchema->addRelation(new RelationNode('manager', $users, 'manager', $childSchema));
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

	public function testTrackCanRetryAfterALaterRowHasConflictingAliases(): void
	{
		$users = $this->makeSelfRelationRegistry()->getCollection('users');
		$schema = $this->selfJoinSchema($users);
		$managerSchema = new RepresentationSchema($users);
		$managerSchema->addField(new FieldNode('id', $users, 'id'));
		$schema->addRelation(new RelationNode('manager', $users, 'manager', $managerSchema));
		$query = new SelectQuery($users);
		$rows = [
			['id' => 1, 'name' => 'Ada', 'managerId' => 1, 'managerName' => 'Ada', 'manager' => null],
			['id' => 2, 'name' => 'Grace', 'managerId' => 2, 'managerName' => 'Bob', 'manager' => null],
		];
		$first = (object) $rows[0];
		$second = (object) $rows[1];
		$fetch = static fn (array $row, object $dto) => FetchedRow::fromFlat($schema, $row, $dto);
		$session = SqliteMemoryHarness::create()->database->session();

		try {
			$session->track($query, $schema, array_map($fetch, $rows, [$first, $second]));
			self::fail('Conflicting aliases must be rejected.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString("disagree on field 'name'", $exception->getMessage());
		}

		self::assertNull($session->representations->trackedOf($first));
		self::assertNull($session->representations->trackedOf($second));
		self::assertSame([], $session->records()->recordsOf($users));

		$rows[1]['managerName'] = $second->managerName = 'Grace';
		$session->track($query, $schema, array_map($fetch, $rows, [$first, $second]));

		self::assertNotNull($session->representations->trackedOf($first));
		self::assertNotNull($session->representations->trackedOf($second));
		self::assertCount(2, $session->records()->recordsOf($users));
		self::assertTrue($session->flush());
	}

	public function testTrackCanRetryAfterALaterRowLacksIdentity(): void
	{
		$users = $this->makeSelfRelationRegistry()->getCollection('users');
		$schema = $this->selfJoinSchema($users);
		$managerSchema = new RepresentationSchema($users);
		$managerSchema->addField(new FieldNode('id', $users, 'id'));
		$schema->addRelation(new RelationNode('manager', $users, 'manager', $managerSchema));
		$query = new SelectQuery($users);
		$rows = [
			['id' => 1, 'name' => 'Ada', 'managerId' => 1, 'managerName' => 'Ada', 'manager' => null],
			['id' => null, 'name' => 'Grace', 'managerId' => 2, 'managerName' => 'Grace', 'manager' => null],
		];
		$first = (object) $rows[0];
		$second = (object) $rows[1];
		$fetch = static fn (array $row, object $dto) => FetchedRow::fromFlat($schema, $row, $dto);
		$session = SqliteMemoryHarness::create()->database->session();

		try {
			$session->track($query, $schema, array_map($fetch, $rows, [$first, $second]));
			self::fail('Expected the second row without an identity to be rejected.');
		} catch (RuntimeException $exception) {
			self::assertStringContainsString('missing primary key identity', $exception->getMessage());
		}

		self::assertNull($session->representations->trackedOf($first));
		self::assertNull($session->representations->trackedOf($second));
		self::assertSame([], $session->records()->recordsOf($users));

		$rows[1]['id'] = $second->id = 2;
		$session->track($query, $schema, array_map($fetch, $rows, [$first, $second]));

		self::assertNotNull($session->representations->trackedOf($first));
		self::assertNotNull($session->representations->trackedOf($second));
		self::assertCount(2, $session->records()->recordsOf($users));
		self::assertTrue($session->flush());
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
		$schema->addField(new FieldNode('id', $users, 'id', writable: false));
		$schema->addField(new FieldNode('name', $users, 'name', writable: true));
		$dto = $this->flatUser(1, 'Ada');

		$session->adopt($dto, $schema, 1);

		self::assertFalse($shared->has('name'));
		self::assertSame($shared, $session->representations->recordOf($dto));
		self::assertSame('Ada', $session->representations->trackedOf($dto)?->fieldBaseline['name']);
		self::assertTrue($session->flush());
	}

	public function testReusesExistingTrackedRecord(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = $this->projectionSchema($users, $companies);
		$session = SqliteMemoryHarness::create()->database->session();
		$existing = $session->load($companies, ['id' => 5, 'name' => 'Existing']);

		$this->trackFlatProjection($this->flatUser(1, 'Acme'), $schema, [
			'id' => 1,
			'name' => 'Acme',
			'company.id' => 5,
		], $session);

		self::assertSame($existing, $session->records()->find($companies->getKey(5)));
	}

	/** @param array<string, mixed> $sourceRow */
	private function trackFlatProjection(
		object $object,
		RepresentationSchema $schema,
		array $sourceRow,
		Session $session,
	): TrackedRepresentation {
		$session->track(new SelectQuery($schema->getCollection()), $schema, [FetchedRow::fromFlat($schema, $sourceRow, $object)]);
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
		$schema->addField(new FieldNode('id', $users, 'id', writable: false));
		$schema->addField(new FieldNode('name', $companies, 'name', writable: true, sourcePath: ['company']));
		$schema->addField(new FieldNode(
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
		$schema->addField(new FieldNode('id', $users, 'id'));
		$schema->addField(new FieldNode('name', $users, 'name'));
		$schema->addField(new FieldNode('managerId', $users, 'id', sourcePath: ['manager']));
		$schema->addField(new FieldNode('managerName', $users, 'name', sourcePath: ['manager']));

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
