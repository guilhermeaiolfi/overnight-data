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
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\History\FlushHistory;
use ON\Data\ORM\History\FlushReverter;
use ON\Data\ORM\History\HistoryException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\DeleteCommand;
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
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomRelation;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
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
		$staleSession = new Session($db->commandExecutor, history: $history);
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

			// Journaled flush rejects active outer transaction with HistoryException.
			$journaled = new Session($db->commandExecutor, history: new FlushHistory());
			$t2 = (object) ['title' => 'T2'];
			$journaled->create($t2, $this->schemaForRecordFields($items, ['title' => ['field' => 'title']]));

			try {
				$journaled->flush();
				self::fail('Expected HistoryException for active transaction.');
			} catch (HistoryException $exception) {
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
		$session = new Session($db->commandExecutor, history: $history);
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
