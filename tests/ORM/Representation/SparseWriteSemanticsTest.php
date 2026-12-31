<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\Attribute\Hidden;
use ON\Data\Mapper\Attribute\MapFrom;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\SyncHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;
use WeakReference;

#[RequiresPhpExtension('pdo_sqlite')]
final class SparseWriteSemanticsTest extends TestCase
{
	#[TestWith(['query'])]
	#[TestWith(['adopt'])]
	#[TestWith(['load'])]
	#[TestWith(['create'])]
	public function testMappedValuesAndDefaultsSurviveAttachmentAndRefresh(string $entry): void
	{
		[$db, $users, $session] = $this->fixture();
		$query = $session->query($users)->select('id', 'name');
		$schema = $query->getRepresentationSchema();
		$id = $entry === 'create' ? 2 : 1;
		$dto = new AttachedUserDto();
		$dto->id = $id;
		$dto->label = 'Stored';
		match ($entry) {
			'query' => $dto = $query->to(AttachedUserDto::class)->writable($session)->fetchOne($id),
			'adopt' => $session->adopt($dto, $schema),
			'load' => $session->load($users, ['id' => $id, 'name' => 'Stored'], $dto, $schema),
			'create' => $session->create($dto, $schema),
		};

		self::assertTrue($session->flush());
		$record = $session->representations->getRecord($dto);
		self::assertSame($session->recordStore->find($users->getKey($id)), $record);
		self::assertSame('Stored', $dto->label);
		self::assertFalse($session->representations->getRepresentation($dto)->has('nickname'));

		$session->update(['id' => $id, 'name' => 'Updated'], $users);
		self::assertTrue($session->flush());
		self::assertSame('Updated', $dto->label);
		self::assertSame('Updated', $session->representations->getRepresentation($dto)->get('name'));
		$dto->label = 'Edited';
		self::assertTrue($session->flush());
		self::assertSame(['name' => 'Edited', 'nickname' => $id === 1 ? 'StoredNick' : null], $db->fetchOne("SELECT name, nickname FROM users WHERE id = {$id}"));
		$before = $db->fetchOne('SELECT total_changes() AS n');
		self::assertTrue($session->flush());
		self::assertSame($before, $db->fetchOne('SELECT total_changes() AS n'));
	}

	#[TestWith([SparseDefaultUserDto::class])]
	#[TestWith([SparseConstructorDefaultUserDto::class])]
	public function testOmittedSelectedWritableFieldWithMappedDefaultDoesNotBlindWriteAndEnablesContextualReadAfterEdit(string $class): void
	{
		[$db, $users, $session] = $this->fixture(sparseExecutor: true);
		$record = $session->load($users, ['id' => 1, 'name' => 'old-in-session']);

		$dto = $session->query($users)
			->select('id', 'name', 'nickname')
			->to($class)
			->writable($session)
			->fetchOne(1);

		self::assertSame(1, $dto->id);
		self::assertSame('default-name', $dto->name);
		self::assertNull($dto->nickname);
		self::assertSame(1, $session->representations->getRepresentation($dto)->get('id'));
		$this->assertNotReadable($session->representations->getRepresentation($dto), 'name');
		$this->assertNotReadable($session->representations->getRepresentation($dto), 'nickname');

		// Unchanged flush must never blindly write mapped defaults.
		$before = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($before, $db->fetchOne('SELECT total_changes() AS n')['n']);
		self::assertSame(['name' => 'Stored', 'nickname' => 'StoredNick'], $db->fetchOne('SELECT name, nickname FROM users WHERE id = 1'));
		$this->assertNotReadable($session->representations->getRepresentation($dto), 'name');

		// Explicit edit writes under normal lifecycle; rollback leaves representation read unavailable.
		$dto->name = 'Ada';
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame('Ada', $dto->name);
		self::assertSame(['name' => 'Stored', 'nickname' => 'StoredNick'], $db->fetchOne('SELECT name, nickname FROM users WHERE id = 1'));
		$this->assertNotReadable($session->representations->getRepresentation($dto), 'name');

		// Commit publishes the value, updates baseline, and makes representation read return it.
		self::assertTrue($session->flush());
		self::assertTrue($session->getLastReconciliation()->isComplete());
		self::assertSame(['name' => 'Ada', 'nickname' => 'StoredNick'], $db->fetchOne('SELECT name, nickname FROM users WHERE id = 1'));
		self::assertSame('Ada', $session->representations->getRepresentation($dto)->get('name'));
		self::assertSame('Ada', $session->representations->getRepresentation($dto)?->getValues()['name']);
		$this->assertNotReadable($session->representations->getRepresentation($dto), 'nickname');

		// Subsequent flush is a no-op.
		$afterCommit = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($afterCommit, $db->fetchOne('SELECT total_changes() AS n')['n']);

		// Editing the nullable default field and then clearing it back to null both persist cleanly.
		$dto->nickname = 'Ace';
		self::assertTrue($session->flush());
		self::assertSame('Ace', $session->representations->getRepresentation($dto)->get('nickname'));
		self::assertSame('Ace', $db->fetchOne('SELECT nickname FROM users WHERE id = 1')['nickname']);

		$dto->nickname = null;
		self::assertTrue($session->flush());
		self::assertNull($session->representations->getRepresentation($dto)->get('nickname'));
		self::assertNull($db->fetchOne('SELECT nickname FROM users WHERE id = 1')['nickname']);
	}

