<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\History\FlushHistory;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushPlanTransformerInterface;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Session;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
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

		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->field('role', 'string')->end();
		$tokens = $definitions->collection('tokens')
			->primaryKey('id')
			->field('id', 'string')->generator(UuidGenerator::class, null, When::INSERT)->end()
			->field('label', 'string')->end();
		$memberships = $definitions->collection('memberships')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('status', 'string')->end();
		$auditLogs = $definitions->collection('audit_logs')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('event', 'string')->end();
		$users->hasMany('hooks', 'memberships')->innerKey('id')->outerKey('user_id')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$tokens = $registry->getCollection('tokens');
		$memberships = $registry->getCollection('memberships');
		$auditLogs = $registry->getCollection('audit_logs');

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

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');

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
		self::assertFalse($db->connection->isInTransaction());
		self::assertNull($db->fetchRow('SELECT * FROM users'));
		self::assertNull($db->fetchRow('SELECT * FROM posts'));
		self::assertTrue($history->isEmpty());
		self::assertFalse($session->getContext()->isFlushPending());

		// Admitted writes remain intact and retryable!
		$postDto->title = 'Allowed';
		$retryResult = $session->flush('retry', beforeCommit: static function (FlushResult $result): void {
			self::assertSame('Allowed', $result->getExecutedWrites()[1]->values['title'] ?? null);
		});

		self::assertCount(2, $retryResult->getExecutedWrites());
		self::assertCount(1, $history);
		self::assertSame('Allowed', $db->fetchRow('SELECT title FROM posts')['title'] ?? null);

		// Empty plan with beforeCommit still opens transaction and executes callback.
		$emptyCallbackSawTx = false;
		$emptyResult = $session->flush(
			'empty-hook',
			beforeCommit: static function (FlushResult $result) use ($db, &$emptyCallbackSawTx): void {
				$emptyCallbackSawTx = $db->connection->isInTransaction();
				self::assertSame([], $result->getExecutedWrites());
			},
		);

		self::assertTrue($emptyCallbackSawTx);
		self::assertSame([], $emptyResult->getExecutedWrites());
		self::assertFalse($db->connection->isInTransaction());
	}

	public function testActiveTransactionIsRejectedByOutermostFlush(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$users = (new Definitions())->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end()->build()->getCollection('users');

		$session = new Session($db->commandExecutor);
		$session->getRecords()->add(RecordState::new($users, ['name' => 'Nested']));

		$db->connection->transaction(function () use ($session): void {
			try {
				$session->flush('nested');
				self::fail('Expected active transaction to be rejected.');
			} catch (PersistenceException $exception) {
				self::assertStringContainsString('outermost transaction', $exception->getMessage());
			}
		});

		$db->connection->nativeDriver()->beginTransaction();

		try {
			$this->expectException(PersistenceException::class);
			$this->expectExceptionMessage('outermost transaction');
			$session->flush('raw-nested');
		} finally {
			if ($db->connection->nativeDriver()->inTransaction()) {
				$db->connection->nativeDriver()->rollBack();
			}
		}
	}

	public function testPostCommitObserverListenerFailureUnlocksSessionAndHistoryAfterCommit(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$users = (new Definitions())->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end()->build()->getCollection('users');

		$history = new FlushHistory();
		$unsubscribe = $history->onCommit(static function (): void {
			throw new RuntimeException('listener failed');
		});

		$session = new Session($db->commandExecutor, observer: $history);
		$first = RecordState::new($users, ['name' => 'First']);
		$session->getRecords()->add($first);

		try {
			$session->flush('s1');
			self::fail('Expected post-commit listener exception.');
		} catch (RuntimeException $exception) {
			self::assertSame('listener failed', $exception->getMessage());
		}

		self::assertTrue($first->isClean());
		self::assertFalse($session->getContext()->isFlushPending());
		self::assertCount(1, $history);
		self::assertSame('First', $db->fetchRow('SELECT name FROM users WHERE id = 1')['name'] ?? null);

		// History and session guards are released so subsequent flushes succeed.
		$unsubscribe();
		$session->getRecords()->add(RecordState::new($users, ['name' => 'Second']));
		$r2 = $session->flush('after-listener-error');
		self::assertCount(1, $r2->getExecutedWrites());
		self::assertCount(2, $history);
	}

	public function testFlushResultExposesChangeSetForRecordRelationOnlyAndEmptyFlushes(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE post_tags (post_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (post_id, tag_id))');
		$db->exec("INSERT INTO posts (id, title) VALUES (1, 'Existing')");
		$db->exec("INSERT INTO tags (id, name) VALUES (10, 'php')");

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();
		$tags = $definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$definitions->collection('post_tags')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$posts->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('post_tags')
				->innerKey('post_id')
				->outerKey('tag_id')
				->end();
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$tags = $registry->getCollection('tags');

		$session = new Session($db->commandExecutor);
		$post = RecordState::clean($posts->getKey(1), ['id' => 1, 'title' => 'Existing']);
		$tag = RecordState::clean($tags->getKey(10), ['id' => 10, 'name' => 'php']);
		$session->getRecords()->add($post);
		$session->getRecords()->add($tag);
		$session->relation($post, 'tags')->attach($tag);

		// Relation-only flush: post emits no write, yet FlushResult::getChangeSet() exposes the owner and relation change.
		$relationResult = $session->flush();
		self::assertCount(1, $relationResult->getExecutedWrites());
		self::assertSame('post_tags', $relationResult->getExecutedWrites()[0]->collection->getName());
		self::assertCount(1, $relationResult->getChangeSet()->getRelationChanges());
		$change = $relationResult->getChangeSet()->getRelationChanges()[0];
		self::assertInstanceOf(ToManyRelationChange::class, $change);
		self::assertSame($post->getStateHash(), $change->getOwner()->getStateHash());
		self::assertSame('tags', $change->getRelationName());
		self::assertCount(1, $change->getAdded());
		self::assertSame($tag->getStateHash(), $change->getAdded()[0]->getStateHash());

		// Empty flush still exposes an empty ChangeSet.
		$emptyResult = $session->flush();
		self::assertTrue($emptyResult->getChangeSet()->isEmpty());
		self::assertSame([], $emptyResult->getExecutedWrites());
	}
}
