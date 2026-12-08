<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use DateTimeImmutable;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\NowGenerator;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\History\FlushHistory;
use ON\Data\ORM\History\FlushReverter;
use ON\Data\ORM\History\HistoryException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowTarget;
use ON\Data\ORM\Persistence\TransactionalCommandExecutorInterface;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Session;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomRelation;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use Tests\ON\Data\Support\Relation\RecordingRelationPersistencePlanner;
use Throwable;

#[RequiresPhpExtension('pdo_sqlite')]
final class SqliteFlushPipelineTest extends TestCase
{
	use OrmFixture;

	public function testScenario1ScalarPatchAndRelationFkMergeAndConflict(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER REFERENCES users(id), title TEXT NOT NULL)');
		$db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
		$db->exec("INSERT INTO posts (id, user_id, title) VALUES (5, NULL, 'Old')");

		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->nullable(true)->end()
			->field('title', 'string')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);

		$spy = new SqliteSpyExecutor($db->commandExecutor);
		$session = new Session($spy);

		$user = $session->identify($users, ['id' => 1]);
		$post = $this->loadPostById($db, $session, $posts, 5);
		$session->update($post);
		$post->title = 'New';
		$session->relation($user, 'posts')->attach($post);

		$session->flush();

		self::assertCount(1, $spy->commands);
		self::assertInstanceOf(UpdateCommand::class, $spy->commands[0]);
		self::assertSame(['title' => 'New', 'user_id' => 1], $spy->commands[0]->getChanges());
		self::assertSame(['id' => 5, 'user_id' => 1, 'title' => 'New'], $db->fetchRow('SELECT * FROM posts WHERE id = 5'));

		// New record with null FK + attach merges into a single INSERT.
		$spy->commands = [];
		$insertSession = new Session($spy);
		$draftUser = $insertSession->identify($users, ['id' => 1]);
		$draft = new stdClass();
		$draft->title = 'Draft';
		$draft->user_id = null;
		$insertSession->create($draft, $this->schemaForRecordFields($posts, [
			'title' => ['field' => 'title'],
			'user_id' => ['field' => 'user_id'],
		]));
		$insertSession->relation($draftUser, 'posts')->attach($draft);
		$insertSession->flush();

		self::assertCount(1, $spy->commands);
		self::assertInstanceOf(InsertCommand::class, $spy->commands[0]);
		self::assertSame(['id' => 6, 'user_id' => 1, 'title' => 'Draft'], $db->fetchRow('SELECT * FROM posts WHERE id = 6'));

		// Conflicting scalar FK change + relation attach fails before any SQL executes.
		$spy->commands = [];
		$conflictSession = new Session($spy);
		$conflictUser = $conflictSession->identify($users, ['id' => 1]);
		$conflictPost = $this->loadPostById($db, $conflictSession, $posts, 5);
		$conflictSession->update($conflictPost);
		$conflictPost->user_id = 2;
		$conflictPost->title = 'Conflict';
		$conflictSession->relation($conflictUser, 'posts')->attach($conflictPost);

		try {
			$conflictSession->flush();
			self::fail('Expected two-origin FK conflict.');
		} catch (StateException $exception) {
			self::assertStringContainsString("Conflicting writes to 'posts.user_id'", $exception->getMessage());
			self::assertStringContainsString("record 'posts'", $exception->getMessage());
			self::assertStringContainsString("relation 'users.posts'", $exception->getMessage());
			self::assertSame([], $spy->commands);
			self::assertSame(['id' => 5, 'user_id' => 1, 'title' => 'New'], $db->fetchRow('SELECT * FROM posts WHERE id = 5'));
		}
	}

	public function testScenario2HasManyStaleGuardAndHasOneUniqueReplacement(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER REFERENCES users(id), title TEXT NOT NULL)');
		$db->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER UNIQUE REFERENCES users(id), bio TEXT NOT NULL)');
		$db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada'), (2, 'Grace')");
		$db->exec("INSERT INTO posts (id, user_id, title) VALUES (10, 1, 'Post')");
		$db->exec("INSERT INTO profiles (id, user_id, bio) VALUES (100, 1, 'OldBio'), (200, NULL, 'NewBio')");

		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->nullable(true)->end()
			->field('title', 'string')->end();
		$profiles = $registry->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->nullable(true)->end()
			->field('bio', 'string')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->exclusive(true);

		// HasOne replacement on UNIQUE(user_id) deletes exclusive old profile before assigning new one.
		$session = new Session($db->commandExecutor);
		$user1 = $session->identify($users, ['id' => 1]);
		$oldProfile = $this->loadTrackedRecord($session, $profiles, ['id' => 100, 'user_id' => 1, 'bio' => 'OldBio'], [
			'id' => ['field' => 'id'],
			'user_id' => ['field' => 'user_id'],
			'bio' => ['field' => 'bio'],
		]);
		$newProfile = $this->loadTrackedRecord($session, $profiles, ['id' => 200, 'user_id' => null, 'bio' => 'NewBio'], [
			'id' => ['field' => 'id'],
			'user_id' => ['field' => 'user_id'],
			'bio' => ['field' => 'bio'],
		]);
		$user1State = $session->getRecords()->getByKey($users->getKey(1));
		$oldProfileState = $session->getRecords()->getByKey($profiles->getKey(100));
		self::assertInstanceOf(RecordState::class, $user1State);
		self::assertInstanceOf(RecordState::class, $oldProfileState);
		$session->getRelations()->add(ToOneRelationState::known(
			$user1State,
			'profile',
			$this->schemaForRecordFields($profiles, [
				'id' => ['field' => 'id'],
				'user_id' => ['field' => 'user_id'],
				'bio' => ['field' => 'bio'],
			]),
			$oldProfileState,
		));

		$session->relation($user1, 'profile')->set($newProfile);
		$session->flush();

		self::assertNull($db->fetchRow('SELECT * FROM profiles WHERE id = 100'));
		self::assertSame(['id' => 200, 'user_id' => 1, 'bio' => 'NewBio'], $db->fetchRow('SELECT * FROM profiles WHERE id = 200'));

		// Stale HasMany nullable unlink detects concurrent reassignment and rolls back.
		$session2 = new Session($db->commandExecutor);
		$owner1 = $this->loadTrackedRecord($session2, $users, ['id' => 1, 'name' => 'Ada'], [
			'id' => ['field' => 'id'],
			'name' => ['field' => 'name'],
		]);
		$post10 = $session2->identify($posts, ['id' => 10]);
		$session2->update($owner1);
		$owner1->name = 'Ada Updated';
		$session2->relation($owner1, 'posts')->detach($post10);

		// Concurrent external reassignment in SQLite before flush:
		$db->exec('UPDATE posts SET user_id = 2 WHERE id = 10');

		try {
			$session2->flush();
			self::fail('Expected stale ownership guard to reject 0-row unlink.');
		} catch (UnexpectedAffectedRowsException) {
			self::assertSame(['id' => 1, 'name' => 'Ada'], $db->fetchRow('SELECT * FROM users WHERE id = 1'));
			self::assertSame(['id' => 10, 'user_id' => 2, 'title' => 'Post'], $db->fetchRow('SELECT * FROM posts WHERE id = 10'));
		}
	}

	public function testScenario3SurrogatePkPivotAttachCoalesceCreateConflictAndZeroRowDetach(): void
	{
		[$db, $users, $tags, $through] = $this->createSurrogateM2mSchema();
		$spy = new SqliteSpyExecutor($db->commandExecutor);

		// 3a: Forward + inverse attach in same flush coalesces to 1 INSERT.
		$db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$db->exec("INSERT INTO tags (id, label) VALUES (2, 'PHP')");

		$session = new Session($spy);
		$u1 = $session->identify($users, ['id' => 1]);
		$t2 = $session->identify($tags, ['id' => 2]);
		$session->relation($u1, 'tags')->attach($t2);
		$session->relation($t2, 'users')->attach($u1);
		$session->flush();

		self::assertCount(1, $spy->commands);
		self::assertSame(
			['id' => 1, 'user_id' => 1, 'tag_id' => 2, 'role' => 'member'],
			$db->fetchRow('SELECT id, user_id, tag_id, role FROM user_tag WHERE user_id = 1 AND tag_id = 2'),
		);

		// 3b (both registration orders + generated user/tag IDs): Direct pivot create + M2M attach merges to 1 INSERT.
		$db->exec("INSERT INTO users (id, name) VALUES (2, 'Grace')");
		$db->exec("INSERT INTO tags (id, label) VALUES (3, 'SQL'), (4, 'ORM')");

		$spy->commands = [];
		$orderA = new Session($spy);
		$pObjA = (object) ['user_id' => 2, 'tag_id' => 3, 'role' => 'lead'];
		$orderA->create($pObjA, $this->schemaForRecordFields($through, $this->pivotMapping()));
		$orderA->relation($orderA->identify($users, ['id' => 2]), 'tags')->attach($orderA->identify($tags, ['id' => 3]));
		$orderA->flush();

		self::assertCount(1, $spy->commands);
		self::assertSame('lead', $db->fetchRow('SELECT role FROM user_tag WHERE user_id = 2 AND tag_id = 3')['role']);

		$spy->commands = [];
		$orderB = new Session($spy);
		$orderB->relation($orderB->identify($users, ['id' => 2]), 'tags')->attach($orderB->identify($tags, ['id' => 4]));
		$pObjB = (object) ['user_id' => 2, 'tag_id' => 4, 'role' => 'reviewer'];
		$orderB->create($pObjB, $this->schemaForRecordFields($through, $this->pivotMapping()));
		$orderB->flush();

		self::assertCount(1, $spy->commands);
		self::assertSame('reviewer', $db->fetchRow('SELECT role FROM user_tag WHERE user_id = 2 AND tag_id = 4')['role']);

		// 3b with brand-new DB-generated user and tag IDs.
		$spy->commands = [];
		$genSession = new Session($spy);
		$newUser = (object) ['name' => 'GeneratedUser'];
		$newTag = (object) ['label' => 'GeneratedTag'];
		$newPivot = (object) ['user_id' => null, 'tag_id' => null, 'role' => 'architect'];
		$genSession->create($newUser, $this->schemaForRecordFields($users, ['name' => ['field' => 'name']]));
		$genSession->create($newTag, $this->schemaForRecordFields($tags, ['label' => ['field' => 'label']]));
		$genSession->create($newPivot, $this->schemaForRecordFields($through, $this->pivotMapping()));
		$genSession->relation($newUser, 'pivots')->attach($newPivot);
		$genSession->relation($newTag, 'pivots')->attach($newPivot);
		$genSession->relation($newUser, 'tags')->attach($newTag);
		$genSession->flush();

		self::assertCount(3, $spy->commands);
		$genUserId = $genSession->getRepresentations()->get($newUser)->getSingleRecord()?->getKey()?->getFieldValue('id');
		$genTagId = $genSession->getRepresentations()->get($newTag)->getSingleRecord()?->getKey()?->getFieldValue('id');
		self::assertNotNull($genUserId);
		self::assertNotNull($genTagId);
		self::assertSame(
			['user_id' => $genUserId, 'tag_id' => $genTagId, 'role' => 'architect'],
			$db->fetchRow('SELECT user_id, tag_id, role FROM user_tag WHERE user_id = ? AND tag_id = ?', [$genUserId, $genTagId]),
		);

		// 3c: Tracked pivot loaded with join fields + direct edit + M2M detach -> contradictory intent before SQL.
		$spy->commands = [];
		$conflictSession = new Session($spy);
		$pivotRow = $db->fetchRow('SELECT * FROM user_tag WHERE user_id = 1 AND tag_id = 2');
		self::assertNotNull($pivotRow);
		$pivotObj = $this->loadTrackedRecord($conflictSession, $through, $pivotRow, $this->pivotMapping());
		$conflictSession->update($pivotObj);
		$pivotObj->role = 'edited';
		$conflictSession->relation($conflictSession->identify($users, ['id' => 1]), 'tags')
			->detach($conflictSession->identify($tags, ['id' => 2]));

		try {
			$conflictSession->flush();
			self::fail('Expected direct edit + M2M detach conflict.');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for deletion', $exception->getMessage());
			self::assertSame([], $spy->commands);
			self::assertSame('member', $db->fetchRow('SELECT role FROM user_tag WHERE id = ?', [$pivotRow['id']])['role']);
		}

		// 3d: PK-only tracked pivot edit + unloaded M2M detach -> fail fast before SQL; attaching brand-new generated tag succeeds.
		$spy->commands = [];
		$pkOnlySession = new Session($spy);
		$pkOnlyPivot = $this->loadTrackedRecord($pkOnlySession, $through, ['id' => $pivotRow['id'], 'role' => 'member'], ['role' => ['field' => 'role']]);
		$pkOnlySession->update($pkOnlyPivot);
		$pkOnlyPivot->role = 'co-owner';
		$pkOnlySession->relation($pkOnlySession->identify($users, ['id' => 2]), 'tags')
			->detach($pkOnlySession->identify($tags, ['id' => 3]));

		try {
			$pkOnlySession->flush();
			self::fail('Expected ambiguous cross-address failure.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Ambiguous cross-address write', $exception->getMessage());
			self::assertSame([], $spy->commands);
		}

		// Attaching a brand-new generated-ID tag alongside the PK-only edit succeeds!
		$pkOnlyOk = new Session($spy);
		$pkOnlyPivot2 = $this->loadTrackedRecord($pkOnlyOk, $through, ['id' => $pivotRow['id'], 'role' => 'member'], ['role' => ['field' => 'role']]);
		$pkOnlyOk->update($pkOnlyPivot2);
		$pkOnlyPivot2->role = 'co-owner';
		$freshTag = (object) ['label' => 'FreshTag'];
		$pkOnlyOk->create($freshTag, $this->schemaForRecordFields($tags, ['label' => ['field' => 'label']]));
		$pkOnlyOk->relation($pkOnlyOk->identify($users, ['id' => 1]), 'tags')->attach($freshTag);
		$pkOnlyOk->flush();
		self::assertSame('co-owner', $db->fetchRow('SELECT role FROM user_tag WHERE id = ?', [$pivotRow['id']])['role']);

		// 3e: Tracked pivot loaded with join fields + direct edit on tuple (1,2) + M2M detach of different unloaded tuple (2,3) -> both succeed!
		$spy->commands = [];
		$disjointSession = new Session($spy);
		$fullPivotRow = $db->fetchRow('SELECT * FROM user_tag WHERE user_id = 1 AND tag_id = 2');
		self::assertNotNull($fullPivotRow);
		$fullPivot = $this->loadTrackedRecord($disjointSession, $through, $fullPivotRow, $this->pivotMapping());
		$disjointSession->update($fullPivot);
		$fullPivot->role = 'maintainer';
		$disjointSession->relation($disjointSession->identify($users, ['id' => 2]), 'tags')
			->detach($disjointSession->identify($tags, ['id' => 3]));
		$disjointSession->flush();

		self::assertSame('maintainer', $db->fetchRow('SELECT role FROM user_tag WHERE user_id = 1 AND tag_id = 2')['role']);
		self::assertNull($db->fetchRow('SELECT * FROM user_tag WHERE user_id = 2 AND tag_id = 3'));

		// 3f: Guarded detach alone against concurrently reassigned pivot affects 0 rows, evicts stale handle without markRemoved(), preserves DB row, and FlushReverter preserves it.
		$history = new FlushHistory();
		$staleSession = new Session($db->commandExecutor, observer: $history);
		$reverter = new FlushReverter($history, $db->commandExecutor);
		$stalePivotRow = $db->fetchRow('SELECT * FROM user_tag WHERE user_id = 1 AND tag_id = 2');
		self::assertNotNull($stalePivotRow);
		$stalePivotState = RecordState::clean($through->getKey($stalePivotRow['id']), $stalePivotRow);
		$staleSession->getRecords()->add($stalePivotState);
		$staleSession->relation($staleSession->identify($users, ['id' => 1]), 'tags')
			->detach($staleSession->identify($tags, ['id' => 2]));

		// Concurrently reassign the pivot row in SQLite to existing tag 4!
		$db->exec('UPDATE user_tag SET tag_id = 4 WHERE id = ' . (int) $stalePivotRow['id']);

		$staleSession->flush('Stale M2M detach');

		self::assertFalse($stalePivotState->isRemoved());
		self::assertNull($staleSession->getRecords()->getByStateHash($stalePivotState->getStateHash()));
		self::assertSame(
			['id' => $stalePivotRow['id'], 'user_id' => 1, 'tag_id' => 4, 'role' => 'maintainer'],
			$db->fetchRow('SELECT * FROM user_tag WHERE id = ?', [$stalePivotRow['id']]),
		);
		self::assertSame(0, $history->latest()->changes[0]->affectedRows);

		$reverter->revertLast();
		self::assertSame(
			['id' => $stalePivotRow['id'], 'user_id' => 1, 'tag_id' => 4, 'role' => 'maintainer'],
			$db->fetchRow('SELECT * FROM user_tag WHERE id = ?', [$stalePivotRow['id']]),
		);

		// 3g: Unloaded M2M detach deletes by unique tuple.
		$unloadSession = new Session($spy);
		$unloadSession->relation($unloadSession->identify($users, ['id' => 2]), 'tags')
			->detach($unloadSession->identify($tags, ['id' => 4]));
		$unloadSession->flush();
		self::assertNull($db->fetchRow('SELECT * FROM user_tag WHERE user_id = 2 AND tag_id = 4'));
	}

	public function testScenario4MutableNonPkJoinKeyForM2mAndHasManyUnderForeignKeys(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE people (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
		$db->exec('CREATE TABLE person_tag (id INTEGER PRIMARY KEY AUTOINCREMENT, person_code TEXT NOT NULL REFERENCES people(code) ON UPDATE CASCADE, tag_id INTEGER NOT NULL REFERENCES tags(id), UNIQUE(person_code, tag_id))');
		$db->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, person_code TEXT REFERENCES people(code) ON UPDATE CASCADE, body TEXT NOT NULL)');
		$db->exec("INSERT INTO people (id, code, name) VALUES (7, 'old', 'Grace')");
		$db->exec("INSERT INTO tags (id, label) VALUES (1, 'T1'), (2, 'T2')");
		$db->exec("INSERT INTO person_tag (person_code, tag_id) VALUES ('old', 1)");
		$db->exec("INSERT INTO notes (id, person_code, body) VALUES (10, 'old', 'First'), (20, NULL, 'Second')");

		$registry = new Registry();
		$tags = $registry->collection('tags')->primaryKey('id')->field('id', 'int')->end()->field('label', 'string')->end();
		$through = $registry->collection('person_tag')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('person_code', 'string')->end()
			->field('tag_id', 'int')->end();
		$notes = $registry->collection('notes')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('person_code', 'string')->nullable(true)->end()
			->field('body', 'string')->end();
		$people = $registry->collection('people')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end()
			->field('name', 'string')->end();
		$people->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('code')
			->outerKey('id')
			->through('person_tag')
				->innerKey('person_code')
				->outerKey('tag_id')
				->end();
		$people->hasMany('notes', 'notes')->innerKey('code')->outerKey('person_code')->nullable(true);

		$spy = new SqliteSpyExecutor($db->commandExecutor);
		$session = new Session($spy);

		$personRow = $db->fetchRow('SELECT * FROM people WHERE id = 7');
		self::assertNotNull($personRow);
		$person = $this->loadTrackedRecord($session, $people, $personRow, [
			'id' => ['field' => 'id'],
			'code' => ['field' => 'code'],
			'name' => ['field' => 'name'],
		]);
		$note1Row = $db->fetchRow('SELECT * FROM notes WHERE id = 10');
		$note2Row = $db->fetchRow('SELECT * FROM notes WHERE id = 20');
		self::assertNotNull($note1Row);
		self::assertNotNull($note2Row);
		$note1 = $this->loadTrackedRecord($session, $notes, $note1Row, [
			'id' => ['field' => 'id'],
			'person_code' => ['field' => 'person_code'],
			'body' => ['field' => 'body'],
		]);
		$note2 = $this->loadTrackedRecord($session, $notes, $note2Row, [
			'id' => ['field' => 'id'],
			'person_code' => ['field' => 'person_code'],
			'body' => ['field' => 'body'],
		]);

		$tag1 = $session->identify($tags, ['id' => 1]);
		$tag2 = $session->identify($tags, ['id' => 2]);

		$session->update($person);
		$person->code = 'new';
		$session->relation($person, 'tags')->detach($tag1)->attach($tag2);
		$session->relation($person, 'notes')->detach($note1)->attach($note2);
		$session->flush();

		self::assertCount(5, $spy->commands);

		// Find exact execution indices to verify DELETE/unlink -> UPDATE(people) -> INSERT/attach order.
		$m2mDeleteIndex = $this->findCommandIndex($spy->commands, DeleteCommand::class, 'person_tag');
		$personUpdateIndex = $this->findCommandIndex($spy->commands, UpdateCommand::class, 'people');
		$ptInsertIndex = $this->findCommandIndex($spy->commands, InsertCommand::class, 'person_tag');
		$note1DetachIndex = $this->findUpdateIndexForIdentity($spy->commands, 'notes', ['id' => 10]);
		$note2AttachIndex = $this->findUpdateIndexForIdentity($spy->commands, 'notes', ['id' => 20]);

		self::assertSame(['person_code' => 'old', 'tag_id' => 1], $spy->commands[$m2mDeleteIndex]->getIdentity());
		self::assertSame(['person_code' => 'new', 'tag_id' => 2], $spy->commands[$ptInsertIndex]->getValues());
		self::assertLessThan($personUpdateIndex, $m2mDeleteIndex);
		self::assertLessThan($personUpdateIndex, $note1DetachIndex);
		self::assertLessThan($ptInsertIndex, $personUpdateIndex);
		self::assertLessThan($note2AttachIndex, $personUpdateIndex);

		self::assertSame(['id' => 7, 'code' => 'new', 'name' => 'Grace'], $db->fetchRow('SELECT * FROM people WHERE id = 7'));
		self::assertNull($db->fetchRow("SELECT * FROM person_tag WHERE tag_id = 1"));
		self::assertSame(['person_code' => 'new', 'tag_id' => 2], $db->fetchRow('SELECT person_code, tag_id FROM person_tag WHERE tag_id = 2'));
		self::assertSame(['id' => 10, 'person_code' => null, 'body' => 'First'], $db->fetchRow('SELECT * FROM notes WHERE id = 10'));
		self::assertSame(['id' => 20, 'person_code' => 'new', 'body' => 'Second'], $db->fetchRow('SELECT * FROM notes WHERE id = 20'));
	}

	public function testM2mDetachRejectsIdentifiedEndpointMissingNonPkJoinKeyEvenWhenUpdatedInSameFlush(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
		$db->exec('CREATE TABLE codes (id INTEGER PRIMARY KEY)');
		$db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, code_id INTEGER NOT NULL UNIQUE REFERENCES codes(id))');
		$db->exec('CREATE TABLE user_tag (user_id INTEGER NOT NULL REFERENCES users(id), tag_code INTEGER NOT NULL REFERENCES tags(code_id), PRIMARY KEY (user_id, tag_code))');
		$db->exec('INSERT INTO users VALUES (1)');
		$db->exec('INSERT INTO codes VALUES (10), (20)');
		$db->exec('INSERT INTO tags VALUES (2, 10)');
		$db->exec('INSERT INTO user_tag VALUES (1, 10)');

		$registry = new Registry();
		$users = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$codes = $registry->collection('codes')->primaryKey('id')->field('id', 'int')->end();
		$tags = $registry->collection('tags')->primaryKey('id')->field('id', 'int')->end()->field('code_id', 'int')->end();
		$registry->collection('user_tag')->field('user_id', 'int')->end()->field('tag_code', 'int')->end();
		$tags->belongsTo('code', 'codes')->innerKey('code_id')->outerKey('id')->end();
		$users->relation('tags', M2MRelation::class)
			->collection('tags')->innerKey('id')->outerKey('code_id')
			->through('user_tag')->innerKey('user_id')->outerKey('tag_code')->end();

		$spy = new SqliteSpyExecutor($db->commandExecutor);
		$session = new Session($spy);
		$user = $session->identify($users, 1);
		$tag = $session->identify($tags, 2);
		$session->relation($user, 'tags')->detach($tag);
		$session->relation($tag, 'code')->set($session->identify($codes, 20));

		try {
			$session->flush();
			self::fail('Expected missing original non-PK join field to reject the detach.');
		} catch (StateException $exception) {
			self::assertStringContainsString("does not contain original field 'code_id'", $exception->getMessage());
			self::assertStringContainsString('Load the full record instead of referencing it only by identity.', $exception->getMessage());
			self::assertSame([], $spy->commands);
			self::assertSame(['code_id' => 10], $db->fetchRow('SELECT code_id FROM tags WHERE id = 2'));
			self::assertSame(['user_id' => 1, 'tag_code' => 10], $db->fetchRow('SELECT * FROM user_tag'));
		}
	}

	public function testM2mDetachWithLoadedOriginalSharedJoinKeysDeletesBeforeEndpointUpdates(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, UNIQUE (tenant_id, id))');
		$db->exec('CREATE TABLE tags (id INTEGER UNIQUE NOT NULL, shard_id INTEGER NOT NULL, tenant_id INTEGER NOT NULL, PRIMARY KEY (id, shard_id))');
		$db->exec('CREATE TABLE user_tag (tenant_id INTEGER NOT NULL, user_id INTEGER NOT NULL, tag_id INTEGER NOT NULL REFERENCES tags(id), PRIMARY KEY (tenant_id, user_id, tag_id), FOREIGN KEY (tenant_id, user_id) REFERENCES users (tenant_id, id))');
		$db->exec('INSERT INTO users VALUES (1, 10)');
		$db->exec('INSERT INTO tags VALUES (2, 1, 10)');
		$db->exec('INSERT INTO user_tag VALUES (10, 1, 2)');

		$registry = new Registry();
		$users = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('tenant_id', 'int')->end();
		$tags = $registry->collection('tags')->primaryKey('id', 'shard_id')->field('id', 'int')->end()->field('shard_id', 'int')->end()->field('tenant_id', 'int')->end();
		$registry->collection('user_tag')->field('tenant_id', 'int')->end()->field('user_id', 'int')->end()->field('tag_id', 'int')->end();
		$users->relation('tags', M2MRelation::class)
			->collection('tags')->innerKey(['tenant_id', 'id'])->outerKey(['tenant_id', 'id'])
			->through('user_tag')->innerKey(['tenant_id', 'user_id'])->outerKey(['tenant_id', 'tag_id'])->end();

		$spy = new SqliteSpyExecutor($db->commandExecutor);
		$session = new Session($spy);
		$fields = ['id' => ['field' => 'id'], 'tenant_id' => ['field' => 'tenant_id']];
		$user = $this->loadTrackedRecord($session, $users, ['id' => 1, 'tenant_id' => 10], $fields);
		$tag = $this->loadTrackedRecord($session, $tags, ['id' => 2, 'shard_id' => 1, 'tenant_id' => 10], $fields + ['shard_id' => ['field' => 'shard_id']]);
		$user->tenant_id = 20;
		$tag->tenant_id = 20;
		$session->relation($user, 'tags')->detach($tag);

		$session->flush();

		self::assertCount(3, $spy->commands);
		self::assertInstanceOf(DeleteCommand::class, $spy->commands[0]);
		self::assertSame(['tenant_id' => 10, 'user_id' => 1, 'tag_id' => 2], $spy->commands[0]->getIdentity());
		self::assertInstanceOf(UpdateCommand::class, $spy->commands[1]);
		self::assertInstanceOf(UpdateCommand::class, $spy->commands[2]);
		self::assertNull($db->fetchRow('SELECT * FROM user_tag'));
		self::assertSame(['id' => 1, 'tenant_id' => 20], $db->fetchRow('SELECT * FROM users WHERE id = 1'));
		self::assertSame(['id' => 2, 'shard_id' => 1, 'tenant_id' => 20], $db->fetchRow('SELECT * FROM tags WHERE id = 2'));

		// Conflicting original shared values across loaded endpoints fail before running SQL.
		$badDb = $this->createHarness();
		$badDb->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL)');
		$badDb->exec('CREATE TABLE tags (id INTEGER NOT NULL, shard_id INTEGER NOT NULL, tenant_id INTEGER NOT NULL, PRIMARY KEY (id, shard_id))');
		$badDb->exec('CREATE TABLE user_tag (tenant_id INTEGER NOT NULL, user_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (tenant_id, user_id, tag_id))');

		$badSpy = new SqliteSpyExecutor($badDb->commandExecutor);
		$badSession = new Session($badSpy);
		$badUser = $this->loadTrackedRecord($badSession, $users, ['id' => 1, 'tenant_id' => 10], $fields);
		$badTag = $this->loadTrackedRecord($badSession, $tags, ['id' => 2, 'shard_id' => 1, 'tenant_id' => 20], $fields + ['shard_id' => ['field' => 'shard_id']]);
		$badSession->relation($badUser, 'tags')->detach($badTag);

		try {
			$badSession->flush();
			self::fail('Expected mismatched original shared tenant values to fail.');
		} catch (RelationPersistenceException $exception) {
			self::assertStringContainsString("Conflicting values for shared field 'user_tag.tenant_id'", $exception->getMessage());
			self::assertSame([], $badSpy->commands);
		}
	}

	public function testScenario5SharedColumnEqualityConcreteAndDeferredWithSqlite(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, label TEXT NOT NULL)');
		$db->exec('CREATE TABLE user_tag (tenant_id INTEGER NOT NULL, user_id INTEGER NOT NULL REFERENCES users(id), tag_id INTEGER NOT NULL REFERENCES tags(id), PRIMARY KEY (user_id, tag_id))');

		$registry = new Registry();
		$tags = $registry->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 10, When::INSERT)->end()
			->field('label', 'string')->end();
		$registry->collection('user_tag')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 10, When::INSERT)->end()
			->field('name', 'string')->end();
		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end()
			->persistencePlanner(SharedTenantM2mPlanner::class);

		// Deferred match (both generate tenant_id = 10 on INSERT) commits cleanly.
		$session = new Session($db->commandExecutor);
		$user = (object) ['name' => 'Ada'];
		$tag = (object) ['label' => 'Core'];
		$session->create($user, $this->schemaForRecordFields($users, ['name' => ['field' => 'name']]));
		$session->create($tag, $this->schemaForRecordFields($tags, ['label' => ['field' => 'label']]));
		$session->relation($user, 'tags')->attach($tag);
		$session->flush();

		self::assertSame(
			['tenant_id' => 10, 'user_id' => 1, 'tag_id' => 1],
			$db->fetchRow('SELECT * FROM user_tag WHERE user_id = 1 AND tag_id = 1'),
		);

		// Concrete mismatch rejects at compile time with zero SQL executed.
		$db->exec("INSERT INTO tags (id, tenant_id, label) VALUES (2, 20, 'OtherTenant')");
		$spy = new SqliteSpyExecutor($db->commandExecutor);
		$concreteSession = new Session($spy);
		$cleanUserRow = $db->fetchRow('SELECT * FROM users WHERE id = 1');
		$cleanTagRow = $db->fetchRow('SELECT * FROM tags WHERE id = 2');
		self::assertNotNull($cleanUserRow);
		self::assertNotNull($cleanTagRow);
		$cleanUser = $this->loadTrackedRecord($concreteSession, $users, $cleanUserRow, [
			'id' => ['field' => 'id'],
			'tenant_id' => ['field' => 'tenant_id'],
			'name' => ['field' => 'name'],
		]);
		$cleanOtherTag = $this->loadTrackedRecord($concreteSession, $tags, $cleanTagRow, [
			'id' => ['field' => 'id'],
			'tenant_id' => ['field' => 'tenant_id'],
			'label' => ['field' => 'label'],
		]);
		$concreteSession->relation($cleanUser, 'tags')->attach($cleanOtherTag);

		try {
			$concreteSession->flush();
			self::fail('Expected compile-time tenant_id mismatch.');
		} catch (RelationPersistenceException $exception) {
			self::assertStringContainsString("Conflicting values for shared field 'user_tag.tenant_id'", $exception->getMessage());
			self::assertSame([], $spy->commands);
		}

		// Deferred mismatch fails at execution time inside transaction and rolls back both parent inserts.
		$mismatchRegistry = new Registry();
		$mTags = $mismatchRegistry->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 99, When::INSERT)->end()
			->field('label', 'string')->end();
		$mismatchRegistry->collection('user_tag')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$mUsers = $mismatchRegistry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 10, When::INSERT)->end()
			->field('name', 'string')->end();
		$mUsers->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end()
			->persistencePlanner(SharedTenantM2mPlanner::class);

		$deferSession = new Session($db->commandExecutor);
		$deferUser = (object) ['name' => 'RolledBackUser'];
		$deferTag = (object) ['label' => 'RolledBackTag'];
		$deferSession->create($deferUser, $this->schemaForRecordFields($mUsers, ['name' => ['field' => 'name']]));
		$deferSession->create($deferTag, $this->schemaForRecordFields($mTags, ['label' => ['field' => 'label']]));
		$deferSession->relation($deferUser, 'tags')->attach($deferTag);

		try {
			$deferSession->flush();
			self::fail('Expected deferred tenant_id mismatch inside transaction.');
		} catch (RelationPersistenceException) {
			self::assertNull($db->fetchRow("SELECT * FROM users WHERE name = 'RolledBackUser'"));
			self::assertNull($db->fetchRow("SELECT * FROM tags WHERE label = 'RolledBackTag'"));
		}
	}

	public function testScenario6PhpGeneratorsOnDirectRecordsAndPivotAndNoLeakOnRollback(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id TEXT PRIMARY KEY, name TEXT NOT NULL, created_at TEXT NOT NULL)');
		$db->exec('CREATE TABLE tags (id TEXT PRIMARY KEY, label TEXT NOT NULL)');
		$db->exec('CREATE TABLE user_tag (id TEXT PRIMARY KEY, user_id TEXT NOT NULL REFERENCES users(id), tag_id TEXT NOT NULL REFERENCES tags(id), attached_at TEXT NOT NULL)');

		$registry = new Registry();
		$tags = $registry->collection('tags')
			->primaryKey('id')
			->field('id', 'string')->generator(UuidGenerator::class, null, When::INSERT)->end()
			->field('label', 'string')->end();
		$through = $registry->collection('user_tag')
			->primaryKey('id')
			->field('id', 'string')->generator(UuidGenerator::class, null, When::INSERT)->end()
			->field('user_id', 'string')->end()
			->field('tag_id', 'string')->end()
			->field('attached_at', 'datetime')->generator(NowGenerator::class, 'UTC', When::INSERT)->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'string')->generator(UuidGenerator::class, null, When::INSERT)->end()
			->field('name', 'string')->end()
			->field('created_at', 'datetime')->generator(NowGenerator::class, 'UTC', When::INSERT)->end();
		$users->hasMany('pivots', 'user_tag')->innerKey('id')->outerKey('user_id');
		$tags->hasMany('pivots', 'user_tag')->innerKey('id')->outerKey('tag_id');

		$session = new Session($db->commandExecutor);
		$user = RecordState::new($users, ['name' => 'Ada']);
		$tag = RecordState::new($tags, ['label' => 'Gen']);
		$pivot = RecordState::new($through, ['user_id' => null, 'tag_id' => null]);
		$session->getRecords()->add($user);
		$session->getRecords()->add($tag);
		$session->getRecords()->add($pivot);
		$pivotSchema = $this->schemaForRecordFields($through, ['id' => ['field' => 'id'], 'user_id' => ['field' => 'user_id'], 'tag_id' => ['field' => 'tag_id']]);
		$userPivots = new ToManyRelationState($user, 'pivots', $pivotSchema);
		$userPivots->add($pivot);
		$tagPivots = new ToManyRelationState($tag, 'pivots', $pivotSchema);
		$tagPivots->add($pivot);
		$session->getRelations()->add($userPivots);
		$session->getRelations()->add($tagPivots);

		$session->flush();

		self::assertIsString($user->getValue('id'));
		self::assertInstanceOf(DateTimeImmutable::class, $user->getValue('created_at'));
		self::assertIsString($pivot->getValue('id'));
		self::assertInstanceOf(DateTimeImmutable::class, $pivot->getValue('attached_at'));
		self::assertSame($user->getValue('id'), $pivot->getValue('user_id'));
		self::assertSame($tag->getValue('id'), $pivot->getValue('tag_id'));

		$dbPivot = $db->fetchRow('SELECT * FROM user_tag WHERE id = ?', [$pivot->getValue('id')]);
		self::assertNotNull($dbPivot);
		self::assertSame($user->getValue('id'), $dbPivot['user_id']);
		self::assertSame($tag->getValue('id'), $dbPivot['tag_id']);

		// Rollback isolation: generated values must not leak onto RecordState when a later statement fails.
		$failUser = RecordState::new($users, ['name' => 'FailUser']);
		$badTag = RecordState::new($tags, ['id' => 'broken-fk', 'label' => 'ExistingConflict']);
		// Insert 'broken-fk' externally so inserting badTag causes a UNIQUE/PK failure AFTER failUser generated UUID+Now!
		$db->exec("INSERT INTO tags (id, label) VALUES ('broken-fk', 'Preexisting')");
		$session->getRecords()->add($failUser);
		$session->getRecords()->add($badTag);

		try {
			$session->flush();
			self::fail('Expected duplicate PK rollback.');
		} catch (Throwable) {
		} finally {
			self::assertTrue($failUser->isNew());
			self::assertFalse($failUser->hasValue('id'));
			self::assertFalse($failUser->hasValue('created_at'));
			self::assertNull($db->fetchRow("SELECT * FROM users WHERE name = 'FailUser'"));
		}
	}

	public function testScenario7RootTransactionEnforcementAndUnknownTransactionState(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$items = (new Registry())->collection('items')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		// Unjournaled flush rejects active outer transaction.
		$db->connection->nativeDriver()->beginTransaction();

		try {
			$unjournaled = new Session($db->commandExecutor);
			$t1 = (object) ['title' => 'T'];
			$unjournaled->create($t1, $this->schemaForRecordFields($items, ['title' => ['field' => 'title']]));

			try {
				$unjournaled->flush();
				self::fail('Expected PersistenceException for active transaction.');
			} catch (PersistenceException $exception) {
				self::assertNotInstanceOf(HistoryException::class, $exception);
				self::assertStringContainsString('active transaction', $exception->getMessage());
			}

			// Journaled flush rejects active outer transaction with PersistenceException (observer-independent).
			$journaled = new Session($db->commandExecutor, observer: new FlushHistory());
			$t2 = (object) ['title' => 'T2'];
			$journaled->create($t2, $this->schemaForRecordFields($items, ['title' => ['field' => 'title']]));

			try {
				$journaled->flush();
				self::fail('Expected PersistenceException for active transaction.');
			} catch (PersistenceException $exception) {
				self::assertNotInstanceOf(HistoryException::class, $exception);
				self::assertStringContainsString('active transaction', $exception->getMessage());
			}
		} finally {
			if ($db->connection->nativeDriver()->inTransaction()) {
				$db->connection->nativeDriver()->rollBack();
			}
		}

		// Unknown transaction state (isInTransaction() === null) proceeds normally.
		$unknownExecutor = new class ($db->commandExecutor) implements TransactionalCommandExecutorInterface {
			public function __construct(
				private readonly TransactionalCommandExecutorInterface $inner,
			) {
			}

			public function execute(CommandInterface $command): CommandResult
			{
				return $this->inner->execute($command);
			}

			public function isInTransaction(): ?bool
			{
				return null;
			}

			public function transaction(callable $callback): mixed
			{
				return $this->inner->transaction($callback);
			}
		};

		$session = new Session($unknownExecutor);
		$allowed = (object) ['title' => 'Allowed'];
		$session->create($allowed, $this->schemaForRecordFields($items, ['title' => ['field' => 'title']]));
		$session->flush();

		self::assertSame(['id' => 1, 'title' => 'Allowed'], $db->fetchRow('SELECT * FROM items WHERE id = 1'));
	}

	public function testScenario8FailureAfterGeneratedKeyReadbackRollbackRetryAndHistoryRevert(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id), title TEXT NOT NULL CHECK (length(title) > 0))');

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
		$reverter = new FlushReverter($history, $db->commandExecutor);

		$user = (object) ['name' => 'Ada'];
		$post = (object) ['title' => ''];
		$session->create($user, $this->schemaForRecordFields($users, ['name' => ['field' => 'name']]));
		$session->create($post, $this->schemaForRecordFields($posts, ['title' => ['field' => 'title']]));
		$session->relation($user, 'posts')->attach($post);

		try {
			$session->flush('Failed attempt');
			self::fail('Expected CHECK constraint failure after user insert.');
		} catch (Throwable) {
		}

		// User insert was rolled back and generated PK did not leak onto the RecordState.
		$userState = $session->getRepresentations()->get($user)->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $userState);
		self::assertTrue($userState->isNew());
		self::assertFalse($userState->hasKey());
		self::assertNull($db->fetchRow('SELECT * FROM users'));
		self::assertSame([], $history->all());

		// Fix post title and retry cleanly on the same session!
		$post->title = 'Valid Title';
		$session->flush('Retry flush');

		$committedUser = $db->fetchRow('SELECT * FROM users');
		self::assertNotNull($committedUser);
		self::assertSame('Ada', $committedUser['name']);
		self::assertSame(
			['user_id' => $committedUser['id'], 'title' => 'Valid Title'],
			$db->fetchRow('SELECT user_id, title FROM posts'),
		);
		self::assertCount(1, $history->all());

		$reverter->revertLast();
		self::assertNull($db->fetchRow('SELECT * FROM posts'));
		self::assertNull($db->fetchRow('SELECT * FROM users'));
	}

	public function testScenario9CustomRelationWithStatelessPlannerWorksEndToEnd(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id), message TEXT NOT NULL)');

		$registry = new Registry();
		$logs = $registry->collection('logs')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('message', 'string')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$users->relation('logs', CustomRelation::class)
			->collection('logs')
			->innerKey('id')
			->outerKey('user_id')
			->persistencePlanner(CustomAuditRelationPlanner::class);

		$session = new Session($db->commandExecutor);
		$user = (object) ['name' => 'Ada'];
		$log = (object) ['message' => 'Created account'];
		$session->create($user, $this->schemaForRecordFields($users, ['name' => ['field' => 'name']]));
		$session->create($log, $this->schemaForRecordFields($logs, ['message' => ['field' => 'message']]));
		$session->relation($user, 'logs')->set($log);

		$session->flush();

		self::assertSame(
			['id' => 1, 'user_id' => 1, 'message' => 'Created account'],
			$db->fetchRow('SELECT * FROM logs WHERE id = 1'),
		);
	}

	public function testRegressionHigh1GeneratedKeyReuseCollisionFailsBeforeCommitAndSameFlushDeleteInsertSucceeds(): void
	{
		$db = $this->createHarness();
		// Without AUTOINCREMENT, SQLite reuses id = 1 after deleting the only row.
		$db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
		$db->exec("INSERT INTO items (id, title) VALUES (1, 'Original')");

		$items = (new Registry())->collection('items')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$history = new FlushHistory();
		$session = new Session($db->commandExecutor, observer: $history);
		$staleRow = $db->fetchRow('SELECT * FROM items WHERE id = 1');
		self::assertNotNull($staleRow);
		$staleState = RecordState::clean($items->getKey(1), $staleRow);
		$session->getRecords()->add($staleState);

		// External delete frees id=1 in SQLite while $staleState remains tracked in $session.
		$db->exec('DELETE FROM items WHERE id = 1');

		$newItem = (object) ['title' => 'Reused Id'];
		$session->create($newItem, $this->schemaForRecordFields($items, ['title' => ['field' => 'title']]));

		try {
			$session->flush();
			self::fail('Expected key collision to fail before commit.');
		} catch (StateException $exception) {
			self::assertStringContainsString('already contains a different state for key', $exception->getMessage());
		}

		// SQLite rolled back the insert, identity map was untouched, and FlushHistory recorded nothing.
		self::assertNull($db->fetchRow('SELECT * FROM items'));
		self::assertSame([], $history->all());
		self::assertSame($staleState, $session->getRecords()->getByKey($items->getKey(1)));

		// Deleting the stale record in the same flush clears the slot before indexing the new reused-id insert.
		$sameFlushDb = $this->createHarness();
		$sameFlushDb->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, title TEXT NOT NULL)');
		$sameFlushDb->exec("INSERT INTO items (id, title) VALUES (1, 'Original')");
		$sameFlushHistory = new FlushHistory();
		$sameFlushSession = new Session($sameFlushDb->commandExecutor, observer: $sameFlushHistory);
		$existingRow = $sameFlushDb->fetchRow('SELECT * FROM items WHERE id = 1');
		self::assertNotNull($existingRow);
		$existingState = RecordState::clean($items->getKey(1), $existingRow);
		$sameFlushSession->getRecords()->add($existingState);
		$sameFlushSession->remove($existingState);
		$replacement = (object) ['title' => 'Reused Id'];
		$sameFlushSession->create($replacement, $this->schemaForRecordFields($items, ['title' => ['field' => 'title']]));
		$sameFlushSession->flush('Delete then insert reusing id');

		self::assertSame(['id' => 1, 'title' => 'Reused Id'], $sameFlushDb->fetchRow('SELECT * FROM items WHERE id = 1'));
		self::assertCount(1, $sameFlushHistory->all());
		self::assertNotSame($existingState, $sameFlushSession->getRecords()->getByKey($items->getKey(1)));
	}

	public function testRegressionHigh2ZeroRowGuardedUpdateDoesNotPublishOrSatisfyDependentValueRef(): void
	{
		RecordingRelationPersistencePlanner::reset();
		$db = $this->createHarness();
		$db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, version INTEGER NOT NULL, title TEXT NOT NULL)');
		$db->exec('CREATE TABLE logs (id INTEGER PRIMARY KEY AUTOINCREMENT, note TEXT NOT NULL)');
		$db->exec("INSERT INTO items (id, version, title) VALUES (1, 2, 'ConcurrentTitle')");

		$registry = new Registry();
		$items = $registry->collection('items')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('version', 'int')->end()
			->field('title', 'string')->end();
		$logs = $registry->collection('logs')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('note', 'string')->end();
		$items->hasMany('logs', 'logs')->persistencePlanner(RecordingRelationPersistencePlanner::class);

		$history = new FlushHistory();
		$session = new Session($db->commandExecutor, observer: $history);
		$itemObj = $this->loadTrackedRecord($session, $items, ['id' => 1, 'version' => 1, 'title' => 'Stale'], [
			'id' => ['field' => 'id'],
			'version' => ['field' => 'version'],
			'title' => ['field' => 'title'],
		]);
		$itemState = $session->getRecords()->getByKey($items->getKey(1));
		self::assertInstanceOf(RecordState::class, $itemState);

		$triggerState = RecordState::new($logs, ['note' => 'trigger']);
		$session->getRecords()->add($triggerState);
		$relState = new ToManyRelationState($itemState, 'logs', $this->schemaForRecordFields($logs, ['note' => ['field' => 'note']]));
		$relState->add($triggerState);
		$session->getRelations()->add($relState);

		RecordingRelationPersistencePlanner::$effectsCallback = static function (mixed $rel, RelationChange $change): iterable {
			$owner = $change->getOwner();
			$source = new CollectionFieldSource($owner->getCollection());

			yield RowEffect::update(
				$owner,
				['title' => 'GhostUpdate'],
				[$source->field('version')->eq(1)],
				expectedAffectedRows: ExpectedAffectedRows::zeroOrOne(),
				fieldSource: $source,
			);
		};

		try {
			$session->flush('Zero row update');
		} finally {
			RecordingRelationPersistencePlanner::reset();
		}

		// DB row stays untouched, history captured affectedRows=0 with empty before/after, and stale item was evicted without markRemoved().
		self::assertSame(['id' => 1, 'version' => 2, 'title' => 'ConcurrentTitle'], $db->fetchRow('SELECT * FROM items WHERE id = 1'));
		self::assertSame(0, $history->latest()->changes[1]->affectedRows ?? $history->latest()->changes[0]->affectedRows);
		foreach ($history->latest()->changes as $change) {
			if ($change->affectedRows === 0) {
				self::assertSame([], $change->before);
				self::assertSame([], $change->after);
			}
		}
		self::assertFalse($itemState->isRemoved());
		self::assertNull($session->getRecords()->getByStateHash($itemState->getStateHash()));
		self::assertFalse($session->getRepresentations()->has($itemObj));

		// Dependent ValueRef reading from a skipped zero-row update fails and rolls back.
		$session2 = new Session($db->commandExecutor);
		$itemState2 = RecordState::clean($items->getKey(1), ['id' => 1, 'version' => 1, 'title' => 'Stale']);
		$session2->getRecords()->add($itemState2);
		$depState = RecordState::new($items, ['id' => 2, 'version' => 1, 'title' => null]);
		$session2->getRecords()->add($depState);
		$rel2 = new ToManyRelationState($itemState2, 'logs', $this->schemaForRecordFields($logs, ['note' => ['field' => 'note']]));
		$rel2->add($depState);
		$session2->getRelations()->add($rel2);

		RecordingRelationPersistencePlanner::$effectsCallback = static function (mixed $rel, RelationChange $change): iterable {
			if (! $change instanceof ToManyRelationChange) {
				return [];
			}

			$owner = $change->getOwner();
			$depSnapshot = $change->getAdded()[0];
			$source = new CollectionFieldSource($owner->getCollection());

			yield RowEffect::update(
				$owner,
				['title' => 'Ghost'],
				[$source->field('version')->eq(1)],
				expectedAffectedRows: ExpectedAffectedRows::zeroOrOne(),
				fieldSource: $source,
			);

			yield RowEffect::update($depSnapshot, ['title' => $owner->getValueRef('title')])->after($owner);
		};

		try {
			$session2->flush();
			self::fail('Expected unresolved ValueRef failure after 0-row update.');
		} catch (InvalidCommandException) {
			self::assertNull($db->fetchRow('SELECT * FROM items WHERE id = 2'));
		} finally {
			RecordingRelationPersistencePlanner::reset();
		}
	}

	public function testRegressionHigh3ForwardAndInverseM2mAttachSharingGeneratedJoinFieldOnSqlite(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, label TEXT NOT NULL)');
		$db->exec('CREATE TABLE user_tag (tenant_id INTEGER NOT NULL, user_id INTEGER NOT NULL REFERENCES users(id), tag_id INTEGER NOT NULL REFERENCES tags(id), UNIQUE (tenant_id, user_id, tag_id))');

		$registry = new Registry();
		$tags = $registry->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 10, When::INSERT)->end()
			->field('label', 'string')->end();
		$registry->collection('user_tag')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 10, When::INSERT)->end()
			->field('name', 'string')->end();

		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end()
			->persistencePlanner(SharedTenantM2mPlanner::class);
		$tags->relation('users', M2MRelation::class)
			->collection('users')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('tag_id')
				->outerKey('user_id')
				->end()
			->persistencePlanner(SharedTenantM2mPlanner::class);

		$spy = new SqliteSpyExecutor($db->commandExecutor);
		$session = new Session($spy);
		$user = (object) ['name' => 'Ada'];
		$tag = (object) ['label' => 'PHP'];
		$session->create($user, $this->schemaForRecordFields($users, ['name' => ['field' => 'name']]));
		$session->create($tag, $this->schemaForRecordFields($tags, ['label' => ['field' => 'label']]));
		$session->relation($user, 'tags')->attach($tag);
		$session->relation($tag, 'users')->attach($user);

		$session->flush();

		// 3 SQL commands (users INSERT, tags INSERT, 1 coalesced user_tag INSERT — no duplicate!).
		self::assertCount(3, $spy->commands);
		self::assertSame(
			['tenant_id' => 10, 'user_id' => 1, 'tag_id' => 1],
			$db->fetchRow('SELECT * FROM user_tag'),
		);

		// Unequal generated tenant_id (10 vs 20) still fails inside transaction and rolls back.
		$mRegistry = new Registry();
		$mTags = $mRegistry->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 20, When::INSERT)->end()
			->field('label', 'string')->end();
		$mRegistry->collection('user_tag')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$mUsers = $mRegistry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 10, When::INSERT)->end()
			->field('name', 'string')->end();
		$mUsers->relation('tags', M2MRelation::class)
			->collection('tags')->innerKey('id')->outerKey('id')
			->through('user_tag')->innerKey('user_id')->outerKey('tag_id')->end()
			->persistencePlanner(SharedTenantM2mPlanner::class);
		$mTags->relation('users', M2MRelation::class)
			->collection('users')->innerKey('id')->outerKey('id')
			->through('user_tag')->innerKey('tag_id')->outerKey('user_id')->end()
			->persistencePlanner(SharedTenantM2mPlanner::class);

		$badSession = new Session($db->commandExecutor);
		$badUser = (object) ['name' => 'BadTenantUser'];
		$badTag = (object) ['label' => 'BadTenantTag'];
		$badSession->create($badUser, $this->schemaForRecordFields($mUsers, ['name' => ['field' => 'name']]));
		$badSession->create($badTag, $this->schemaForRecordFields($mTags, ['label' => ['field' => 'label']]));
		$badSession->relation($badUser, 'tags')->attach($badTag);
		$badSession->relation($badTag, 'users')->attach($badUser);

		try {
			$badSession->flush();
			self::fail('Expected deferred tenant mismatch after coalesced insert.');
		} catch (RelationPersistenceException) {
			self::assertNull($db->fetchRow("SELECT * FROM users WHERE name = 'BadTenantUser'"));
			self::assertNull($db->fetchRow("SELECT * FROM tags WHERE label = 'BadTenantTag'"));
		}
	}

	public function testRegressionHigh5PurgesDeletedAndEvictedRecordsFromRepresentationsAndRelationBaselines(): void
	{
		[$db, $users, $tags, $through] = $this->createSurrogateM2mSchema();
		$db->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$db->exec("INSERT INTO tags (id, label) VALUES (1, 'T1'), (2, 'T2')");
		$db->exec('INSERT INTO user_tag (id, user_id, tag_id, role) VALUES (50, 1, 1, \'lead\')');

		// 1) Zero-row guarded pivot detach evicts loaded writable pivot DTO from RepresentationStateStore.
		$session = new Session($db->commandExecutor);
		$pivotRow = $db->fetchRow('SELECT * FROM user_tag WHERE id = 50');
		self::assertNotNull($pivotRow);
		$pivotDto = $this->loadTrackedRecord($session, $through, $pivotRow, $this->pivotMapping());
		$db->exec('UPDATE user_tag SET tag_id = 2 WHERE id = 50');
		$session->relation($session->identify($users, ['id' => 1]), 'tags')
			->detach($session->identify($tags, ['id' => 1]));
		$session->flush();

		self::assertFalse($session->getRepresentations()->has($pivotDto));
		$pivotDto->role = 'mutated';

		try {
			$session->sync($pivotDto);
			self::fail('Expected untracked DTO error after eviction.');
		} catch (SyncException $exception) {
			self::assertStringContainsString('untracked', $exception->getMessage());
		}

		// 2) Full ToMany + Known ToOne baselines survive direct child deletion across subsequent flushes.
		$relDb = $this->createHarness();
		$relDb->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$relDb->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER REFERENCES users(id), title TEXT NOT NULL)');
		$relDb->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, user_id INTEGER UNIQUE REFERENCES users(id), bio TEXT NOT NULL)');
		$relDb->exec("INSERT INTO users (id, name) VALUES (1, 'Ada')");
		$relDb->exec("INSERT INTO posts (id, user_id, title) VALUES (10, 1, 'P1'), (20, 1, 'P2'), (30, NULL, 'P3')");
		$relDb->exec("INSERT INTO profiles (id, user_id, bio) VALUES (100, 1, 'Old'), (200, NULL, 'New')");

		$reg = new Registry();
		$posts = $reg->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->nullable(true)->end()->field('title', 'string')->end();
		$profiles = $reg->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->nullable(true)->end()->field('bio', 'string')->end();
		$uColl = $reg->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('name', 'string')->end();
		$uColl->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$uColl->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);

		$relSession = new Session($relDb->commandExecutor);
		$owner = $relSession->identify($uColl, ['id' => 1]);
		$ownerState = $relSession->getRecords()->getByKey($uColl->getKey(1));
		self::assertInstanceOf(RecordState::class, $ownerState);

		$post10 = $relSession->identify($posts, ['id' => 10]);
		$relSession->identify($posts, ['id' => 20]);
		$post10State = $relSession->getRecords()->getByKey($posts->getKey(10));
		$post20State = $relSession->getRecords()->getByKey($posts->getKey(20));
		self::assertInstanceOf(RecordState::class, $post10State);
		self::assertInstanceOf(RecordState::class, $post20State);

		$prof100 = $relSession->identify($profiles, ['id' => 100]);
		$prof100State = $relSession->getRecords()->getByKey($profiles->getKey(100));
		self::assertInstanceOf(RecordState::class, $prof100State);

		$relSession->getRelations()->add(ToManyRelationState::full($ownerState, 'posts', $this->schemaForRecordFields($posts, ['id' => ['field' => 'id']]), [$post10State, $post20State]));
		$relSession->getRelations()->add(ToOneRelationState::known($ownerState, 'profile', $this->schemaForRecordFields($profiles, ['id' => ['field' => 'id']]), $prof100State));

		// Directly remove post10 and prof100 and flush.
		$relSession->remove($post10);
		$relSession->remove($prof100);
		$relSession->flush();

		// Now attach post30 & set prof200: ChangeSet must not crash on deleted baseline references!
		$relSession->relation($owner, 'posts')->attach($relSession->identify($posts, ['id' => 30]));
		$relSession->relation($owner, 'profile')->set($relSession->identify($profiles, ['id' => 200]));
		$relSession->flush();

		self::assertSame(1, $relDb->fetchRow('SELECT user_id FROM posts WHERE id = 30')['user_id']);
		self::assertSame(1, $relDb->fetchRow('SELECT user_id FROM profiles WHERE id = 200')['user_id']);
	}

	public function testRegressionMedium2UnboundUniqueTargetUpdateEditsLookupFieldOnSqlite(): void
	{
		RecordingRelationPersistencePlanner::reset();
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, email TEXT NOT NULL UNIQUE)');
		$db->exec("INSERT INTO users (id, email) VALUES (1, 'old@example.test')");

		$registry = new Registry();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('email', 'string')->end();
		$users->hasMany('self_links', 'users')->persistencePlanner(RecordingRelationPersistencePlanner::class);

		$session = new Session($db->commandExecutor);
		$actor = RecordState::clean($users->getKey(1), ['id' => 1, 'email' => 'old@example.test']);
		$session->getRecords()->add($actor);
		$rel = new ToManyRelationState($actor, 'self_links', $this->schemaForRecordFields($users, ['id' => ['field' => 'id']]));
		$rel->add($actor);
		$session->getRelations()->add($rel);

		RecordingRelationPersistencePlanner::$effectsCallback = static fn (): iterable => [
			RowEffect::update(RowTarget::unique($users, ['email' => 'old@example.test']), ['email' => 'new@example.test']),
		];

		try {
			$session->flush();
		} finally {
			RecordingRelationPersistencePlanner::reset();
		}

		self::assertSame(['id' => 1, 'email' => 'new@example.test'], $db->fetchRow('SELECT * FROM users WHERE id = 1'));
	}

	public function testRegressionMedium3SelfReferencingNodeCodeUpdateSetsParentToSelfInOneFlush(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE nodes (id INTEGER PRIMARY KEY, code TEXT NOT NULL UNIQUE, parent_code TEXT REFERENCES nodes(code))');
		$db->exec("INSERT INTO nodes (id, code, parent_code) VALUES (1, 'old', NULL)");

		$registry = new Registry();
		$nodes = $registry->collection('nodes')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end()
			->field('parent_code', 'string')->nullable(true)->end();
		$nodes->belongsTo('parent', 'nodes')->innerKey('parent_code')->outerKey('code')->nullable(true);

		$spy = new SqliteSpyExecutor($db->commandExecutor);
		$session = new Session($spy);
		$row = $db->fetchRow('SELECT * FROM nodes WHERE id = 1');
		self::assertNotNull($row);
		$node = $this->loadTrackedRecord($session, $nodes, $row, [
			'id' => ['field' => 'id'],
			'code' => ['field' => 'code'],
			'parent_code' => ['field' => 'parent_code'],
		]);

		$session->update($node);
		$node->code = 'new';
		$session->relation($node, 'parent')->set($node);
		$session->flush();

		self::assertCount(1, $spy->commands);
		self::assertInstanceOf(UpdateCommand::class, $spy->commands[0]);
		self::assertSame(['code' => 'new', 'parent_code' => 'new'], $spy->commands[0]->getChanges());
		self::assertSame(['id' => 1, 'code' => 'new', 'parent_code' => 'new'], $db->fetchRow('SELECT * FROM nodes WHERE id = 1'));
	}

	private function createHarness(): SqliteMemoryHarness
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('PRAGMA foreign_keys = ON');

		return $db;
	}

	/**
	 * @return array{0: SqliteMemoryHarness, 1: CollectionInterface, 2: CollectionInterface, 3: CollectionInterface}
	 */
	private function createSurrogateM2mSchema(): array
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT NOT NULL)');
		$db->exec('CREATE TABLE user_tag (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id), tag_id INTEGER NOT NULL REFERENCES tags(id), role TEXT NOT NULL DEFAULT \'member\', UNIQUE (user_id, tag_id))');

		$registry = new Registry();
		$tags = $registry->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('label', 'string')->end();
		$through = $registry->collection('user_tag')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->field('role', 'string')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();

		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		$tags->relation('users', M2MRelation::class)
			->collection('users')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('tag_id')
				->outerKey('user_id')
				->end();
		$users->hasMany('pivots', 'user_tag')->innerKey('id')->outerKey('user_id');
		$tags->hasMany('pivots', 'user_tag')->innerKey('id')->outerKey('tag_id');

		return [$db, $users, $tags, $through];
	}

	/**
	 * @return array<string, array{field: string}>
	 */
	private function pivotMapping(): array
	{
		return [
			'id' => ['field' => 'id'],
			'user_id' => ['field' => 'user_id'],
			'tag_id' => ['field' => 'tag_id'],
			'role' => ['field' => 'role'],
		];
	}

	private function loadPostById(
		SqliteMemoryHarness $db,
		Session $session,
		CollectionInterface $posts,
		int $id,
	): stdClass {
		$row = $db->fetchRow('SELECT * FROM posts WHERE id = ?', [$id]);
		self::assertNotNull($row);

		return $this->loadTrackedRecord($session, $posts, $row, [
			'id' => ['field' => 'id'],
			'user_id' => ['field' => 'user_id'],
			'title' => ['field' => 'title'],
		]);
	}

	/**
	 * @param array<string, mixed> $row
	 * @param array<string, array{field: string}> $fields
	 */
	private function loadTrackedRecord(
		Session $session,
		CollectionInterface $collection,
		array $row,
		array $fields,
	): stdClass {
		$object = new stdClass();
		foreach ($row as $field => $value) {
			$object->{$field} = $value;
		}
		$schema = $this->schemaForRecordFields($collection, $fields);
		$record = RecordState::clean($collection->getKeyFromRecord($row), $row);
		$session->getRecords()->add($record);
		$this->adoptWithRecord($session, $object, $schema, $record);

		return $object;
	}

	/**
	 * @param array<string, array{field: string}> $fields
	 */
	private function schemaForRecordFields(CollectionInterface $collection, array $fields): RepresentationSchema
	{
		$schema = new RepresentationSchema($collection);
		foreach ($fields as $path => $spec) {
			$schema->addField(new RepresentationFieldSchema($path, $collection, $spec['field']));
		}

		return $schema;
	}

	/**
	 * @param list<CommandInterface> $commands
	 * @param class-string<CommandInterface> $type
	 */
	private function findCommandIndex(array $commands, string $type, string $collectionName): int
	{
		foreach ($commands as $index => $command) {
			if ($command instanceof $type && $command->getCollection()->getName() === $collectionName) {
				return $index;
			}
		}

		self::fail(sprintf('Command %s for collection %s not found.', $type, $collectionName));
	}

	/**
	 * @param list<CommandInterface> $commands
	 * @param array<string, mixed> $identity
	 */
	private function findUpdateIndexForIdentity(array $commands, string $collectionName, array $identity): int
	{
		foreach ($commands as $index => $command) {
			if (
				$command instanceof UpdateCommand
				&& $command->getCollection()->getName() === $collectionName
				&& $command->getIdentity() === $identity
			) {
				return $index;
			}
		}

		self::fail(sprintf('UpdateCommand for %s with expected identity not found.', $collectionName));
	}
}