	#[TestWith([SparseUninitializedUserDto::class])]
	#[TestWith([stdClass::class])]
	public function testOmittedSelectedWritableFieldWithoutDefaultAllowsExplicitEditAndUpdatesContextualRead(string $class): void
	{
		[$db, $users, $session] = $this->fixture(sparseExecutor: true);

		$dto = $session->query($users)
			->select('id', 'name')
			->to($class)
			->writable($session)
			->fetchOne(1);

		$record = $session->representations->getRecord($dto);
		self::assertNotNull($record);
		self::assertSame(1, $session->representations->getRepresentation($dto)->get('id'));
		$this->assertNotReadable($session->representations->getRepresentation($dto), 'name');

		// Unchanged flush does nothing.
		$before = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($before, $db->fetchOne('SELECT total_changes() AS n')['n']);

		// Explicit assignment to the selected writable field acts as a write selection.
		$dto->name = 'Ada';
		self::assertTrue($session->flush());
		self::assertTrue($session->getLastReconciliation()->isComplete());
		self::assertSame(['name' => 'Ada'], $db->fetchOne('SELECT name FROM users WHERE id = 1'));
		self::assertSame('Ada', $session->representations->getRepresentation($dto)->get('name'));
		self::assertSame('Ada', $session->representations->getRepresentation($dto)?->getValues()['name']);

		// Follow-up flush does not re-emit the write.
		$afterCommit = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($afterCommit, $db->fetchOne('SELECT total_changes() AS n')['n']);
	}

	#[TestWith([SparseDefaultUserDto::class])]
	#[TestWith([SparseConstructorDefaultUserDto::class])]
	#[TestWith([SparseUninitializedUserDto::class])]
	#[TestWith([stdClass::class])]
	public function testIntentionalEditToUnselectedFieldExtendsOnlyEditedDtoSchemaAndIsolatesSiblingDtos(string $class): void
	{
		[$db, $users, $session] = $this->fixture();
		$query = $session->query($users)->select('id')->to($class)->writable($session);
		$querySchema = $query->getRepresentationSchema();

		$edited = $query->fetchOne(1);
		$sibling = $query->fetchOne(1);
		$record = $session->representations->getRecord($edited);
		self::assertNotNull($record);
		self::assertSame($record, $session->representations->getRecord($sibling));

		$editedTracked = $session->representations->getRepresentation($edited);
		$siblingTracked = $session->representations->getRepresentation($sibling);
		self::assertNotNull($editedTracked);
		self::assertNotNull($siblingTracked);
		self::assertSame($querySchema, $editedTracked->getSchema());
		self::assertSame($querySchema, $siblingTracked->getSchema());
		$this->assertNotReadable($editedTracked, 'name');
		$this->assertNotReadable($siblingTracked, 'name');

		// Untouched constructor/property defaults must never write.
		$before = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($before, $db->fetchOne('SELECT total_changes() AS n')['n']);
		self::assertSame('Stored', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);

		// Edit unselected field: visible immediately on DTO, not published before commit.
		$edited->name = 'John';
		self::assertSame('John', $edited->name);
		self::assertFalse($record->has('name'));

		// Rollback must leave schema, representation read, and DB untouched while preserving edit for retry.
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame($querySchema, $editedTracked->getSchema());
		self::assertFalse($editedTracked->getSchema()->hasField('name'));
		self::assertFalse($record->has('name'));
		$this->assertNotReadable($editedTracked, 'name');
		self::assertSame('John', $edited->name);
		self::assertSame('Stored', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);

		// Commit extends ONLY the edited DTO's schema and representation bindings.
		self::assertTrue($session->flush());
		self::assertTrue($session->getLastReconciliation()->isComplete());
		self::assertSame('John', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);
		self::assertSame('John', $session->recordStore->getCurrent($record)->get('name'));

		$this->assertNotReadable($editedTracked, 'name');
		$editedTracked = $session->representations->getRepresentation($edited);
		$siblingTracked = $session->representations->getRepresentation($sibling);
		self::assertNotSame($querySchema, $editedTracked->getSchema());
		self::assertTrue($editedTracked->getSchema()->hasField('name'));
		self::assertSame($querySchema, $siblingTracked->getSchema());
		self::assertFalse($siblingTracked->getSchema()->hasField('name'));
		self::assertFalse($query->getRepresentationSchema()->hasField('name'));

		self::assertSame('John', $editedTracked->get('name'));
		$this->assertNotReadable($siblingTracked, 'name');

		// Subsequent flush is a no-op.
		$afterCommit = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($afterCommit, $db->fetchOne('SELECT total_changes() AS n')['n']);

		// Later external update reconciles the extended DTO, leaving the unselected sibling untouched.
		$session->update(['name' => 'Reconciled'], $users)->identity(1);
		self::assertTrue($session->flush());
		self::assertSame('Reconciled', $edited->name);
		self::assertSame('John', $editedTracked->get('name'));
		self::assertSame('Reconciled', $session->representations->getRepresentation($edited)->get('name'));
		$this->assertNotReadable($siblingTracked, 'name');
		if ($class === SparseDefaultUserDto::class || $class === SparseConstructorDefaultUserDto::class) {
			self::assertSame('default-name', $sibling->name);
		}
	}

