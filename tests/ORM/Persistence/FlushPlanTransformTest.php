<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\History\FlushHistory;
use ON\Data\ORM\History\FlushReverter;
use ON\Data\ORM\Persistence\ChangeSet;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\FlushCompiler;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushPlanTransformerInterface;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Persistence\RowTarget;
use ON\Data\ORM\Record\RecordLifecycle;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Session;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\Assert;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use Tests\ON\Data\Support\RecordingCommandExecutor;
use Tests\ON\Data\Support\Relation\RecordingRelationPersistencePlanner;

#[RequiresPhpExtension('pdo_sqlite')]
final class FlushPlanTransformTest extends TestCase
{
	use OrmFixture;

	protected function setUp(): void
	{
		RecordingRelationPersistencePlanner::reset();
	}

	public function testTransformerRunsAfterNoOpEliminationAndCanAppendMultipleAnonymousWritesInOrder(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, updated_at TEXT)');
		$db->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, action TEXT NOT NULL)');
		$db->exec("INSERT INTO users (id, name, updated_at) VALUES (1, 'Ada', NULL)");

		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->field('updated_at', 'string')->nullable(true)->end();
		$auditLogs = $definitions->collection('audit_logs')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('action', 'string')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$auditLogs = $registry->getCollection('audit_logs');

		$seenWrites = 0;
		$transformer = new class ($auditLogs, $seenWrites) implements FlushPlanTransformerInterface {
			public function __construct(
				private readonly CollectionInterface $auditLogs,
				private int &$seenWrites,
			) {
			}

			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					++$this->seenWrites;
					$draft->replace($id, $write->withValue('updated_at', '2026-01-01T00:00:00Z'));
				}

				$draft->append(RowEffect::insert($this->auditLogs, ['action' => 'first']));
				$draft->append(RowEffect::insert($this->auditLogs, ['action' => 'second']));
			}
		};

		// No-op dirty write is eliminated BEFORE transform, so transformer sees an empty draft and appends two anonymous audit logs.
		$session = new Session($db->commandExecutor);
		$userRecord = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada', 'updated_at' => null]);
		$userRecord->setValue('name', 'Temp');
		$userRecord->setValue('name', 'Ada');
		$session->getRecords()->add($userRecord);

		$result = $session->flush('noop-with-audit', $transformer);

		self::assertSame(0, $seenWrites);
		self::assertTrue($userRecord->isClean());
		self::assertSame(['id' => 1, 'name' => 'Ada', 'updated_at' => null], $db->fetchRow('SELECT * FROM users WHERE id = 1'));
		self::assertCount(2, $result->getExecutedWrites());
		self::assertSame('first', $db->fetchRow('SELECT action FROM audit_logs WHERE id = 1')['action'] ?? null);
		self::assertSame('second', $db->fetchRow('SELECT action FROM audit_logs WHERE id = 2')['action'] ?? null);
	}

	public function testTransformerChainComposesSoftDeletesTimestampsTenantAndAuditable(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, title TEXT NOT NULL, updated_at TEXT, deleted_at TEXT)');
		$db->exec('CREATE TABLE audit_logs (id INTEGER PRIMARY KEY AUTOINCREMENT, entity_id INTEGER NOT NULL, action TEXT NOT NULL)');
		$db->exec("INSERT INTO posts (id, tenant_id, title, updated_at, deleted_at) VALUES (1, 42, 'Hello', NULL, NULL)");

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->end()
			->field('title', 'string')->end()
			->field('updated_at', 'string')->nullable(true)->end()
			->field('deleted_at', 'string')->nullable(true)->end();
		$auditLogs = $definitions->collection('audit_logs')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('entity_id', 'int')->end()
			->field('action', 'string')->end();
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$auditLogs = $registry->getCollection('audit_logs');

		$softDelete = new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					if ($write->operation === RowEffectOperation::Delete && $write->collection->hasField('deleted_at')) {
						$draft->replace($id, $write->toUpdate(['deleted_at' => '2026-06-01T12:00:00Z'], removesRecord: true));
					}
				}
			}
		};
		$timestamps = new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					if (($write->operation === RowEffectOperation::Insert || $write->operation === RowEffectOperation::Update) && $write->collection->hasField('updated_at')) {
						$draft->replace($id, $write->withValue('updated_at', '2026-06-01T12:00:00Z'));
					}
				}
			}
		};
		$tenantGuard = new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					if ($write->operation === RowEffectOperation::Update && $write->collection->hasField('tenant_id')) {
						$draft->replace($id, $write->where($write->field('tenant_id')->eq(42)));
					}
				}
			}
		};
		$auditable = new class ($auditLogs) implements FlushPlanTransformerInterface {
			public function __construct(private readonly CollectionInterface $auditLogs)
			{
			}

			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					if ($write->collection === $this->auditLogs) {
						continue;
					}
					$entityId = $write->record?->getKey()?->getValues()['id'] ?? $write->record?->getValueRef('id');
					$draft->append(
						RowEffect::insert($this->auditLogs, [
							'entity_id' => $entityId,
							'action' => $write->removesRecord ? 'soft_delete' : $write->operation->value,
						])->after($id),
					);
				}
			}
		};

		$composite = new class ([$softDelete, $timestamps, $tenantGuard, $auditable]) implements FlushPlanTransformerInterface {
			/** @param list<FlushPlanTransformerInterface> $transformers */
			public function __construct(private readonly array $transformers)
			{
			}

			public function transform(FlushDraft $draft): void
			{
				foreach ($this->transformers as $transformer) {
					$transformer->transform($draft);
				}
			}
		};

		$history = new FlushHistory();
		$session = new Session($db->commandExecutor, observer: $history);
		$reverter = new FlushReverter($history, $db->commandExecutor);

		$row = $db->fetchRow('SELECT * FROM posts WHERE id = 1');
		self::assertNotNull($row);
		$postRecord = RecordState::clean($posts->getKey(1), $row);
		$postDto = $this->representation($row);
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('id', $posts, 'id'));
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));
		$this->adoptWithRecord($session, $postDto, $schema, $postRecord);

		$session->remove($postDto);
		$session->flush('soft-delete-post', $composite);

		self::assertNull($session->getRecords()->getByKey($posts->getKey(1)));
		self::assertNull($session->getRecords()->getByStateHash($postRecord->getStateHash()));
		self::assertFalse($session->getRepresentations()->has($postDto));
		self::assertTrue($postRecord->isRemoved());

		$dbPost = $db->fetchRow('SELECT * FROM posts WHERE id = 1');
		self::assertSame([
			'id' => 1,
			'tenant_id' => 42,
			'title' => 'Hello',
			'updated_at' => '2026-06-01T12:00:00Z',
			'deleted_at' => '2026-06-01T12:00:00Z',
		], $dbPost);
		self::assertSame(['id' => 1, 'entity_id' => 1, 'action' => 'soft_delete'], $db->fetchRow('SELECT * FROM audit_logs WHERE id = 1'));

		// FlushHistory captured a reversible UPDATE; reverting restores deleted_at and updated_at to NULL.
		$latestCommit = $history->latest();
		self::assertNotNull($latestCommit);
		self::assertTrue($latestCommit->isReversible());
		$reverter->revertLast();
		self::assertSame([
			'id' => 1,
			'tenant_id' => 42,
			'title' => 'Hello',
			'updated_at' => null,
			'deleted_at' => null,
		], $db->fetchRow('SELECT * FROM posts WHERE id = 1'));
		self::assertNull($db->fetchRow('SELECT * FROM audit_logs'));
	}

	public function testZeroRowSoftDeleteEvictsStaleRecordWithoutMarkingRemovedAndDowngradesRelation(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, user_id INTEGER REFERENCES users(id), version INTEGER NOT NULL, deleted_at TEXT)');
		$db->exec("INSERT INTO users VALUES (1, 'Ada')");
		$db->exec('INSERT INTO profiles VALUES (10, 1, 2, NULL)');

		$definitions = new Definitions();
		$profiles = $definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->nullable(true)->end()
			->field('version', 'int')->end()
			->field('deleted_at', 'string')->nullable(true)->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->exclusive(true);
		$registry = $definitions->build();
		$profiles = $registry->getCollection('profiles');
		$users = $registry->getCollection('users');

		$session = new Session($db->commandExecutor);
		$user = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$otherUser = RecordState::clean($users->getKey(2), ['id' => 2, 'name' => 'Grace']);
		$staleProfile = RecordState::clean($profiles->getKey(10), ['id' => 10, 'user_id' => 1, 'version' => 1, 'deleted_at' => null]);
		$profileDto = $this->representation(['id' => 10]);
		$profileSchema = new RepresentationSchema($profiles);
		$profileSchema->addField(new RepresentationFieldSchema('id', $profiles, 'id'));

		$session->getRecords()->add($user);
		$session->getRecords()->add($otherUser);
		$this->adoptWithRecord($session, $profileDto, $profileSchema, $staleProfile);
		$profileRel = ToOneRelationState::known($user, 'profile', $staleProfile);
		$observerRel = ToOneRelationState::known($otherUser, 'profile', $staleProfile);
		$session->getRelations()->add($profileRel);
		$session->getRelations()->add($observerRel);
		$profileRel->clear();

		$transformer = new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					if ($write->operation === RowEffectOperation::Delete) {
						$draft->replace(
							$id,
							$write->toUpdate(
								['deleted_at' => '2026-06-01T00:00:00Z'],
								[$write->field('version')->eq(1)],
								removesRecord: true,
								expectedAffectedRows: ExpectedAffectedRows::zeroOrOne(),
							),
						);
					}
				}
			}
		};

		$result = $session->flush('stale-soft-delete', $transformer);

		self::assertCount(1, $result->getExecutedWrites());
		$receipt = $result->getExecutedWrites()[0];
		self::assertSame(0, $receipt->getAffectedRows());
		self::assertFalse($receipt->wasApplied());
		self::assertTrue($receipt->removesRecord);

		// Evicted without markRemoved(), DTO removed, and clean referencing ToOne relation downgraded from Known to Unknown.
		self::assertFalse($staleProfile->isRemoved());
		self::assertNull($session->getRecords()->getByStateHash($staleProfile->getStateHash()));
		self::assertFalse($session->getRepresentations()->has($profileDto));
		self::assertSame(RelationLoadKnowledge::Unknown, $observerRel->getLoadKnowledge());
		self::assertNull($observerRel->getTarget());
	}

	public function testRemovingUpdateWithOnlyDatabaseGeneratedFieldThrowsInvalidCommandException(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('deleted_at', 'string')->generator(DatabaseGenerator::class, null, When::UPDATE)->end();
		$registry = $definitions->build();
		$items = $registry->getCollection('items');

		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::clean($items->getKey(1), ['id' => 1, 'deleted_at' => null]);
		$session->getRecords()->add($record);
		$session->remove($record);

		$transformer = new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					$draft->replace($id, $write->toUpdate(['deleted_at' => 'now'], removesRecord: true));
				}
			}
		};

		$this->expectException(InvalidCommandException::class);
		$this->expectExceptionMessage('has no writable field changes left to execute');

		$session->flush(transformer: $transformer);
	}

	public function testHasOneExclusiveSoftDeletePreservesOrderingBeforeReplacementAssignment(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, user_id INTEGER REFERENCES users(id), bio TEXT NOT NULL, deleted_at TEXT)');
		$db->exec('CREATE UNIQUE INDEX idx_active_profile ON profiles (user_id) WHERE deleted_at IS NULL');
		$db->exec("INSERT INTO users VALUES (1, 'Ada')");
		$db->exec("INSERT INTO profiles VALUES (10, 1, 'Old', NULL), (20, NULL, 'New', NULL)");

		$definitions = new Definitions();
		$profiles = $definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->nullable(true)->end()
			->field('bio', 'string')->end()
			->field('deleted_at', 'string')->nullable(true)->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->exclusive(true);
		$registry = $definitions->build();
		$profiles = $registry->getCollection('profiles');
		$users = $registry->getCollection('users');

		$session = new Session($db->commandExecutor);
		$user = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$oldProfile = RecordState::clean($profiles->getKey(10), ['id' => 10, 'user_id' => 1, 'bio' => 'Old', 'deleted_at' => null]);
		$newProfile = RecordState::clean($profiles->getKey(20), ['id' => 20, 'user_id' => null, 'bio' => 'New', 'deleted_at' => null]);
		$session->getRecords()->add($user);
		$session->getRecords()->add($oldProfile);
		$session->getRecords()->add($newProfile);
		$rel = ToOneRelationState::known($user, 'profile', $oldProfile);
		$session->getRelations()->add($rel);
		$rel->set($newProfile);

		$softDelete = new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					if ($write->operation === RowEffectOperation::Delete) {
						$draft->replace($id, $write->toUpdate(['deleted_at' => '2026-06-01T00:00:00Z'], removesRecord: true));
					}
				}
			}
		};

		$result = $session->flush('replace-soft-delete', $softDelete);

		self::assertCount(2, $result->getExecutedWrites());
		self::assertSame(['id' => 10], $result->getExecutedWrites()[0]->identity);
		self::assertTrue($result->getExecutedWrites()[0]->removesRecord);
		self::assertSame(['id' => 20], $result->getExecutedWrites()[1]->identity);
		self::assertFalse($result->getExecutedWrites()[1]->removesRecord);
		self::assertSame('2026-06-01T00:00:00Z', $db->fetchRow('SELECT deleted_at FROM profiles WHERE id = 10')['deleted_at'] ?? null);
		self::assertSame(1, $db->fetchRow('SELECT user_id FROM profiles WHERE id = 20')['user_id'] ?? null);
	}

	public function testTransformedGeneratedFieldInvalidatesKnownValueRefAndDefersUniqueAndAgreementResolution(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('tenant_id', 'int')->generator(TransformFixedTenantGenerator::class, 20, When::UPDATE)->end()
			->field('code', 'string')->end();
		$tags = $definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('tenant_id', 'int')->end();
		$through = $definitions->collection('user_tag')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();

		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end()
			->persistencePlanner(TransformSharedTenantPlanner::class);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$tags = $registry->getCollection('tags');
		$through = $registry->getCollection('user_tag');

		// Before transform, user has only a Delete write; soft-delete turns it into Update (activating When::UPDATE on tenant_id),
		// OR an appended Update on user activates When::UPDATE so user.tenant_id is no longer concretely 10.
		$user = RecordSnapshot::clean($users->getKey(1), ['id' => 1, 'tenant_id' => 10, 'code' => 'a']);
		$tag = RecordSnapshot::clean($tags->getKey(2), ['id' => 2, 'tenant_id' => 20]);

		// Pre-transform, user is clean and tag has tenant_id=20 while user snapshot had tenant_id=10.
		// Without an update on $user, compiler would fail concrete mismatch (10 vs 20).
		// Wait: buildPlannedStateMaps runs on initial collected effects, so let's test BOTH:
		// 1) User starts clean with tenant_id=10, transformer appends an Update on $user which makes tenant_id deferred (When::UPDATE -> 20 at execution).
		$cleanTagSameTenant = RecordSnapshot::clean($tags->getKey(3), ['id' => 3, 'tenant_id' => 10]);
		$compiler = new FlushCompiler();

		$plan = $compiler->compile(
			new ChangeSet(
				[],
				[new ToManyRelationChange($user, 'tags', [], [$cleanTagSameTenant], [], RelationLoadKnowledge::Unknown)],
				[$user, $cleanTagSameTenant],
			),
			new class ($users, $user) implements FlushPlanTransformerInterface {
				public function __construct(
					private readonly CollectionInterface $users,
					private readonly RecordSnapshot $user,
				) {
				}

				public function transform(FlushDraft $draft): void
				{
					$draft->append(RowEffect::update($this->user, ['code' => 'b']));
				}
			},
		);

		self::assertCount(2, $plan->getWrites());
		// First write must be user Update because through Insert references user.tenant_id which is now deferred!
		self::assertSame($users, $plan->getWrites()[0]->collection);
		self::assertSame($through, $plan->getWrites()[1]->collection);
		self::assertCount(1, $plan->getWrites()[1]->valueAgreements);
	}

	public function testTransformerMutatingUniqueKeyRecomputesCanonicalSignatureAndDetectsCollision(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$through = $definitions->collection('user_code_log')
			->field('code', 'string')->end()
			->field('note', 'string')->end();
		$users->hasMany('logs', 'user_code_log')->innerKey('code')->outerKey('code')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$through = $registry->getCollection('user_code_log');

		$user1 = RecordSnapshot::clean($users->getKey(1), ['id' => 1, 'code' => 'alpha']);
		RecordingRelationPersistencePlanner::$effectsCallback = static fn (): iterable => [
			RowEffect::insert(RowTarget::unique($through, ['code' => $user1->getValueRef('code')]), ['code' => $user1->getValueRef('code'), 'note' => 'from-rel']),
		];

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('duplicate writes targeting unique row');

		(new FlushCompiler())->compile(
			new ChangeSet(
				[],
				[new ToManyRelationChange($user1, 'logs', [], [], [], RelationLoadKnowledge::Unknown)],
				[$user1],
			),
			new class ($users, $through, $user1) implements FlushPlanTransformerInterface {
				public function __construct(
					private readonly CollectionInterface $users,
					private readonly CollectionInterface $through,
					private readonly RecordSnapshot $user1,
				) {
				}

				public function transform(FlushDraft $draft): void
				{
					// Change user1.code from 'alpha' to 'beta', and append another unique write targeting 'beta'.
					$draft->append(RowEffect::update($this->user1, ['code' => 'beta']));
					$draft->append(RowEffect::insert(
						RowTarget::unique($this->through, ['code' => 'beta']),
						['code' => 'beta', 'note' => 'extra'],
					));
				}
			},
		);
	}

	public function testStrippedNoOpValueRefInvalidatedByTransformThrowsStateException(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->nullable(true)->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');

		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$post = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'user_id' => 10]);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("Flush transform invalidated eliminated no-op write on 'posts.user_id'");

		// Attaching already-matching post to owner strips posts.user_id=ValueRef(owner.id) as a no-op,
		// then transformer deletes owner in the same flush.
		(new FlushCompiler())->compile(
			new ChangeSet(
				[],
				[new ToManyRelationChange($owner, 'posts', [], [$post], [], RelationLoadKnowledge::Unknown)],
				[$owner, $post],
			),
			new class ($users, $owner) implements FlushPlanTransformerInterface {
				public function __construct(
					private readonly CollectionInterface $users,
					private readonly RecordSnapshot $owner,
				) {
				}

				public function transform(FlushDraft $draft): void
				{
					$draft->append(RowEffect::delete($this->owner));
				}
			},
		);
	}

	public function testPreTransformMergedAgreementCatchesPostTransformConflict(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('tag_code', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('id')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');

		$u1 = RecordSnapshot::clean($users->getKey(1), ['id' => 1, 'code' => 'same']);
		$u2 = RecordSnapshot::clean($users->getKey(2), ['id' => 2, 'code' => 'same']);
		$post = RecordSnapshot::clean($posts->getKey(9), ['id' => 9, 'tag_code' => null]);

		RecordingRelationPersistencePlanner::$effectsCallback = static fn (mixed $rel, RelationChange $change): iterable => [
			RowEffect::update($post, ['tag_code' => $change->getOwner()->getValueRef('code')]),
		];

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Conflicting values for shared field 'posts.tag_code'");

		(new FlushCompiler())->compile(
			new ChangeSet(
				[],
				[
					new ToManyRelationChange($u1, 'posts', [], [], [], RelationLoadKnowledge::Unknown),
					new ToManyRelationChange($u2, 'posts', [], [], [], RelationLoadKnowledge::Unknown),
				],
				[$u1, $u2, $post],
			),
			new class ($users, $u2) implements FlushPlanTransformerInterface {
				public function __construct(
					private readonly CollectionInterface $users,
					private readonly RecordSnapshot $u2,
				) {
				}

				public function transform(FlushDraft $draft): void
				{
					$draft->append(RowEffect::update($this->u2, ['code' => 'changed']));
				}
			},
		);
	}

	public function testRemovingScalarWriteLeavesRecordPendingAndAllowsCleanRetry(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Old']);
		$dto = $this->representation(['name' => 'New']);
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$state = $this->tracked($dto, $schema, [$record]);

		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$session->getRecords()->add($record);
		$session->adopt($dto, $state);

		$suppressOnce = new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $_) {
					$draft->remove($id);
				}
			}
		};

		$result1 = $session->flush('suppressed', $suppressOnce);
		self::assertSame([], $executor->getCommands());
		self::assertSame([], $result1->getExecutedWrites());
		self::assertSame('Old', $record->getValue('name'));
		self::assertSame('Old', $state->getBaseline('name'));
		self::assertTrue($record->isClean());

		// Second flush without suppression executes the pending DTO edit.
		$result2 = $session->flush('committed');
		self::assertCount(1, $executor->getCommands());
		self::assertCount(1, $result2->getExecutedWrites());
		self::assertSame('New', $record->getValue('name'));
		self::assertSame('New', $state->getBaseline('name'));
	}

	public function testDraftRejectsRelationRemovalDuplicateAppendUnmanagedTargetDroppedGuardsAndStagedFields(): void
	{
		[$users, $posts] = $this->usersAndPosts();
		$user = RecordSnapshot::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$post = new RecordSnapshot(
			$posts,
			$posts->getKey(5),
			$posts->getKey(5)->getHash(),
			RecordLifecycle::DIRTY,
			['id' => 5, 'user_id' => null, 'title' => 'Old'],
			['id' => 5, 'user_id' => null, 'title' => 'New'],
		);
		$compiler = new FlushCompiler();

		// Cannot remove relation-origin write.
		try {
			$compiler->compile(
				new ChangeSet(
					[],
					[new ToManyRelationChange($user, 'posts', [], [$post], [], RelationLoadKnowledge::Unknown)],
					[$user, $post],
				),
				new class () implements FlushPlanTransformerInterface {
					public function transform(FlushDraft $draft): void
					{
						foreach ($draft as $id => $_) {
							$draft->remove($id);
						}
					}
				},
			);
			self::fail('Expected relation-origin removal rejection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('contributed by relation changes', $exception->getMessage());
		}

		// Cannot append unmanaged snapshot.
		$unmanaged = RecordSnapshot::clean($posts->getKey(99), ['id' => 99, 'title' => 'Ghost']);

		try {
			$compiler->compile(
				new ChangeSet([$post]),
				new class ($posts, $unmanaged) implements FlushPlanTransformerInterface {
					public function __construct(
						private readonly CollectionInterface $posts,
						private readonly RecordSnapshot $unmanaged,
					) {
					}

					public function transform(FlushDraft $draft): void
					{
						$draft->append(RowEffect::update($this->unmanaged, ['title' => 'Fail']));
					}
				},
			);
			self::fail('Expected unmanaged RecordSnapshot append rejection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('not managed by the ChangeSet', $exception->getMessage());
		}

		// Cannot drop staged dirty field during replace().
		try {
			$compiler->compile(
				new ChangeSet([$post]),
				new class ($posts, $post) implements FlushPlanTransformerInterface {
					public function __construct(
						private readonly CollectionInterface $posts,
						private readonly RecordSnapshot $post,
					) {
					}

					public function transform(FlushDraft $draft): void
					{
						foreach ($draft as $id => $_) {
							$draft->replace($id, RowEffect::update($this->post, ['user_id' => 2]));
						}
					}
				},
			);
			self::fail('Expected dropped staged field rejection.');
		} catch (StateException $exception) {
			self::assertStringContainsString("cannot drop staged field 'title'", $exception->getMessage());
		}

		// Cannot drop guard condition during replace().
		$definitions = new Definitions();
		$gPosts = $definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end()->field('title', 'string')->end();
		$gUsers = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$gUsers->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$usersWithGuards = $definitions->build();
		$gPosts = $usersWithGuards->getCollection('posts');
		$gUsers = $usersWithGuards->getCollection('users');
		$gSource = new CollectionFieldSource($gPosts);
		$guard = $gSource->field('user_id')->eq(1);
		$gPost = RecordSnapshot::clean($gPosts->getKey(5), ['id' => 5, 'user_id' => 1, 'title' => 'T']);
		RecordingRelationPersistencePlanner::$effectsCallback = static fn (): iterable => [
			RowEffect::update($gPost, ['title' => 'Guarded'], [$guard], fieldSource: $gSource),
		];

		try {
			$compiler->compile(
				new ChangeSet(
					[],
					[new ToManyRelationChange(RecordSnapshot::clean($gUsers->getKey(1), ['id' => 1]), 'posts', [], [], [], RelationLoadKnowledge::Unknown)],
					[$gPost],
				),
				new class ($gPosts, $gPost) implements FlushPlanTransformerInterface {
					public function __construct(
						private readonly CollectionInterface $posts,
						private readonly RecordSnapshot $post,
					) {
					}

					public function transform(FlushDraft $draft): void
					{
						foreach ($draft as $id => $_) {
							$draft->replace($id, RowEffect::update($this->post, ['title' => 'Unguarded']));
						}
					}
				},
			);
			self::fail('Expected guard removal rejection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('cannot remove existing guard conditions', $exception->getMessage());
		}
	}

	public function testValidationRulesEnforceSoftDeleteConflictsAndRemovedNewInserts(): void
	{
		[$users, $posts] = $this->usersAndPosts();
		$compiler = new FlushCompiler();

		// DeletionConflictRule rejects non-removing write referencing a soft-deleted record.
		$user = new RecordSnapshot(
			$users,
			$users->getKey(1),
			$users->getKey(1)->getHash(),
			RecordLifecycle::REMOVED,
			['id' => 1, 'name' => 'Ada', 'deleted_at' => null],
			['id' => 1, 'name' => 'Ada', 'deleted_at' => null],
		);
		$newPost = RecordSnapshot::new($posts, ['title' => 'Orphan', 'user_id' => $user->getValueRef('id')]);

		try {
			$compiler->compile(
				new ChangeSet([$user, $newPost]),
				new class () implements FlushPlanTransformerInterface {
					public function transform(FlushDraft $draft): void
					{
						foreach ($draft as $id => $write) {
							if ($write->operation === RowEffectOperation::Delete) {
								$draft->replace($id, $write->toUpdate(['deleted_at' => '2026-06-01'], removesRecord: true));
							}
						}
					}
				},
			);
			self::fail('Expected DeletionConflictRule rejection against soft-deleted record.');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for deletion while another relation writes to it', $exception->getMessage());
		}

		// ResolvableKeyReferenceRule rejects surviving ValueRef to a NEW insert that was removed from FlushDraft.
		$newUser = RecordSnapshot::new($users, ['name' => 'NewUser']);
		$referencingPost = RecordSnapshot::new($posts, ['title' => 'Child', 'user_id' => $newUser->getValueRef('id')]);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('has no active insert to resolve field');

		$compiler->compile(
			new ChangeSet([$newUser, $referencingPost]),
			new class ($users) implements FlushPlanTransformerInterface {
				public function __construct(private readonly CollectionInterface $users)
				{
				}

				public function transform(FlushDraft $draft): void
				{
					foreach ($draft as $id => $write) {
						if ($write->collection === $this->users) {
							$draft->remove($id);
						}
					}
				}
			},
		);
	}

	public function testFlushReconcilesDtoAndBaselineWhenTransformerOverridesEditedField(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Original']);
		$dto = $this->representation(['name' => '  Ada  ']);
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$state = $this->tracked($dto, $schema, [$record]);

		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$session->getRecords()->add($record);
		$session->adopt($dto, $state);

		$trimmer = new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					if (isset($write->values['name']) && is_string($write->values['name'])) {
						$draft->replace($id, $write->withValue('name', trim($write->values['name'])));
					}
				}
			}
		};

		$session->flush('trim-name', $trimmer);

		self::assertSame('Ada', $record->getValue('name'));
		self::assertSame('Ada', $dto->name);
		self::assertSame('Ada', $state->getBaseline('name'));
		self::assertCount(1, $executor->getCommands());

		// Flushing again without touching DTO must be a clean no-op without SyncException.
		$second = $session->flush('noop', $trimmer);
		self::assertSame([], $second->getExecutedWrites());
		self::assertCount(1, $executor->getCommands());
	}

	public function testAppendSupportsTargetingCleanKeyedManagedSnapshot(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, touch_count INTEGER NOT NULL)');
		$db->exec("INSERT INTO users VALUES (1, 'Ada', 0), (2, 'Grace', 5)");

		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->field('touch_count', 'int')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$session = new Session($db->commandExecutor);
		$cleanTarget = RecordState::clean($users->getKey(2), ['id' => 2, 'name' => 'Grace', 'touch_count' => 5]);
		$dirtyUser = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada', 'touch_count' => 0]);
		$dirtyUser->setValue('name', 'Ada Lovelace');
		$session->getRecords()->add($dirtyUser);
		$session->getRecords()->add($cleanTarget);

		$transformer = new class ($users, $cleanTarget->getStateHash()) implements FlushPlanTransformerInterface {
			public function __construct(
				private readonly CollectionInterface $users,
				private readonly string $targetHash,
			) {
			}

			public function transform(FlushDraft $draft): void
			{
				$snapshot = $draft->getChangeSet()->getRecord($this->targetHash);
				TestCase::assertInstanceOf(RecordSnapshot::class, $snapshot);
				$draft->append(RowEffect::update($snapshot, ['touch_count' => 6]));
			}
		};

		$result = $session->flush('append-clean', $transformer);

		self::assertCount(2, $result->getExecutedWrites());
		self::assertSame(6, $cleanTarget->getValue('touch_count'));
		self::assertTrue($cleanTarget->isClean());
		self::assertSame(6, $db->fetchRow('SELECT touch_count FROM users WHERE id = 2')['touch_count'] ?? null);
	}

	public function testRowEffectConstructorAndDraftExecutableTargetInvariants(): void
	{
		$users = $this->users();
		$record = RecordSnapshot::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$keylessNew = RecordSnapshot::new($users, ['name' => 'New']);
		$otherCollection = (new Definitions())->collection('other')->primaryKey('id')->field('id', 'int')->end()
			->end()->build()->getCollection('other');
		$source = new CollectionFieldSource($users);

		// Relation planners emit RowEffect::update() against keyless NEW records before merging.
		$preMergeUpdate = RowEffect::update($keylessNew, ['name' => 'FK']);
		self::assertSame($keylessNew, $preMergeUpdate->record);

		$cases = [
			'insert with conditions' => static fn () => new RowEffect(
				RowEffectOperation::Insert,
				$users,
				['name' => 'A'],
				[$source->field('id')->eq(1)],
			),
			'insert with removesRecord true' => static fn () => new RowEffect(
				RowEffectOperation::Insert,
				$users,
				['name' => 'A'],
				removesRecord: true,
			),
			'delete with removesRecord false' => static fn () => new RowEffect(
				RowEffectOperation::Delete,
				$record,
				removesRecord: false,
			),
			'delete with values' => static fn () => new RowEffect(
				RowEffectOperation::Delete,
				$record,
				['name' => 'X'],
			),
			'update with empty values' => static fn () => RowEffect::update($record, []),
			'update without target' => static fn () => new RowEffect(
				RowEffectOperation::Update,
				RowTarget::collection($users),
				['name' => 'X'],
			),
			'mismatched fieldSource' => static fn () => new RowEffect(
				RowEffectOperation::Update,
				$record,
				['name' => 'X'],
				fieldSource: new CollectionFieldSource($otherCollection),
			),
			'keyless record update executable target' => static fn () => $preMergeUpdate->assertExecutableTarget(),
			'insert toUpdate' => static fn () => RowEffect::insert($users, ['name' => 'A'])->toUpdate(['name' => 'B']),
		];

		foreach ($cases as $label => $factory) {
			try {
				$factory();
				self::fail("Expected InvalidCommandException for: {$label}");
			} catch (InvalidCommandException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testFreshReplacementPreservesOrderingAndAgreementsAndDraftIdsOrderAnonymousWrites(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->end()
			->field('name', 'string')->end();
		$tags = $definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end();
		$userTag = $definitions->collection('user_tag')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$auditLogs = $definitions->collection('audit_logs')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('event', 'string')->end();
		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$tags = $registry->getCollection('tags');
		$auditLogs = $registry->getCollection('audit_logs');

		$owner = RecordSnapshot::new($users, ['tenant_id' => 7, 'name' => 'Ada']);
		$tag = RecordSnapshot::clean($tags->getKey(3), ['id' => 3]);

		$plan = (new FlushCompiler())->compile(
			new ChangeSet(
				[$owner],
				[new ToManyRelationChange($owner, 'tags', [], [$tag], [], RelationLoadKnowledge::Unknown)],
				[$owner, $tag],
			),
			new class ($auditLogs) implements FlushPlanTransformerInterface {
				public function __construct(private readonly CollectionInterface $auditLogs)
				{
				}

				public function transform(FlushDraft $draft): void
				{
					$throughId = null;
					foreach ($draft as $id => $write) {
						if ($write->collection->getName() === 'user_tag') {
							$throughId = $id;
							// Fresh replacement without calling withValue() must preserve prior ->after() and valueAgreements.
							$draft->replace($id, RowEffect::insert(
								$write->target,
								[...$write->values, 'tenant_id' => 7],
							)->requireSameValue('tenant_id', 7));
						}
					}

					Assert::assertIsInt($throughId);
					$firstAuditId = $draft->append(RowEffect::insert($this->auditLogs, ['event' => 'step-1'])->after($throughId));
					$draft->append(RowEffect::insert($this->auditLogs, ['event' => 'step-2'])->after($firstAuditId));
				}
			},
		);

		$names = array_map(static fn (RowEffect $write): string => $write->collection->getName(), $plan->getWrites());
		self::assertSame(['users', 'user_tag', 'audit_logs', 'audit_logs'], $names);
		self::assertSame('step-1', $plan->getWrites()[2]->values['event']);
		self::assertSame('step-2', $plan->getWrites()[3]->values['event']);
	}

	public function testMultipleWritesForSameRecordStayOrderedResolvableAndPublishCleanly(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, slug TEXT NULL)');

		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->nullable(true)->generator(new DatabaseGenerator())->end()
			->field('title', 'string')->end()
			->field('slug', 'string')->nullable(true)->end();
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');

		$session = new Session($db->commandExecutor);
		$newRecord = RecordState::new($posts, ['title' => 'Hello']);
		$session->getRecords()->add($newRecord);

		// Insert + follow-up update on the same NEW record using the DB-generated primary key.
		$insertResult = $session->flush(transformer: new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					if ($write->record !== null && $write->operation === RowEffectOperation::Insert) {
						$draft->append(RowEffect::update($write->record, ['slug' => 'hello-post'])->after($id));
					}
				}
			}
		});

		self::assertCount(2, $insertResult->getExecutedWrites());
		self::assertSame(RowEffectOperation::Insert, $insertResult->getExecutedWrites()[0]->operation);
		self::assertSame(RowEffectOperation::Update, $insertResult->getExecutedWrites()[1]->operation);
		self::assertSame(['id' => 1], $insertResult->getExecutedWrites()[1]->identity);
		self::assertTrue($newRecord->isClean());
		self::assertSame(1, $newRecord->getValue('id'));
		self::assertSame('hello-post', $newRecord->getValue('slug'));
		self::assertSame(
			['id' => 1, 'title' => 'Hello', 'slug' => 'hello-post'],
			$db->fetchRow('SELECT id, title, slug FROM posts WHERE id = 1'),
		);

		// Sequential Update + Delete on the same existing record removes it after commit.
		$newRecord->setValue('title', 'Archiving');
		$archiveDeleteResult = $session->flush(transformer: new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					if ($write->record !== null && $write->operation === RowEffectOperation::Update) {
						$draft->append(RowEffect::delete($write->record)->after($id));
					}
				}
			}
		});

		self::assertCount(2, $archiveDeleteResult->getExecutedWrites());
		self::assertSame(RowEffectOperation::Update, $archiveDeleteResult->getExecutedWrites()[0]->operation);
		self::assertSame(RowEffectOperation::Delete, $archiveDeleteResult->getExecutedWrites()[1]->operation);
		self::assertTrue($newRecord->isRemoved());
		self::assertNull($session->getRecords()->getByKey($posts->getKey(1)));
		self::assertNull($db->fetchRow('SELECT id FROM posts'));
	}

	public function testDuplicateInsertForSameRecordFailsBeforeWriteAndThreeStepInsertUpdateOrderDependsOnInsert(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, slug TEXT NULL)');

		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->nullable(true)->generator(new DatabaseGenerator())->end()
			->field('title', 'string')->end()
			->field('slug', 'string')->nullable(true)->end();
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');

		// Appending a second INSERT for the same RecordSnapshot fails before touching the database.
		$session = new Session($db->commandExecutor);
		$record = RecordState::new($posts, ['title' => 'one']);
		$session->getRecords()->add($record);

		try {
			$session->flush(transformer: new class () implements FlushPlanTransformerInterface {
				public function transform(FlushDraft $draft): void
				{
					foreach ($draft as $write) {
						if ($write->record !== null && $write->operation === RowEffectOperation::Insert) {
							$draft->append(RowEffect::insert($write->record, ['title' => 'two']));
						}
					}
				}
			});
			self::fail('Expected duplicate insert rejection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('duplicate insert', $exception->getMessage());
		}

		self::assertNull($db->fetchRow('SELECT id FROM posts'));
		self::assertTrue($record->isNew());

		// INSERT -> UPDATE #1 -> UPDATE #2 with before(UPDATE #1): both updates depend on INSERT, so order is INSERT -> #2 -> #1.
		$result = $session->flush(transformer: new class () implements FlushPlanTransformerInterface {
			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $write) {
					if ($write->record !== null && $write->operation === RowEffectOperation::Insert) {
						$firstUpdateId = $draft->append(RowEffect::update($write->record, ['title' => 'final', 'slug' => 'from-first'])->after($id));
						$draft->append(RowEffect::update($write->record, ['title' => 'middle', 'slug' => 'from-second'])->before($firstUpdateId));
					}
				}
			}
		});

		self::assertCount(3, $result->getExecutedWrites());
		self::assertSame(RowEffectOperation::Insert, $result->getExecutedWrites()[0]->operation);
		self::assertSame('middle', $result->getExecutedWrites()[1]->values['title']);
		self::assertSame('final', $result->getExecutedWrites()[2]->values['title']);
		self::assertSame(
			['id' => 1, 'title' => 'final', 'slug' => 'from-first'],
			$db->fetchRow('SELECT id, title, slug FROM posts WHERE id = 1'),
		);
		self::assertTrue($record->isClean());
		self::assertSame(1, $record->getValue('id'));
		self::assertSame('final', $record->getValue('title'));
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function usersAndPosts(): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->nullable(true)->end()
			->field('title', 'string')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->field('deleted_at', 'string')->nullable(true)->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');

		return [$users, $posts];
	}
}

final class TransformFixedTenantGenerator implements PhpFieldGeneratorInterface
{
	public function __construct(private readonly int $tenantId)
	{
	}

	public function generate(GenerationContext $context): mixed
	{
		return $this->tenantId;
	}
}

final class TransformSharedTenantPlanner implements RelationPersistencePlannerInterface
{
	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
	}

	public function plan(RelationInterface $relation, RelationChange $change): iterable
	{
		if (! $change instanceof ToManyRelationChange || ! $relation instanceof M2MRelation) {
			return;
		}

		$through = $relation->getThrough()->getCollection();
		$owner = $change->getOwner();

		foreach ($change->getAdded() as $target) {
			$values = [
				'tenant_id' => $owner->getValueRef('tenant_id'),
				'user_id' => $owner->getValueRef('id'),
				'tag_id' => $target->getValueRef('id'),
			];

			yield RowEffect::insert(RowTarget::unique($through, $values), $values)
				->after($owner, $target)
				->requireSameValue('tenant_id', $target->getValueRef('tenant_id'));
		}
	}
}
