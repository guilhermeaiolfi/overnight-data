<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use DateTimeImmutable;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\NowGenerator;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\MutableM2MRelation;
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
use PDOException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomMutableRelation;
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

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->nullable(true)->end()
			->field('title', 'string')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');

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

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->nullable(true)->end()
			->field('title', 'string')->end();
		$profiles = $definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->nullable(true)->end()
			->field('bio', 'string')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->exclusive(true);
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$profiles = $registry->getCollection('profiles');
		$users = $registry->getCollection('users');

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

	public function testScenario3M2mAttachCoalesceDisjointPivotEditAndZeroRowDetach(): void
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

		// 3b: Forward + inverse attach on brand-new generated-ID user and tag coalesces to 1 INSERT (3 SQL commands total).
		$spy->commands = [];
		$genSession = new Session($spy);
		$newUser = (object) ['name' => 'GeneratedUser'];
		$newTag = (object) ['label' => 'GeneratedTag'];
		$genSession->create($newUser, $this->schemaForRecordFields($users, ['name' => ['field' => 'name']]));
		$genSession->create($newTag, $this->schemaForRecordFields($tags, ['label' => ['field' => 'label']]));
		$genSession->relation($newUser, 'tags')->attach($newTag);
		$genSession->relation($newTag, 'users')->attach($newUser);
		$genSession->flush();

		self::assertCount(3, $spy->commands);
		$genUserId = $genSession->getRepresentations()->get($newUser)->getSingleRecord()?->getKey()?->getFieldValue('id');
		$genTagId = $genSession->getRepresentations()->get($newTag)->getSingleRecord()?->getKey()?->getFieldValue('id');
		self::assertNotNull($genUserId);
		self::assertNotNull($genTagId);
		self::assertSame(
			['user_id' => $genUserId, 'tag_id' => $genTagId, 'role' => 'member'],
			$db->fetchRow('SELECT user_id, tag_id, role FROM user_tag WHERE user_id = ? AND tag_id = ?', [$genUserId, $genTagId]),
		);

		// 3c: Tracked pivot loaded with join fields + direct edit on tuple (1,2) + M2M detach of disjoint tuple (10,10) -> both succeed!
		$db->exec("INSERT INTO users (id, name) VALUES (10, 'Linus')");
		$db->exec("INSERT INTO tags (id, label) VALUES (10, 'SQL'), (11, 'ORM')");
		$db->exec("INSERT INTO user_tag (id, user_id, tag_id, role) VALUES (50, 10, 10, 'member')");

		$spy->commands = [];
		$disjointSession = new Session($spy);
		$fullPivotRow = $db->fetchRow('SELECT * FROM user_tag WHERE user_id = 1 AND tag_id = 2');
		self::assertNotNull($fullPivotRow);
		$fullPivot = $this->loadTrackedRecord($disjointSession, $through, $fullPivotRow, $this->pivotMapping());
		$disjointSession->update($fullPivot);
		$fullPivot->role = 'maintainer';
		$disjointSession->relation($disjointSession->identify($users, ['id' => 10]), 'tags')
			->detach($disjointSession->identify($tags, ['id' => 10]));
		$disjointSession->flush();

		self::assertSame('maintainer', $db->fetchRow('SELECT role FROM user_tag WHERE user_id = 1 AND tag_id = 2')['role']);
		self::assertNull($db->fetchRow('SELECT * FROM user_tag WHERE user_id = 10 AND tag_id = 10'));

		// 3d: Guarded unloaded M2M detach against concurrently reassigned pivot affects 0 rows, preserves DB row, and FlushReverter preserves it.
		$history = new FlushHistory();
		$staleSession = new Session($db->commandExecutor, observer: $history);
		$reverter = new FlushReverter($history, $db->commandExecutor);
		$reassignedRow = $db->fetchRow('SELECT * FROM user_tag WHERE user_id = 1 AND tag_id = 2');
		self::assertNotNull($reassignedRow);
		$staleSession->relation($staleSession->identify($users, ['id' => 1]), 'tags')
			->detach($staleSession->identify($tags, ['id' => 2]));

		// Concurrently reassign the pivot row in SQLite before flush!
		$db->exec('UPDATE user_tag SET tag_id = 11 WHERE id = ' . (int) $reassignedRow['id']);

		$staleSession->flush('Stale M2M detach');

		self::assertSame(
			['id' => $reassignedRow['id'], 'user_id' => 1, 'tag_id' => 11, 'role' => 'maintainer'],
			$db->fetchRow('SELECT * FROM user_tag WHERE id = ?', [$reassignedRow['id']]),
		);
		self::assertSame(0, $history->latest()->changes[0]->affectedRows);

		$reverter->revertLast();
		self::assertSame(
			['id' => $reassignedRow['id'], 'user_id' => 1, 'tag_id' => 11, 'role' => 'maintainer'],
			$db->fetchRow('SELECT * FROM user_tag WHERE id = ?', [$reassignedRow['id']]),
		);

		// 3e: Unloaded M2M detach deletes by unique tuple.
		$unloadSession = new Session($spy);
		$unloadSession->relation($unloadSession->identify($users, ['id' => 1]), 'tags')
			->detach($unloadSession->identify($tags, ['id' => 11]));
		$unloadSession->flush();
		self::assertNull($db->fetchRow('SELECT * FROM user_tag WHERE user_id = 1 AND tag_id = 11'));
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

		$definitions = new Definitions();
		$tags = $definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end()->field('label', 'string')->end();
		$through = $definitions->collection('person_tag')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('person_code', 'string')->end()
			->field('tag_id', 'int')->end();
		$notes = $definitions->collection('notes')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('person_code', 'string')->nullable(true)->end()
			->field('body', 'string')->end();
		$people = $definitions->collection('people')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end()
			->field('name', 'string')->end();
		$people->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey('code')
			->outerKey('id')
			->through('person_tag')
				->innerKey('person_code')
				->outerKey('tag_id')
				->end();
		$people->hasMany('notes', 'notes')->innerKey('code')->outerKey('person_code')->nullable(true);
		$registry = $definitions->build();
		$tags = $registry->getCollection('tags');
		$notes = $registry->getCollection('notes');
		$people = $registry->getCollection('people');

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

		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$codes = $definitions->collection('codes')->primaryKey('id')->field('id', 'int')->end();
		$tags = $definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end()->field('code_id', 'int')->end();
		$definitions->collection('user_tag')->field('user_id', 'int')->end()->field('tag_code', 'int')->end();
		$tags->belongsTo('code', 'codes')->innerKey('code_id')->outerKey('id')->end();
		$users->relation('tags', MutableM2MRelation::class)
			->collection('tags')->innerKey('id')->outerKey('code_id')
			->through('user_tag')->innerKey('user_id')->outerKey('tag_code')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$codes = $registry->getCollection('codes');
		$tags = $registry->getCollection('tags');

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

		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('tenant_id', 'int')->end();
		$tags = $definitions->collection('tags')->primaryKey('id', 'shard_id')->field('id', 'int')->end()->field('shard_id', 'int')->end()->field('tenant_id', 'int')->end();
		$definitions->collection('user_tag')->field('tenant_id', 'int')->end()->field('user_id', 'int')->end()->field('tag_id', 'int')->end();
		$users->relation('tags', MutableM2MRelation::class)
			->collection('tags')->innerKey(['tenant_id', 'id'])->outerKey(['tenant_id', 'id'])
			->through('user_tag')->innerKey(['tenant_id', 'user_id'])->outerKey(['tenant_id', 'tag_id'])->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$tags = $registry->getCollection('tags');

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

		$definitions = new Definitions();
		$tags = $definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 10, When::INSERT)->end()
			->field('label', 'string')->end();
		$definitions->collection('user_tag')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 10, When::INSERT)->end()
			->field('name', 'string')->end();
		$users->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end()
			->persistencePlanner(SharedTenantM2mPlanner::class);
		$registry = $definitions->build();
		$tags = $registry->getCollection('tags');
		$users = $registry->getCollection('users');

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
		$definitions = new Definitions();
		$mTags = $definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 99, When::INSERT)->end()
			->field('label', 'string')->end();
		$definitions->collection('user_tag')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$mUsers = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(TenantGenerator::class, 10, When::INSERT)->end()
			->field('name', 'string')->end();
		$mUsers->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end()
			->persistencePlanner(SharedTenantM2mPlanner::class);
		$mismatchRegistry = $definitions->build();
		$mTags = $mismatchRegistry->getCollection('tags');
		$mUsers = $mismatchRegistry->getCollection('users');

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

		$definitions = new Definitions();
		$tags = $definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'string')->generator(UuidGenerator::class, null, When::INSERT)->end()
			->field('label', 'string')->end();
		$through = $definitions->collection('user_tag')
			->primaryKey('id')
			->field('id', 'string')->generator(UuidGenerator::class, null, When::INSERT)->end()
			->field('user_id', 'string')->end()
			->field('tag_id', 'string')->end()
			->field('attached_at', 'datetime')->generator(NowGenerator::class, 'UTC', When::INSERT)->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'string')->generator(UuidGenerator::class, null, When::INSERT)->end()
			->field('name', 'string')->end()
			->field('created_at', 'datetime')->generator(NowGenerator::class, 'UTC', When::INSERT)->end();
		$users->hasMany('pivots', 'user_tag')->innerKey('id')->outerKey('user_id');
		$tags->hasMany('pivots', 'user_tag')->innerKey('id')->outerKey('tag_id');
		$registry = $definitions->build();
		$tags = $registry->getCollection('tags');
		$through = $registry->getCollection('user_tag');
		$users = $registry->getCollection('users');

		$session = new Session($db->commandExecutor);
		$user = RecordState::new($users, ['name' => 'Ada']);
		$tag = RecordState::new($tags, ['label' => 'Gen']);
		$pivot = RecordState::new($through, ['user_id' => null, 'tag_id' => null]);
		$session->getRecords()->add($user);
		$session->getRecords()->add($tag);
		$session->getRecords()->add($pivot);
		$userPivots = new ToManyRelationState($user, 'pivots');
		$userPivots->add($pivot);
		$tagPivots = new ToManyRelationState($tag, 'pivots');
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
		$items = (new Definitions())->collection('items')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->end()->build()->getCollection('items');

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

	public function testFailedCommitRollsBackSqlAndKeepsAdmittedCreateAndPatchForRetry(): void
	{
		$db = $this->createHarness();
		$db->exec('PRAGMA foreign_keys = ON');
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id) DEFERRABLE INITIALLY DEFERRED, title TEXT NOT NULL)');
		$db->exec('INSERT INTO users (id) VALUES (1)');
		$db->exec("INSERT INTO posts (id, user_id, title) VALUES (5, 1, 'old')");

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->end();
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$spy = new SqliteSpyExecutor($db->commandExecutor);
		$session = new Session($spy);
		$loaded = $this->loadPostById($db, $session, $posts, 5);
		$loadedState = $session->getRepresentations()->get($loaded);
		self::assertNotNull($loadedState);
		$record = $loadedState->requireRootRecord();
		self::assertTrue($record->isClean());

		$draft = $this->representation(['user_id' => 2, 'title' => 'draft']);
		$patch = $this->representation(['id' => 5, 'title' => 'patch']);
		$session->create($draft, $loadedState->getSchema());
		$session->update($patch, $loadedState->getSchema());
		$intents = $session->getContext()->getIntents();

		try {
			$session->flush();
			self::fail('Expected the deferred foreign key to fail at commit.');
		} catch (PDOException $exception) {
			self::assertStringContainsString('FOREIGN KEY constraint failed', $exception->getMessage());
			self::assertSame('commit', $exception->getTrace()[0]['function']);
		}

		self::assertCount(2, $spy->commands);
		self::assertFalse($db->connection->isInTransaction());
		self::assertSame(['id' => 5, 'user_id' => 1, 'title' => 'old'], $db->fetchRow('SELECT * FROM posts WHERE id = 5'));
		self::assertNull($db->fetchRow('SELECT * FROM posts WHERE id <> 5'));
		self::assertFalse($intents->has($draft));
		self::assertFalse($intents->has($patch));
		self::assertSame($record, $session->getRepresentations()->get($patch)?->requireRootRecord());
		$draftRecord = $session->getRepresentations()->get($draft)?->requireRootRecord();
		self::assertNotNull($draftRecord);
		self::assertTrue($draftRecord->isNew());
		self::assertNull($draftRecord->getKey());
		self::assertFalse($draftRecord->hasValue('id'));
		self::assertNull($session->getRecords()->getByKey($posts->getKey(6)));
		self::assertTrue($record->isDirty());
		self::assertSame('old', $record->getOriginalValues()['title']);
		self::assertSame(['title' => 'patch'], $record->getDirtyValues());
		self::assertSame('old', $loaded->title);
		self::assertSame('old', $loadedState->getBaseline('title'));

		$db->exec('INSERT INTO users (id) VALUES (2)');
		$session->flush();

		self::assertTrue($draftRecord->isClean());
		self::assertSame($draftRecord, $session->getRecords()->getByKey($posts->getKey(6)));
		self::assertTrue($record->isClean());
		self::assertSame('patch', $record->getOriginalValues()['title']);
		self::assertSame(['id' => 5, 'user_id' => 1, 'title' => 'patch'], $db->fetchRow('SELECT * FROM posts WHERE id = 5'));
		self::assertSame(['id' => 6, 'user_id' => 2, 'title' => 'draft'], $db->fetchRow('SELECT * FROM posts WHERE id = 6'));
	}

	public function testScenario9CustomRelationWithStatelessPlannerWorksEndToEnd(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$db->exec('CREATE TABLE logs (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER NOT NULL REFERENCES users(id), message TEXT NOT NULL)');

		$definitions = new Definitions();
		$logs = $definitions->collection('logs')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('message', 'string')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$users->relation('logs', CustomMutableRelation::class)
			->collection('logs')
			->innerKey('id')
			->outerKey('user_id')
			->persistencePlanner(CustomAuditRelationPlanner::class);
		$registry = $definitions->build();
		$logs = $registry->getCollection('logs');
		$users = $registry->getCollection('users');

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

		$items = (new Definitions())->collection('items')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->end()->build()->getCollection('items');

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

		$definitions = new Definitions();
		$items = $definitions->collection('items')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('version', 'int')->end()
			->field('title', 'string')->end();
		$logs = $definitions->collection('logs')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('note', 'string')->end();
		$items->hasMany('logs', 'logs')->innerKey('id')->outerKey('id')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$registry = $definitions->build();
		$items = $registry->getCollection('items');
		$logs = $registry->getCollection('logs');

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
		$relState = new ToManyRelationState($itemState, 'logs');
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
		$rel2 = new ToManyRelationState($itemState2, 'logs');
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

	public function testRegressionHigh5PurgesDeletedAndEvictedRecordsFromRepresentationsAndRelationBaselines(): void
	{
		$db = $this->createHarness();
		$db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, version INTEGER NOT NULL, title TEXT NOT NULL)');
		$db->exec('CREATE TABLE logs (id INTEGER PRIMARY KEY AUTOINCREMENT, note TEXT NOT NULL)');
		$db->exec("INSERT INTO items (id, version, title) VALUES (1, 1, 'Initial')");

		$definitions = new Definitions();
		$items = $definitions->collection('items')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('version', 'int')->end()
			->field('title', 'string')->end();
		$logs = $definitions->collection('logs')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('note', 'string')->end();
		$items->hasMany('logs', 'logs')->innerKey('id')->outerKey('id')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$registry = $definitions->build();
		$items = $registry->getCollection('items');
		$logs = $registry->getCollection('logs');

		// 1) Zero-row guarded update evicts stale DTO from RepresentationStateStore.
		$session = new Session($db->commandExecutor);
		$itemDto = $this->loadTrackedRecord($session, $items, ['id' => 1, 'version' => 1, 'title' => 'Initial'], [
			'id' => ['field' => 'id'],
			'version' => ['field' => 'version'],
			'title' => ['field' => 'title'],
		]);
		$itemState = $session->getRecords()->getByKey($items->getKey(1));
		self::assertInstanceOf(RecordState::class, $itemState);

		$trigger = RecordState::new($logs, ['note' => 'noop']);
		$session->getRecords()->add($trigger);
		$triggerRel = new ToManyRelationState($itemState, 'logs');
		$triggerRel->add($trigger);
		$session->getRelations()->add($triggerRel);

		$db->exec('UPDATE items SET version = 2 WHERE id = 1');

		RecordingRelationPersistencePlanner::$effectsCallback = static function (mixed $rel, RelationChange $change): iterable {
			$owner = $change->getOwner();
			$source = new CollectionFieldSource($owner->getCollection());

			yield RowEffect::update(
				$owner,
				['title' => 'Ghost'],
				[$source->field('version')->eq(1)],
				expectedAffectedRows: ExpectedAffectedRows::zeroOrOne(),
				fieldSource: $source,
			);
		};

		try {
			$session->flush();
		} finally {
			RecordingRelationPersistencePlanner::reset();
		}

		self::assertFalse($session->getRepresentations()->has($itemDto));
		$itemDto->title = 'mutated';

		try {
			$session->sync($itemDto);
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

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->nullable(true)->end()->field('title', 'string')->end();
		$profiles = $definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->nullable(true)->end()->field('bio', 'string')->end();
		$uColl = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('name', 'string')->end();
		$uColl->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$uColl->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);
		$reg = $definitions->build();
		$posts = $reg->getCollection('posts');
		$profiles = $reg->getCollection('profiles');
		$uColl = $reg->getCollection('users');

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

		$relSession->getRelations()->add(ToManyRelationState::full($ownerState, 'posts', [$post10State, $post20State]));
		$relSession->getRelations()->add(ToOneRelationState::known($ownerState, 'profile', $prof100State));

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

		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('email', 'string')->end();
		$users->hasMany('self_links', 'users')->innerKey('id')->outerKey('id')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$session = new Session($db->commandExecutor);
		$actor = RecordState::clean($users->getKey(1), ['id' => 1, 'email' => 'old@example.test']);
		$session->getRecords()->add($actor);
		$rel = new ToManyRelationState($actor, 'self_links');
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

		$definitions = new Definitions();
		$nodes = $definitions->collection('nodes')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end()
			->field('parent_code', 'string')->nullable(true)->end();
		$nodes->belongsTo('parent', 'nodes')->innerKey('parent_code')->outerKey('code')->nullable(true);
		$registry = $definitions->build();
		$nodes = $registry->getCollection('nodes');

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

		$definitions = new Definitions();
		$tags = $definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('label', 'string')->end();
		$through = $definitions->collection('user_tag')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->field('role', 'string')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();

		$users->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		$tags->relation('users', MutableM2MRelation::class)
			->collection('users')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('tag_id')
				->outerKey('user_id')
				->end();
		$users->hasMany('pivots', 'user_tag')->innerKey('id')->outerKey('user_id');
		$tags->hasMany('pivots', 'user_tag')->innerKey('id')->outerKey('tag_id');
		$registry = $definitions->build();
		$tags = $registry->getCollection('tags');
		$through = $registry->getCollection('user_tag');
		$users = $registry->getCollection('users');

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