	public function testSameAsDefaultEditOnUnselectedFieldRequiresExplicitUpdateWhileUninitializedDetectsAnyValue(): void
	{
		[$db, $users, $session] = $this->fixture();

		$withDefault = $session->query($users)
			->select('id')
			->to(SparseDefaultUserDto::class)
			->writable($session)
			->fetchOne(1);

		// Assigning the exact same value as the initial default is indistinguishable from untouched default.
		$withDefault->name = 'default-name';
		$before = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($before, $db->fetchOne('SELECT total_changes() AS n')['n']);
		self::assertSame('Stored', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);

		// Explicit Session::update patch remains available for forcing a write equal to the DTO default.
		$session->update(['name' => 'default-name'], $users)->identity(1);
		self::assertTrue($session->flush());
		self::assertSame('default-name', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);

		// Uninitialized properties detect any assignment, including null.
		$uninitialized = $session->query($users)
			->select('id')
			->to(SparseNullableUninitializedUserDto::class)
			->writable($session)
			->fetchOne(1);
		$uninitialized->nickname = null;
		self::assertTrue($session->flush());
		self::assertNull($db->fetchOne('SELECT nickname FROM users WHERE id = 1')['nickname']);
		self::assertNull($session->representations->getRepresentation($uninitialized)?->get('nickname'));
	}

	public function testProhibitedHiddenReadOnlyAndUnmappedFieldsCannotExtendSelection(): void
	{
		[$db, $users, $session] = $this->fixture();

		// 1. Collection hidden field and unknown properties never extend selection.
		$dto = $session->query($users)->select('id')->to(stdClass::class)->writable($session)->fetchOne(1);
		$dto->secret = 'attempted-leak';
		$dto->notACollectionField = 'ignored';
		$before = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($before, $db->fetchOne('SELECT total_changes() AS n')['n']);
		self::assertSame('top-secret', $db->fetchOne('SELECT secret FROM users WHERE id = 1')['secret']);
		self::assertFalse($session->representations->getRepresentation($dto)?->getSchema()->hasField('secret'));

		// 2. Explicitly non-writable field on schema stays read-only (cannot be bypassed by extension).
		$readOnlySchema = new RepresentationSchema($users);
		$readOnlySchema->insert(new FieldNode('id', $users, 'id', writable: false));
		$readOnlySchema->insert(new FieldNode('displayName', $users, 'name', writable: false));
		$readOnlyDto = (object) ['id' => 1, 'displayName' => 'Stored'];
		$session->adopt($readOnlyDto, $readOnlySchema);
		$readOnlyDto->displayName = 'Blocked';
		$readOnlyDto->name = 'BypassAttempt';
		self::assertTrue($session->flush());
		self::assertSame($before, $db->fetchOne('SELECT total_changes() AS n')['n']);
		self::assertSame('Stored', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);

		// 3. DTO #[Hidden] and read-only #[MapFrom] (without #[MapTo]) do not write. Paired aliases write and reconcile.
		$mapped = $session->query($users)->select('id')->to(MappedRestrictionsUserDto::class)->writable($session)->fetchOne(1);
		$mapped->name = 'HiddenProperty';
		$mapped->readOnlyTitle = 'MapFromOnly';
		self::assertTrue($session->flush());
		self::assertSame($before, $db->fetchOne('SELECT total_changes() AS n')['n']);
		self::assertSame('Stored', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);

		$mapped->mappedNickname = 'AliasWrite';
		self::assertTrue($session->flush());
		self::assertSame('AliasWrite', $db->fetchOne('SELECT nickname FROM users WHERE id = 1')['nickname']);
		self::assertSame('AliasWrite', $session->representations->getRepresentation($mapped)?->get('nickname'));
	}