final class SqliteSpyExecutor implements TransactionalCommandExecutorInterface
{
	/** @var list<CommandInterface> */
	public array $commands = [];

	public function __construct(
		private readonly TransactionalCommandExecutorInterface $inner,
	) {
	}

	public function execute(CommandInterface $command): CommandResult
	{
		$this->commands[] = $command;

		return $this->inner->execute($command);
	}

	public function isInTransaction(): ?bool
	{
		return $this->inner->isInTransaction();
	}

	public function transaction(callable $callback): mixed
	{
		return $this->inner->transaction($callback);
	}
}

final class TenantGenerator implements PhpFieldGeneratorInterface
{
	public function __construct(
		private readonly int $tenantId,
	) {
	}

	public function generate(GenerationContext $context): mixed
	{
		return $this->tenantId;
	}
}

final class SharedTenantM2mPlanner implements RelationPersistencePlannerInterface
{
	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
	}

	/**
	 * @return iterable<RowEffect>
	 */
	public function plan(RelationInterface $relation, RelationChange $change): iterable
	{
		if (! $change instanceof ToManyRelationChange || ! $relation instanceof M2MRelation) {
			return;
		}

		$through = $relation->getThrough()->getCollection();
		$owner = $change->getOwner();

		foreach ($change->getAdded() as $target) {
			$values = ['tenant_id' => $owner->getValueRef('tenant_id')];
			foreach ($relation->getKeyPairing()->getPairs() as ['left' => $ownerField, 'right' => $throughField]) {
				$values[$throughField] = $owner->getValueRef($ownerField);
			}
			foreach ($relation->getThrough()->getKeyPairing()->getPairs() as ['left' => $throughField, 'right' => $targetField]) {
				$values[$throughField] = $target->getValueRef($targetField);
			}

			yield RowEffect::insert(RowTarget::unique($through, $values), $values)
				->after($owner, $target)
				->requireSameValue('tenant_id', $target->getValueRef('tenant_id'));
		}
	}
}

final class CustomAuditRelationPlanner implements RelationPersistencePlannerInterface
{
	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
	}

	/**
	 * @return iterable<RowEffect>
	 */
	public function plan(RelationInterface $relation, RelationChange $change): iterable
	{
		if (! $change instanceof ToOneRelationChange || $change->getTarget() === null) {
			return;
		}

		$owner = $change->getOwner();

		yield RowEffect::update($change->getTarget(), [
			'user_id' => $owner->getValueRef('id'),
		])->after($owner);
	}
}
