<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\History\FlushHistory;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushExecutor;
use ON\Data\ORM\Persistence\FlushOutcome;
use ON\Data\ORM\Persistence\FlushPlanTransformerInterface;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Persistence\TransactionalCommandExecutorInterface;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Session;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PDOException;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use Tests\ON\Data\Support\Relation\RecordingRelationPersistencePlanner;

#[RequiresPhpExtension('pdo_sqlite')]
final class FlushLifecycleTest extends TestCase
{
	use OrmFixture;

	protected function setUp(): void
	{
		RecordingRelationPersistencePlanner::reset();
	}

	public function testExecutedWriteReceiptsCoverInsertsCompositeKeysAnonymousExtraUpdatesAndDeletes(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, role TEXT NOT NULL DEFAULT \'member\')');
		$db->exec('CREATE TABLE tokens (id TEXT PRIMARY KEY, label TEXT NOT NULL)');
		$db->exec('CREATE TABLE memberships (tenant_id INTEGER NOT NULL, user_id INTEGER NOT NULL, status TEXT NOT NULL, PRIMARY KEY (tenant_id, user_id))');
		$db->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, event TEXT NOT NULL)');
		$db->exec("INSERT INTO memberships (tenant_id, user_id, status) VALUES (1, 99, 'active'), (1, 100, 'active')");

		$registry = new Registry();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->field('role', 'string')->end();
		$tokens = $registry->collection('tokens')
			->primaryKey('id')
			->field('id', 'string')->generator(UuidGenerator::class, null, When::INSERT)->end()
			->field('label', 'string')->end();
		$memberships = $registry->collection('memberships')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('status', 'string')->end();
		$auditLogs = $registry->collection('audit_logs')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('event', 'string')->end();
		$users->hasMany('hooks', 'memberships')->persistencePlanner(RecordingRelationPersistencePlanner::class);

		$session = new Session($db->commandExecutor);
		$user = RecordState::new($users, ['name' => 'Ada']);
		$token = RecordState::new($tokens, ['label' => 'API']);
		$compositeNew = RecordState::new($memberships, ['tenant_id' => 2, 'user_id' => 50, 'status' => 'pending']);
		$updatedMembership = RecordState::clean($memberships->getKey(['tenant_id' => 1, 'user_id' => 99]), ['tenant_id' => 1, 'user_id' => 99, 'status' => 'active']);
		$updatedMembership->setValue('status', 'paused');
		$deletedMembership = RecordState::clean($memberships->getKey(['tenant_id' => 1, 'user_id' => 100]), ['tenant_id' => 1, 'user_id' => 100, 'status' => 'active']);
		$deletedMembership->markRemoved();

		$session->getRecords()->add($user);
		$session->getRecords()->add($token);
		$session->getRecords()->add($compositeNew);
		$session->getRecords()->add($updatedMembership);
		$session->getRecords()->add($deletedMembership);

		$transformer = new class ($auditLogs) implements FlushPlanTransformerInterface {
			public function __construct(private readonly CollectionInterface $auditLogs)
			{
			}

			public function transform(FlushDraft $draft): void
			{
				$draft->append(RowEffect::insert($this->auditLogs, ['event' => 'batch']));
			}
		};

		$result = $session->flush('receipts', $transformer);
		self::assertTrue($result->isCommitted());
		$writes = $result->getExecutedWrites();
		self::assertCount(6, $writes);

		$byCollection = [];
		foreach ($writes as $write) {
			$byCollection[$write->collection->getName()][] = $write;
		}

		// Auto-increment insert + DB default readback
		$userReceipt = $byCollection['users'][0];
		self::assertSame(RowEffectOperation::Insert, $userReceipt->operation);
		self::assertTrue($userReceipt->wasApplied());
		self::assertSame(1, $userReceipt->getAffectedRows());
		self::assertFalse($userReceipt->removesRecord);
		self::assertSame(['id' => 1], $userReceipt->identity);
		self::assertSame([], $userReceipt->uniqueIdentity);
		self::assertSame(['name' => 'Ada', 'id' => 1, 'role' => 'member'], $userReceipt->values);
		self::assertSame(['id' => 1, 'role' => 'member'], $userReceipt->generatedValues);
		self::assertSame(1, $userReceipt->getKey()?->getFieldValue('id'));
		self::assertInstanceOf(InsertCommand::class, $userReceipt->command);

		// PHP UuidGenerator insert
		$tokenReceipt = $byCollection['tokens'][0];
		self::assertTrue($tokenReceipt->wasApplied());
		self::assertIsString($tokenReceipt->identity['id'] ?? null);
		self::assertSame($tokenReceipt->identity['id'], $tokenReceipt->generatedValues['id'] ?? null);
		self::assertSame($tokenReceipt->identity['id'], $tokenReceipt->getKey()?->getFieldValue('id'));

		// Composite PK insert, update, delete
		$compInsert = $byCollection['memberships'][0];
		self::assertSame(RowEffectOperation::Insert, $compInsert->operation);
		self::assertSame(['tenant_id' => 2, 'user_id' => 50], $compInsert->identity);
		self::assertSame(['tenant_id' => 2, 'user_id' => 50], $compInsert->getKey()?->getValues());

		$compUpdate = $byCollection['memberships'][1];
		self::assertSame(RowEffectOperation::Update, $compUpdate->operation);
		self::assertSame(['tenant_id' => 1, 'user_id' => 99], $compUpdate->identity);
		self::assertSame(['status' => 'paused'], $compUpdate->values);
		self::assertSame([], $compUpdate->generatedValues);
		self::assertInstanceOf(UpdateCommand::class, $compUpdate->command);

		$compDelete = $byCollection['memberships'][2];
		self::assertSame(RowEffectOperation::Delete, $compDelete->operation);
		self::assertTrue($compDelete->removesRecord);
		self::assertSame(['tenant_id' => 1, 'user_id' => 100], $compDelete->identity);
		self::assertSame([], $compDelete->values);
		self::assertSame([], $compDelete->generatedValues);
		self::assertInstanceOf(DeleteCommand::class, $compDelete->command);

		// Anonymous extra insert
		$auditReceipt = $byCollection['audit_logs'][0];
		self::assertNull($auditReceipt->record);
		self::assertSame(['id' => 1], $auditReceipt->identity);
		self::assertSame(['event' => 'batch', 'id' => 1], $auditReceipt->values);

		// Skipped 0-row Update and Delete receipts
		$session2 = new Session($db->commandExecutor);
		$staleUpdate = RecordState::clean($users->getKey(999), ['id' => 999, 'name' => 'Missing']);
		$staleDelete = RecordState::clean($users->getKey(998), ['id' => 998, 'name' => 'Gone']);
		$session2->getRecords()->add($staleUpdate);
		$session2->getRecords()->add($staleDelete);
		$rel1 = new ToManyRelationState($staleUpdate, 'hooks');
		$rel1->add($staleDelete);
		$session2->getRelations()->add($rel1);

		RecordingRelationPersistencePlanner::$effectsCallback = static function (mixed $rel, RelationChange $change): iterable {
			if (! $change instanceof ToManyRelationChange) {
				return [];
			}

			yield RowEffect::update($change->getOwner(), ['name' => 'Nope'], expectedAffectedRows: ExpectedAffectedRows::zeroOrOne());
			yield RowEffect::delete($change->getAdded()[0], expectedAffectedRows: ExpectedAffectedRows::zeroOrOne());
		};

		try {
			$skippedResult = $session2->flush();
		} finally {
			RecordingRelationPersistencePlanner::reset();
		}

		self::assertCount(2, $skippedResult->getExecutedWrites());
		$skippedUpdateReceipt = $skippedResult->getExecutedWrites()[0];
		self::assertSame(0, $skippedUpdateReceipt->getAffectedRows());
		self::assertFalse($skippedUpdateReceipt->wasApplied());
		self::assertSame(['id' => 999], $skippedUpdateReceipt->identity);
		self::assertSame([], $skippedUpdateReceipt->values);
		self::assertSame([], $skippedUpdateReceipt->generatedValues);
		self::assertSame(999, $skippedUpdateReceipt->getKey()?->getFieldValue('id'));

		$skippedDeleteReceipt = $skippedResult->getExecutedWrites()[1];
		self::assertSame(0, $skippedDeleteReceipt->getAffectedRows());
		self::assertFalse($skippedDeleteReceipt->wasApplied());
		self::assertTrue($skippedDeleteReceipt->removesRecord);
		self::assertSame(['id' => 998], $skippedDeleteReceipt->identity);
	}

	public function testBeforeCommitInspectsGeneratedKeysRunsOnEmptyPlanAndRollsBackOnAbortWithFullRetryability(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('PRAGMA foreign_keys = ON');
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id), title TEXT NOT NULL)');

		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');

		$history = new FlushHistory();
		$session = new Session($db->commandExecutor, observer: $history);

		$userDto = $this->representation(['name' => 'Ada']);
		$postDto = $this->representation(['title' => 'Forbidden']);
		$userSchema = new RepresentationSchema($users);
		$userSchema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$postSchema = new RepresentationSchema($posts);
		$postSchema->addField(new RepresentationFieldSchema('title', $posts, 'title'));

		$session->create($userDto, $userSchema);
		$session->create($postDto, $postSchema);
		$session->relation($userDto, 'posts')->attach($postDto);

		$capturedResult = null;

		$transformGuardVerified = false;
		$guardVerifier = new class ($session, $transformGuardVerified) implements FlushPlanTransformerInterface {
			public function __construct(
				private readonly Session $session,
				private bool &$verified,
			) {
			}

			public function transform(FlushDraft $draft): void
			{
				try {
					$this->session->create(new stdClass());
					Assert::fail('Expected pending flush guard to reject session mutation inside transform().');
				} catch (PersistenceException) {
					$this->verified = true;
				}
			}
		};

		try {
			$session->flush(
				'deferred-check',
				transformer: $guardVerifier,
				beforeCommit: static function (FlushResult $result) use ($session, &$capturedResult): void {
					$capturedResult = $result;
					self::assertTrue($result->isPending());
					self::assertSame(FlushOutcome::Pending, $result->getOutcome());
					self::assertCount(2, $result->getExecutedWrites());

					$childReceipt = $result->getExecutedWrites()[1];
					self::assertSame(1, $childReceipt->values['user_id'] ?? null);

					// Re-entrant session mutations inside beforeCommit must be rejected.
					try {
						$session->create(new stdClass());
						self::fail('Expected pending flush guard to reject session mutation inside beforeCommit.');
					} catch (PersistenceException) {
					}

					throw new RuntimeException('Deferred validation failed.');
				},
			);
			self::fail('Expected RuntimeException.');
		} catch (RuntimeException $exception) {
			self::assertSame('Deferred validation failed.', $exception->getMessage());
		}

		self::assertTrue($transformGuardVerified);

		self::assertInstanceOf(FlushResult::class, $capturedResult);
		self::assertTrue($capturedResult->isRolledBack());
		self::assertFalse($capturedResult->isPending());
		self::assertFalse($db->connection->isInTransaction());
		self::assertNull($db->fetchRow('SELECT * FROM users'));
		self::assertNull($db->fetchRow('SELECT * FROM posts'));
		self::assertTrue($history->isEmpty());
		self::assertFalse($session->getContext()->isFlushPending());

		// Admitted writes remain intact and retryable!
		$postDto->title = 'Allowed';
		$retryResult = $session->flush('retry', beforeCommit: static function (FlushResult $result): void {
			self::assertTrue($result->isPending());
			self::assertSame('Allowed', $result->getExecutedWrites()[1]->values['title'] ?? null);
		});

		self::assertTrue($retryResult->isCommitted());
		self::assertCount(1, $history);
		self::assertSame('Allowed', $db->fetchRow('SELECT title FROM posts')['title'] ?? null);

		// Empty plan with beforeCommit still opens transaction and executes callback.
		$emptyCallbackSawTx = false;
		$emptyResult = $session->flush(
			'empty-hook',
			beforeCommit: static function (FlushResult $result) use ($db, &$emptyCallbackSawTx): void {
				$emptyCallbackSawTx = $db->connection->isInTransaction();
				self::assertTrue($result->isPending());
				self::assertSame([], $result->getExecutedWrites());
			},
		);

		self::assertTrue($emptyCallbackSawTx);
		self::assertTrue($emptyResult->isCommitted());
		self::assertFalse($db->connection->isInTransaction());
	}

	public function testSavepointNestingCommitsDefersPublicationAndHistoryUntilOuterCommit(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$users = (new Registry())->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));

		$history = new FlushHistory();
		$session1 = new Session($db->commandExecutor, observer: $history);
		$session2 = new Session($db->commandExecutor);

		$user1 = $this->representation(['name' => 'Ada']);
		$user2 = $this->representation(['name' => 'Grace']);
		$session1->create($user1, $schema);
		$session2->create($user2, $schema);

		$r1 = null;
		$r2 = null;

		$db->connection->transaction(function () use ($session1, $session2, &$r1, &$r2, $history): void {
			$r1 = $session1->flush('nested-1', allowSavepoint: true);
			self::assertTrue($r1->isPending());
			self::assertTrue($session1->getContext()->isFlushPending());
			self::assertTrue($history->isEmpty());
			self::assertCount(1, $r1->getExecutedWrites());

			// Pending guard blocks mutating operations and second flush on session1 until outer commit.
			try {
				$session1->flush(allowSavepoint: true);
				self::fail('Expected concurrent pending flush rejection.');
			} catch (PersistenceException) {
			}

			try {
				$session1->sync();
				self::fail('Expected pending flush guard to block sync.');
			} catch (PersistenceException) {
			}

			// A separate session can participate in the same outer transaction.
			$r2 = $session2->flush('nested-2', allowSavepoint: true);
			self::assertTrue($r2->isPending());
			self::assertTrue($r1->isPending());
		});

		self::assertInstanceOf(FlushResult::class, $r1);
		self::assertInstanceOf(FlushResult::class, $r2);
		self::assertTrue($r1->isCommitted());
		self::assertTrue($r2->isCommitted());
		self::assertFalse($session1->getContext()->isFlushPending());
		self::assertFalse($session2->getContext()->isFlushPending());
		self::assertCount(1, $history);
		self::assertSame('Ada', $db->fetchRow('SELECT name FROM users WHERE id = 1')['name'] ?? null);
		self::assertSame('Grace', $db->fetchRow('SELECT name FROM users WHERE id = 2')['name'] ?? null);

		$record1 = $session1->getRepresentations()->get($user1)?->requireRootRecord();
		self::assertTrue($record1?->isClean());
		self::assertSame(1, $record1?->getValue('id'));
	}

	public function testSavepointOuterRollbackAndIntermediateSavepointRollbackSettleCorrectlyAndRemainRetryable(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$users = (new Registry())->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();

		$history = new FlushHistory();
		$outerSession = new Session($db->commandExecutor, observer: $history);
		$innerSession = new Session($db->commandExecutor);

		$outerRecord = RecordState::new($users, ['name' => 'Outer']);
		$innerRecord = RecordState::new($users, ['name' => 'Inner']);
		$outerSession->getRecords()->add($outerRecord);
		$innerSession->getRecords()->add($innerRecord);

		$outerResult = null;
		$innerResult = null;

		$db->connection->transaction(function () use ($db, $outerSession, $innerSession, &$outerResult, &$innerResult): void {
			$outerResult = $outerSession->flush('outer', allowSavepoint: true);

			try {
				$db->connection->transaction(function () use ($innerSession, &$innerResult): void {
					$innerResult = $innerSession->flush('inner', allowSavepoint: true);

					throw new RuntimeException('abort inner savepoint');
				});
			} catch (RuntimeException) {
			}
		});

		self::assertTrue($outerResult?->isCommitted());
		self::assertTrue($innerResult?->isRolledBack());
		self::assertTrue($outerRecord->isClean());
		self::assertTrue($innerRecord->isNew());
		self::assertFalse($innerRecord->hasValue('id'));
		self::assertFalse($innerSession->getContext()->isFlushPending());
		self::assertCount(1, $history);
		self::assertSame(['id' => 1, 'name' => 'Outer'], $db->fetchRow('SELECT * FROM users WHERE name = ?', ['Outer']));
		self::assertNull($db->fetchRow('SELECT * FROM users WHERE name = ?', ['Inner']));

		// Outer transaction rollback settles pending flush as RolledBack and keeps session retryable.
		$retrySession = new Session($db->commandExecutor, observer: $history);
		$retryRecord = RecordState::new($users, ['name' => 'Retryable']);
		$retrySession->getRecords()->add($retryRecord);
		$rolledBackResult = null;

		try {
			$db->connection->transaction(function () use ($retrySession, &$rolledBackResult): void {
				$rolledBackResult = $retrySession->flush('outer-abort', allowSavepoint: true);
				self::assertTrue($rolledBackResult->isPending());

				throw new RuntimeException('abort outer');
			});
		} catch (RuntimeException) {
		}

		self::assertTrue($rolledBackResult?->isRolledBack());
		self::assertTrue($retryRecord->isNew());
		self::assertFalse($retryRecord->hasValue('id'));
		self::assertFalse($retrySession->getContext()->isFlushPending());
		self::assertCount(1, $history);
		self::assertNull($db->fetchRow('SELECT * FROM users WHERE name = ?', ['Retryable']));

		// Retry outside transaction succeeds.
		$committed = $retrySession->flush('retry-succeeds');
		self::assertTrue($committed->isCommitted());
		self::assertSame('Retryable', $db->fetchRow('SELECT name FROM users WHERE name = ?', ['Retryable'])['name'] ?? null);
	}

	public function testSavepointDeferredForeignKeyFailureOnOuterCommitRollsBackAndUnlocksSession(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('PRAGMA foreign_keys = ON');
		$db->exec('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$db->exec('CREATE TABLE children (id INTEGER PRIMARY KEY AUTOINCREMENT, owner_id INTEGER REFERENCES owners(id) DEFERRABLE INITIALLY DEFERRED)');

		$children = (new Registry())->collection('children')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('owner_id', 'int')->end();

		$history = new FlushHistory();
		$session = new Session($db->commandExecutor, observer: $history);
		$child = RecordState::new($children, ['owner_id' => 99]);
		$session->getRecords()->add($child);

		$pendingResult = null;

		try {
			$db->connection->transaction(function () use ($session, &$pendingResult): void {
				$pendingResult = $session->flush('deferred-fk', allowSavepoint: true);
				self::assertTrue($pendingResult->isPending());
			});
			self::fail('Expected deferred FK PDOException on outer commit.');
		} catch (PDOException) {
		}

		self::assertTrue($pendingResult?->isRolledBack());
		self::assertTrue($child->isNew());
		self::assertFalse($child->hasValue('id'));
		self::assertFalse($session->getContext()->isFlushPending());
		self::assertTrue($history->isEmpty());
		self::assertNull($db->fetchRow('SELECT * FROM children'));
	}

	public function testRawPdoTransactionIsRejectedEvenWithAllowSavepointAndEmptyNestedFlushDefersCleanup(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$users = (new Registry())->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();

		$session = new Session($db->commandExecutor);
		$session->getRecords()->add(RecordState::new($users, ['name' => 'Raw']));

		$db->connection->nativeDriver()->beginTransaction();

		try {
			$this->expectException(PersistenceException::class);
			$this->expectExceptionMessage('managed outer transaction');
			$session->flush(allowSavepoint: true);
		} finally {
			if ($db->connection->nativeDriver()->inTransaction()) {
				$db->connection->nativeDriver()->rollBack();
			}
		}

		// Empty nested flush defers no-op clean transition until outer commit.
		$cleanSession = new Session($db->commandExecutor);
		$dirtyNoOp = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$dirtyNoOp->setValue('name', 'Temp');
		$dirtyNoOp->setValue('name', 'Ada');
		$cleanSession->getRecords()->add($dirtyNoOp);
		$emptyNestedResult = null;

		$db->connection->transaction(function () use ($cleanSession, $dirtyNoOp, &$emptyNestedResult): void {
			$emptyNestedResult = $cleanSession->flush('empty-nested', allowSavepoint: true);
			self::assertTrue($emptyNestedResult->isPending());
			self::assertTrue($dirtyNoOp->isDirty());
			self::assertTrue($cleanSession->getContext()->isFlushPending());
		});

		self::assertTrue($emptyNestedResult?->isCommitted());
		self::assertTrue($dirtyNoOp->isClean());
		self::assertFalse($cleanSession->getContext()->isFlushPending());
	}

	public function testPostCommitObserverListenerFailureKeepsCommittedResultAndUnlocksAllGuards(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$users = (new Registry())->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();

		$history = new FlushHistory();
		$unsubscribe = $history->onCommit(static function (): void {
			throw new RuntimeException('listener failed');
		});

		$session1 = new Session($db->commandExecutor, observer: $history);
		$session2 = new Session($db->commandExecutor);
		$session1->getRecords()->add(RecordState::new($users, ['name' => 'First']));
		$session2->getRecords()->add(RecordState::new($users, ['name' => 'Second']));

		$r1 = null;
		$r2 = null;

		try {
			$db->connection->transaction(function () use ($session1, $session2, &$r1, &$r2): void {
				$r1 = $session1->flush('s1', allowSavepoint: true);
				$r2 = $session2->flush('s2', allowSavepoint: true);
			});
			self::fail('Expected post-commit listener exception.');
		} catch (RuntimeException $exception) {
			self::assertSame('listener failed', $exception->getMessage());
		}

		// Both results settled as Committed, both sessions & history guards released, DB committed!
		self::assertTrue($r1?->isCommitted());
		self::assertTrue($r2?->isCommitted());
		self::assertFalse($session1->getContext()->isFlushPending());
		self::assertFalse($session2->getContext()->isFlushPending());
		self::assertCount(1, $history);
		self::assertSame('Second', $db->fetchRow('SELECT name FROM users WHERE name = ?', ['Second'])['name'] ?? null);

		// History guard is released so subsequent flushes work.
		$unsubscribe();
		$session1->getRecords()->add(RecordState::new($users, ['name' => 'Third']));
		$r3 = $session1->flush('after-listener-error');
		self::assertTrue($r3->isCommitted());
		self::assertCount(2, $history);
	}

	public function testSavepointRejectsNonLifecycleExecutorEvenWithAllowSavepoint(): void
	{
		$executor = new class () implements TransactionalCommandExecutorInterface {
			public function execute(CommandInterface $command): CommandResult
			{
				return new CommandResult(1);
			}

			public function isInTransaction(): ?bool
			{
				return true;
			}

			public function transaction(callable $callback): mixed
			{
				return $callback();
			}
		};

		$users = $this->users();
		$session = new Session($executor);
		$session->getRecords()->add(RecordState::new($users, ['name' => 'Ada']));

		$this->expectException(PersistenceException::class);
		$this->expectExceptionMessage('transaction-lifecycle-aware executor');

		(new FlushExecutor($executor))->flush($session->getContext(), allowSavepoint: true);
	}
}