	public function testManualSparseSessionLoadAvoidsBlindDefaultWritesAndAllowsLaterEdits(): void
	{
		[$db, $users, $session] = $this->fixture();

		$withDefault = new SparseDefaultUserDto();
		$withDefault->id = 1;
		$session->load($users, ['id' => 1], $withDefault);
		$this->assertNotReadable($session->representations->getRepresentation($withDefault), 'name');

		$before = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($before, $db->fetchOne('SELECT total_changes() AS n')['n']);
		self::assertSame('Stored', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);

		$withDefault->name = 'EditedFromDefault';
		self::assertTrue($session->flush());
		self::assertSame('EditedFromDefault', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);
		self::assertSame('EditedFromDefault', $session->representations->getRepresentation($withDefault)->get('name'));

		$uninitialized = new SparseUninitializedUserDto();
		$uninitialized->id = 1;
		$session->load($users, ['id' => 1], $uninitialized);
		$this->assertNotReadable($session->representations->getRepresentation($uninitialized), 'name');

		$uninitialized->name = 'EditedFromUninitialized';
		self::assertTrue($session->flush());
		self::assertSame('EditedFromUninitialized', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);
		self::assertSame('EditedFromUninitialized', $session->representations->getRepresentation($uninitialized)->get('name'));
	}

	public function testExplicitEditOfUnselectedFieldEnforcesWritePolicyAndRecoversOnRetry(): void
	{
		[$db, $users, , $registry] = $this->fixture(policyClass: SparseUsersPolicy::class);
		$runtime = DataRuntime::fromDatabase($db)->forUser((object) ['id' => 99]);
		$session = $runtime->session($registry);

		$dto = $session->query($users)->select('id')->to(SparseDefaultUserDto::class)->writable($session)->fetchOne(1);
		$record = $session->representations->getRecord($dto);
		self::assertNotNull($record);

		// Unchanged default does not trigger an update or policy failure.
		self::assertTrue($session->flush());

		// Editing a policy-forbidden unselected field fails without extending schema or writing.
		$dto->name = 'Forbidden';

		try {
			$session->flush();
			self::fail('Expected write policy to reject unauthorized edit of unselected field.');
		} catch (AccessDeniedException) {
			self::assertSame('Stored', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);
			self::assertFalse($session->representations->getRepresentation($dto)?->getSchema()->hasField('name'));
			$this->assertNotReadable($session->representations->getRepresentation($dto), 'name');
		}

		// Reverting the forbidden edit and editing an authorized unselected field succeeds on retry.
		$dto->name = 'default-name';
		$dto->nickname = 'Allowed';
		self::assertTrue($session->flush());
		self::assertSame(['name' => 'Stored', 'nickname' => 'Allowed'], $db->fetchOne('SELECT name, nickname FROM users WHERE id = 1'));
		self::assertTrue($session->representations->getRepresentation($dto)?->getSchema()->hasField('nickname'));
		self::assertFalse($session->representations->getRepresentation($dto)?->getSchema()->hasField('name'));
		self::assertSame('Allowed', $session->representations->getRepresentation($dto)->get('nickname'));
		$this->assertNotReadable($session->representations->getRepresentation($dto), 'name');
	}

	public function testUnselectedDefaultsDoNotKeepUnmappedApplicationObjectsAlive(): void
	{
		[, $users, $session] = $this->fixture();
		$dto = $session->query($users)->select('id')->to(SparseUserWithCache::class)->writable($session)->fetchOne(1);
		$cache = WeakReference::create($dto->cache);
		unset($dto->cache);
		gc_collect_cycles();

		self::assertNull($cache->get());
		self::assertSame(['name' => 'untouched'], $session->representations->getRepresentation($dto)?->getDefaults());
	}

	public function testLateLocalEditOnPreviouslyUninitializedFieldIsPreserved(): void
	{
		[$db, $users, $session] = $this->fixture(sparseExecutor: true);

		$dto = $session->query($users)
			->select('id', 'name')
			->to(SparseUninitializedUserDto::class)
			->writable($session)
			->fetchOne(1);

		$record = $session->representations->getRecord($dto);
		self::assertNotNull($record);

		$session->update(['id' => 1, 'name' => 'Server'], $users);
		$session->on(SyncHook::After, static function () use ($dto): void {
			$dto->name = 'LateLocal';
		});

		self::assertTrue($session->flush());
		self::assertSame('LateLocal', $dto->name);
		self::assertSame('Server', $session->representations->getRepresentation($dto)->get('name'));
		self::assertSame('Server', $session->representations->getRepresentation($dto)?->getValues()['name']);
		self::assertTrue($session->getLastReconciliation()->hasIssueFor($dto, 'name', ReconciliationIssueKind::LateLocalEdit));

		// Next flush persists the preserved late local edit.
		self::assertTrue($session->flush());
		self::assertSame('LateLocal', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);
		self::assertSame('LateLocal', $session->representations->getRepresentation($dto)->get('name'));
	}

	public function testAdoptedDtoIsolatesUnconfirmedFieldsFromSiblingWritableFetch(): void
	{
		[$db, $users, $session] = $this->fixture();
		$query = $session->query($users)->select('id', 'name');
		$schema = $query->getRepresentationSchema();

		$adopted = new SparseUninitializedUserDto();
		$adopted->id = 1;
		$session->adopt($adopted, $schema);

		$adoptedRep = $session->representations->getRepresentation($adopted);
		self::assertNotNull($adoptedRep);
		self::assertTrue($adoptedRep->has('id'));
		self::assertSame(1, $adoptedRep->get('id'));
		$this->assertNotReadable($adoptedRep, 'name');

		$sibling = $query->to(SparseUninitializedUserDto::class)->writable($session)->fetchOne(1);
		self::assertSame($session->representations->getRecord($adopted)->getIdentity(), $session->representations->getRecord($sibling)->getIdentity());
		self::assertSame('Stored', $session->representations->getRepresentation($sibling)->get('name'));
		$this->assertNotReadable($session->representations->getRepresentation($adopted), 'name');

		$adoptedAfter = new SparseUninitializedUserDto();
		$adoptedAfter->id = 1;
		$session->adopt($adoptedAfter, $schema);
		self::assertSame(1, $session->representations->getRepresentation($adoptedAfter)->get('id'));
		$this->assertNotReadable($session->representations->getRepresentation($adoptedAfter), 'name');

		$adopted->name = 'Edited';
		self::assertTrue($session->flush());
		self::assertSame('Edited', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);
		self::assertSame('Edited', $session->representations->getRepresentation($adopted)->get('name'));
		self::assertSame('Edited', $session->representations->getRepresentation($adoptedAfter)->get('name'));
	}

	public function testManualLoadExposesOnlyConfirmedFields(): void
	{
		[, $users, $session] = $this->fixture();
		$query = $session->query($users)->select('id', 'name');
		$schema = $query->getRepresentationSchema();

		$partialDto = new SparseUninitializedUserDto();
		$session->load($users, ['id' => 1], $partialDto, $schema);
		$partialRep = $session->representations->getRepresentation($partialDto);
		self::assertSame(1, $partialRep->get('id'));
		$this->assertNotReadable($partialRep, 'name');

		$sibling = $query->to(SparseUninitializedUserDto::class)->writable($session)->fetchOne(1);
		self::assertSame('Stored', $session->representations->getRepresentation($sibling)->get('name'));
		$this->assertNotReadable($session->representations->getRepresentation($partialDto), 'name');

		$completeDto = new SparseUninitializedUserDto();
		$session->load($users, ['id' => 1, 'name' => 'Stored'], $completeDto, $schema);
		$completeRep = $session->representations->getRepresentation($completeDto);
		self::assertSame(1, $completeRep->get('id'));
		self::assertSame('Stored', $completeRep->get('name'));
		self::assertSame($schema->getFields(public: true), $completeRep->getFields());
	}

	public function testGroupedExpressionWithWritableSiblingSyncsAndReconcilesCleanly(): void
	{
		[$db, $users, $session] = $this->fixture();
		$query = $session->query($users);
		$query->select(
			$query->id,
			$query->name->as('details.name'),
			x()->upper($query->name)->as('details.upper'),
		);
		$schema = $query->getRepresentationSchema();
		self::assertSame([
			'details.name',
			'details.upper',
		], $schema->getGroupedPaths());

		$dto = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $dto->details);
		self::assertSame('Stored', $dto->details->name);
		self::assertSame('STORED', $dto->details->upper);
		$rep = $session->representations->getRepresentation($dto);
		self::assertSame('Stored', $rep->get('details.name'));
		self::assertSame('STORED', $rep->get('details.upper'));

		$enrichCalls = 0;
		$session->on(CommandHook::Enrich, static function (Command $command) use (&$enrichCalls): void {
			++$enrichCalls;
			$command->values->set('name', strtoupper((string) $command->values->get('name')));
		});

		$dto->details->name = 'Updated';
		$dto->details->upper = 'LOCAL_IGNORED';
		self::assertTrue($session->flush());
		self::assertSame(1, $enrichCalls);

		self::assertSame('UPDATED', $db->fetchOne('SELECT name FROM users WHERE id = 1')['name']);
		self::assertSame('UPDATED', $dto->details->name);
		self::assertSame('LOCAL_IGNORED', $dto->details->upper);
		$afterRep = $session->representations->getRepresentation($dto);
		self::assertSame('UPDATED', $afterRep->get('details.name'));
		self::assertSame('STORED', $afterRep->get('details.upper'));
		self::assertTrue($session->flush());
		self::assertSame(1, $enrichCalls);
	}

	private function assertNotReadable(RecordRepresentation $representation, string $path): void
	{
		self::assertFalse($representation->has($path));

		try {
			$representation->get($path);
			self::fail("Expected '{$path}' not to be readable in this representation.");
		} catch (OutOfBoundsException) {
			$this->addToAssertionCount(1);
		}
	}

	/**
	 * @param class-string<AbstractPolicy>|null $policyClass
	 * @return array{Database, CollectionInterface, Session, Registry}
	 */
	private function fixture(bool $sparseExecutor = false, ?string $policyClass = null): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('nickname', 'string')->nullable(true);
		$users->field('secret', 'string')->hidden(true);
		if ($policyClass !== null) {
			$users->policy($policyClass);
		}
		$registry = $definitions->build();

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, nickname TEXT, secret TEXT)');
		$db->sql("INSERT INTO users VALUES (1, 'Stored', 'StoredNick', 'top-secret')");

		$executor = $sparseExecutor ? new class () implements QueryExecutorInterface {
			public function fetchAll(SelectQuery $query): array
			{
				return [['id' => 1]];
			}

			public function fetchOne(SelectQuery $query): ?array
			{
				return ['id' => 1];
			}

			public function iterate(SelectQuery $query): iterable
			{
				yield ['id' => 1];
			}
		} : null;

		return [
			$db,
			$registry->getCollection('users'),
			new Session($db, $registry, queryExecutor: $executor),
			$registry,
		];
	}
}

final class AttachedUserDto
{
	public int $id;
	#[MapFrom('name'), MapTo('name')]
	public string $label;
	public string $nickname = 'default';
}

final class SparseUserWithCache
{
	public object $cache;
	public string $name = 'untouched';
	public string $secret = 'hidden';

	public function __construct(public int $id)
	{
		$this->cache = new stdClass();
	}
}

final class SparseDefaultUserDto
{
	public int $id;
	public string $name = 'default-name';
	public ?string $nickname = null;
}

final class SparseConstructorDefaultUserDto
{
	public function __construct(
		public int $id,
		public string $name = 'default-name',
		public ?string $nickname = null,
	) {
	}
}

final class SparseUninitializedUserDto
{
	public int $id;
	public string $name;
}

final class SparseNullableUninitializedUserDto
{
	public int $id;
	public ?string $nickname;
}

final class MappedRestrictionsUserDto
{
	public int $id;

	#[Hidden]
	public string $name = 'initial-hidden';

	#[MapFrom('name')]
	public string $readOnlyTitle = 'initial-map-from';

	#[MapFrom('nickname'), MapTo('nickname')]
	public ?string $mappedNickname = null;
}

final class SparseUsersPolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return true;
	}

	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function update(OperationContext $context): bool
	{
		return true;
	}

	public function writableFields(OperationContext $context): array
	{
		return ['id', 'nickname'];
	}
}
