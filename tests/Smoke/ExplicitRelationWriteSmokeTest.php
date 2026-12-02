<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Session;
use ON\Data\Query\Relation\LoadStrategy;
use function ON\Data\Query\x;
use ON\Data\Schema\RelationLoadKnowledge;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class ExplicitRelationWriteSmokeTest extends TestCase
{
	public function testM2MUnloadedAttachDetachAbsentDetachFullReplaceAndClear(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT)');
		$harness->exec('CREATE TABLE user_tag (user_id INTEGER, tag_id INTEGER, PRIMARY KEY (user_id, tag_id))');
		$harness->exec("INSERT INTO users VALUES (1, 'Ada')");
		$harness->exec("INSERT INTO tags VALUES (10, 'php'), (20, 'orm'), (30, 'sql')");
		$harness->exec('INSERT INTO user_tag VALUES (1, 10), (1, 20)');

		[$users, $tags] = $this->m2mRegistry();
		$session = new Session($harness->commandExecutor);

		$user = $session->identify($users, 1);
		$tag10 = $session->identify($tags, 10);
		$tag30 = $session->identify($tags, 30);
		$absent99 = $session->identify($tags, 99);

		// Unloaded attach/detach including detaching a non-existent link safely
		$session->relation($user, 'tags')
			->attach($tag30)
			->detach($tag10, $absent99);
		$session->flush();

		self::assertSame(
			[['tag_id' => 20], ['tag_id' => 30]],
			$harness->connection->fetchAll('SELECT tag_id FROM user_tag WHERE user_id = 1 ORDER BY tag_id'),
		);

		// Re-fetch full load allows replace and clear
		$query = $harness->database->query($users);
		$query->select($query->id, $query->name);
		$query->tags->select($query->tags->id, $query->tags->label);
		$loaded = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $loaded);
		$session->relation($loaded, 'tags')->replace([$session->identify($tags, 10)]);
		$session->flush();

		self::assertSame(
			[['tag_id' => 10]],
			$harness->connection->fetchAll('SELECT tag_id FROM user_tag WHERE user_id = 1 ORDER BY tag_id'),
		);

		$session->relation($loaded, 'tags')->clear();
		$session->flush();

		self::assertSame(
			[],
			$harness->connection->fetchAll('SELECT tag_id FROM user_tag WHERE user_id = 1'),
		);
	}

	public function testHasManyNullableAttachUnloadedDetachPreconditionFailureRollbackAndFullReplace(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER NULL)');
		$harness->exec("INSERT INTO users VALUES (1, 'Ada'), (2, 'Grace')");
		$harness->exec("INSERT INTO posts VALUES (10, 'Owned', 1), (11, 'OtherOwner', 2), (12, 'Free', NULL)");

		[$users, $posts] = $this->hasManyRegistry(nullable: true);
		$session = new Session($harness->commandExecutor);
		$ada = $session->identify($users, 1);

		// Attach free post + detach owned post on unloaded collection
		$session->relation($ada, 'posts')
			->attach($session->identify($posts, 12))
			->detach($session->identify($posts, 10));
		$session->flush();

		self::assertNull($harness->fetchRow('SELECT user_id FROM posts WHERE id = 10')['user_id']);
		self::assertSame(1, $harness->fetchRow('SELECT user_id FROM posts WHERE id = 12')['user_id']);

		// Detaching child owned by another user fails SQL precondition and rolls back entire flush cleanly
		$ada->name = 'Should Rollback';
		$uq = $harness->database->query($users);
		$session->update($ada, $uq->select($uq->id, $uq->name)->projection());
		$session->relation($ada, 'posts')->detach($session->identify($posts, 11));

		try {
			$session->flush();
			self::fail('Expected AffectedRowsException when detaching unowned child.');
		} catch (UnexpectedAffectedRowsException) {
			self::assertSame('Ada', $harness->fetchRow('SELECT name FROM users WHERE id = 1')['name']);
			self::assertSame(2, $harness->fetchRow('SELECT user_id FROM posts WHERE id = 11')['user_id']);
			$adaRecord = $session->getRecords()->getByKey($users->getKey(1));
			self::assertNotNull($adaRecord);
			self::assertTrue($adaRecord->isDirty());
			$rel = $session->getRelations()->get($adaRecord, 'posts');
			self::assertInstanceOf(ToManyRelationState::class, $rel);
			self::assertTrue($rel->hasChanges());
		}

		// Clean session for full-load replace/clear & unknown-detach check
		$session2 = new Session($harness->commandExecutor);
		$q2 = $harness->database->query($users);
		$q2->select($q2->id, $q2->name);
		$q2->posts->select($q2->posts->id, $q2->posts->title);
		$loaded = $q2->where(x()->eq($q2->id, 1))->to(stdClass::class)->writable($session2)->fetchOne();
		self::assertInstanceOf(stdClass::class, $loaded);

		try {
			$session2->relation($loaded, 'posts')->detach($session2->identify($posts, 11));
			self::fail('Expected full-load unknown detach failure.');
		} catch (StateException) {
		}

		$session2->relation($loaded, 'posts')->clear();
		$session2->flush();
		self::assertNull($harness->fetchRow('SELECT user_id FROM posts WHERE id = 12')['user_id']);
	}

	public function testHasManyNonNullableNonExclusiveThrowsRelationPersistenceExceptionOnFlush(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER NOT NULL)');
		$harness->exec("INSERT INTO users VALUES (1, 'Ada')");
		$harness->exec("INSERT INTO posts VALUES (10, 'Locked', 1)");

		[$users, $posts] = $this->hasManyRegistry(nullable: false, exclusive: false);
		$session = new Session($harness->commandExecutor);
		$session->relation($session->identify($users, 1), 'posts')->detach($session->identify($posts, 10));

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('not nullable');
		$session->flush();
	}

	public function testHasManyExclusiveDeletesDetachedAndReplacedChildrenWithOwnershipGuard(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER NOT NULL)');
		$harness->exec("INSERT INTO users VALUES (1, 'Ada'), (2, 'Grace')");
		$harness->exec("INSERT INTO posts VALUES (10, 'DropDirect', 1), (11, 'Keep', 1), (12, 'ReplaceDrop', 1), (20, 'GracePost', 2)");

		[$users, $posts] = $this->hasManyRegistry(nullable: false, exclusive: true);
		$session = new Session($harness->commandExecutor);
		$ada = $session->identify($users, 1);

		// Unloaded detach of Grace's post must fail ownership precondition and NOT delete row 20
		$session->relation($ada, 'posts')->detach($session->identify($posts, 20));

		try {
			$session->flush();
			self::fail('Expected AffectedRowsException.');
		} catch (UnexpectedAffectedRowsException) {
			self::assertNotNull($harness->fetchRow('SELECT id FROM posts WHERE id = 20'));
		}

		$session2 = new Session($harness->commandExecutor);
		$ada2 = $session2->identify($users, 1);
		$session2->relation($ada2, 'posts')->detach($session2->identify($posts, 10));
		$session2->flush();
		self::assertNull($harness->fetchRow('SELECT id FROM posts WHERE id = 10'));

		$q2 = $harness->database->query($users);
		$q2->select($q2->id, $q2->name);
		$q2->posts->select($q2->posts->id, $q2->posts->title);
		$loaded = $q2->where(x()->eq($q2->id, 1))->to(stdClass::class)->writable($session2)->fetchOne();
		self::assertInstanceOf(stdClass::class, $loaded);
		$session2->relation($loaded, 'posts')->replace([$loaded->posts[0]]);
		$session2->flush();

		self::assertSame(
			[['id' => 11], ['id' => 20]],
			$harness->connection->fetchAll('SELECT id FROM posts ORDER BY id'),
		);
	}

	public function testHasManyNonPkJoinUnloadedDetachUsesRelatedRowPreconditionAndSchedulesBeforeOwnerCodeEdit(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, code TEXT, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, author_code TEXT NULL)');
		$harness->exec("INSERT INTO users VALUES (1, 'ADA', 'Ada'), (2, 'GRACE', 'Grace')");
		$harness->exec("INSERT INTO posts VALUES (10, 'Ada Post', 'ADA'), (20, 'Grace Post', 'GRACE')");

		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('author_code', 'string')->nullable(true)->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('code')->outerKey('author_code')->nullable(true);

		// 1. Detaching Grace's post from PK-identified Ada must fail RelatedRowPrecondition and roll back
		$sessionFail = new Session($harness->commandExecutor);
		$sessionFail->relation($sessionFail->identify($users, 1), 'posts')->detach($sessionFail->identify($posts, 20));

		try {
			$sessionFail->flush();
			self::fail('Expected AffectedRowsException on non-PK RelatedRowPrecondition mismatch.');
		} catch (UnexpectedAffectedRowsException) {
			self::assertSame('GRACE', $harness->fetchRow('SELECT author_code FROM posts WHERE id = 20')['author_code']);
		}

		// 2. Changing owner's code AND detaching post in same flush unlinks post while owner still matches 'ADA', then updates user.code -> 'ADA2'
		$session = new Session($harness->commandExecutor);
		$q = $harness->database->query($users);
		$user = $q->select($q->id, $q->code, $q->name)->where(x()->eq($q->id, 1))->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $user);

		$user->code = 'ADA2';
		$session->relation($user, 'posts')->detach($session->identify($posts, 10));
		$session->flush();

		self::assertSame('ADA2', $harness->fetchRow('SELECT code FROM users WHERE id = 1')['code']);
		self::assertNull($harness->fetchRow('SELECT author_code FROM posts WHERE id = 10')['author_code']);
	}

	public function testHasOneUniqueSwapClearAndBaselineRules(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, label TEXT, user_id INTEGER NULL UNIQUE)');
		$harness->exec("INSERT INTO users VALUES (1, 'Ada'), (2, 'EmptyUser')");
		$harness->exec("INSERT INTO profiles VALUES (10, 'First', 1), (11, 'Second', NULL), (12, 'Third', NULL)");

		[$users, $profiles] = $this->hasOneRegistry(nullable: true, exclusive: false);

		// Unloaded existing owner throws StateException
		$sessionUnloaded = new Session($harness->commandExecutor);

		try {
			$sessionUnloaded->relation($sessionUnloaded->identify($users, 1), 'profile')
				->set($sessionUnloaded->identify($profiles, 11));
			self::fail('Expected StateException when HasOne baseline is unknown.');
		} catch (StateException $e) {
			self::assertStringContainsString('known baseline', $e->getMessage());
		}

		// Filtered HasOne returning null does NOT mark baseline known
		$sessionFiltered = new Session($harness->commandExecutor);
		$filteredQuery = $harness->database->query($users);
		$filteredQuery->select($filteredQuery->id, $filteredQuery->name);
		$filteredQuery->profile->select($filteredQuery->profile->id, $filteredQuery->profile->label)
			->strategy(LoadStrategy::SEPARATE_QUERY)
			->where(x()->eq($filteredQuery->profile->label, 'Nonexistent'));
		$filteredUser = $filteredQuery->where(x()->eq($filteredQuery->id, 1))->to(stdClass::class)->writable($sessionFiltered)->fetchOne();
		self::assertInstanceOf(stdClass::class, $filteredUser);

		try {
			$sessionFiltered->relation($filteredUser, 'profile')->set($sessionFiltered->identify($profiles, 11));
			self::fail('Expected StateException when filtered HasOne load returned null.');
		} catch (StateException) {
		}

		// Full load HasOne swap succeeds against UNIQUE(user_id) because old -> new order unlinks 10 before linking 11
		$session = new Session($harness->commandExecutor);
		$fullQ = $harness->database->query($users);
		$fullQ->select($fullQ->id, $fullQ->name);
		$fullQ->profile->select($fullQ->profile->id, $fullQ->profile->label);
		$loaded = $fullQ->where(x()->eq($fullQ->id, 1))->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $loaded);

		$session->relation($loaded, 'profile')->set($session->identify($profiles, 11));
		$session->flush();

		self::assertNull($harness->fetchRow('SELECT user_id FROM profiles WHERE id = 10')['user_id']);
		self::assertSame(1, $harness->fetchRow('SELECT user_id FROM profiles WHERE id = 11')['user_id']);

		// Clear nullable profile unlinks row 11
		$session->relation($loaded, 'profile')->clear();
		$session->flush();
		self::assertNull($harness->fetchRow('SELECT user_id FROM profiles WHERE id = 11')['user_id']);

		// Unfiltered HasOne empty load allows set
		$emptyQ = $harness->database->query($users);
		$emptyQ->select($emptyQ->id, $emptyQ->name);
		$emptyQ->profile->select($emptyQ->profile->id, $emptyQ->profile->label);
		$emptyUser = $emptyQ->where(x()->eq($emptyQ->id, 2))->to(stdClass::class)->writable($session)->fetchOne();
		self::assertInstanceOf(stdClass::class, $emptyUser);
		$session->relation($emptyUser, 'profile')->set($session->identify($profiles, 12));
		$session->flush();
		self::assertSame(2, $harness->fetchRow('SELECT user_id FROM profiles WHERE id = 12')['user_id']);

		// Exclusive HasOne swap deletes old row against UNIQUE(user_id)
		$harness->exec('DELETE FROM profiles');
		$harness->exec("INSERT INTO profiles VALUES (20, 'Excl1', 1), (21, 'Excl2', NULL)");
		[$exclUsers, $exclProfiles] = $this->hasOneRegistry(nullable: false, exclusive: true);
		$sessionExcl = new Session($harness->commandExecutor);
		$exclQ = $harness->database->query($exclUsers);
		$exclQ->select($exclQ->id, $exclQ->name);
		$exclQ->profile->select($exclQ->profile->id, $exclQ->profile->label);
		$exclLoaded = $exclQ->where(x()->eq($exclQ->id, 1))->to(stdClass::class)->writable($sessionExcl)->fetchOne();
		self::assertInstanceOf(stdClass::class, $exclLoaded);

		$sessionExcl->relation($exclLoaded, 'profile')->set($sessionExcl->identify($exclProfiles, 21));
		$sessionExcl->flush();

		self::assertNull($harness->fetchRow('SELECT id FROM profiles WHERE id = 20'));
		self::assertSame(1, $harness->fetchRow('SELECT user_id FROM profiles WHERE id = 21')['user_id']);
	}

	public function testBelongsToSetAndClearOnUnloadedIdentifiedRecord(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, author_id INTEGER NULL)');
		$harness->exec("INSERT INTO users VALUES (1, 'Ada'), (2, 'Grace')");
		$harness->exec("INSERT INTO posts VALUES (10, 'Hello', 1)");

		[$nullablePosts, $nullableUsers] = $this->belongsToRegistry(nullable: true);
		$session = new Session($harness->commandExecutor);
		$post = $session->identify($nullablePosts, 10);

		$session->relation($post, 'author')->set($session->identify($nullableUsers, 2));
		$session->flush();
		self::assertSame(2, $harness->fetchRow('SELECT author_id FROM posts WHERE id = 10')['author_id']);

		$session->relation($post, 'author')->clear();
		$session->flush();
		self::assertNull($harness->fetchRow('SELECT author_id FROM posts WHERE id = 10')['author_id']);

		[$requiredPosts] = $this->belongsToRegistry(nullable: false);
		$sessionRequired = new Session($harness->commandExecutor);
		$sessionRequired->relation($sessionRequired->identify($requiredPosts, 10), 'author')->clear();

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('not nullable');
		$sessionRequired->flush();
	}

	public function testPartialToFullRefetchUpgradesBaselineWhilePreservingPendingEdits(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER NULL)');
		$harness->exec("INSERT INTO users VALUES (1, 'Ada')");
		$harness->exec("INSERT INTO posts VALUES (10, 'Match', 1), (11, 'Other', 1), (12, 'NewLink', NULL)");

		[$users, $posts] = $this->hasManyRegistry(nullable: true);
		$session = new Session($harness->commandExecutor);

		$partialQuery = $harness->database->query($users);
		$partialQuery->select($partialQuery->id, $partialQuery->name);
		$partialQuery->posts->select($partialQuery->posts->id, $partialQuery->posts->title)
			->where(x()->eq($partialQuery->posts->title, 'Match'));
		$user = $partialQuery->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $user);

		$owner = $session->getRecords()->getByKey($users->getKey(1));
		self::assertNotNull($owner);
		$state = $session->getRelations()->get($owner, 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $state);
		self::assertTrue($state->isPartiallyLoaded());

		// Stage a pending attach before refetching full relation
		$session->relation($user, 'posts')->attach($session->identify($posts, 12));

		// Re-fetch with unfiltered full relation load; returns a second DTO for the same owner record
		$fullQuery = $harness->database->query($users);
		$fullQuery->select($fullQuery->id, $fullQuery->name);
		$fullQuery->posts->select($fullQuery->posts->id, $fullQuery->posts->title);
		$fullUser = $fullQuery->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $fullUser);
		self::assertTrue($state->isFullyLoaded());
		self::assertCount(1, $state->getAdded());
		self::assertCount(2, $state->getBaselineItems());

		// Detaching previously-unloaded member (id=11) now succeeds because baseline was upgraded to Full
		$session->relation($user, 'posts')->detach($session->identify($posts, 11));
		$session->flush();

		self::assertSame(
			[['id' => 10], ['id' => 12]],
			$harness->connection->fetchAll('SELECT id FROM posts WHERE user_id = 1 ORDER BY id'),
		);
		self::assertNull($harness->fetchRow('SELECT user_id FROM posts WHERE id = 11')['user_id']);
	}

	public function testOptionBNestedDtoWritesCreateLinksGraphAndUpdateOnlyPatchesOrLinksNewChildren(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT, user_id INTEGER NULL)');

		[$users] = $this->hasManyRegistry(nullable: true, autoIncrement: true);
		$session = new Session($harness->commandExecutor);

		$query = $harness->database->query($users);
		$query->select($query->id, $query->name);
		$query->posts->select($query->posts->id, $query->posts->title, $query->posts->user_id);
		$graphSchema = $query->projection();

		// create() persists full nested graph
		$newUser = (object) [
			'id' => null,
			'name' => 'Ada',
			'posts' => [
				(object) ['id' => null, 'title' => 'First', 'user_id' => null],
				(object) ['id' => null, 'title' => 'Second', 'user_id' => null],
			],
		];
		$session->create($newUser, $graphSchema);
		$session->flush();

		self::assertCount(2, $harness->connection->fetchAll('SELECT id FROM posts WHERE user_id = 1'));

		// Fresh session: fetch graph, patch scalar of kept child, add a brand new child, omit existing child[1] from array
		$session2 = new Session($harness->commandExecutor);
		$fetchQuery = $harness->database->query($users);
		$fetchQuery->select($fetchQuery->id, $fetchQuery->name);
		$fetchQuery->posts->select($fetchQuery->posts->id, $fetchQuery->posts->title, $fetchQuery->posts->user_id);
		$fetched = $fetchQuery->to(stdClass::class)->writable($session2)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $fetched);
		self::assertCount(2, $fetched->posts);

		$fetched->posts[0]->title = 'First Edited';
		$brandNewChild = (object) ['id' => null, 'title' => 'Third New', 'user_id' => null];
		$fetched->posts = [$fetched->posts[0], $brandNewChild];

		$session2->update($fetched);
		$session2->flush();

		self::assertSame(
			[
				['id' => 1, 'title' => 'First Edited', 'user_id' => 1],
				['id' => 2, 'title' => 'Second', 'user_id' => 1],
				['id' => 3, 'title' => 'Third New', 'user_id' => 1],
			],
			$harness->connection->fetchAll('SELECT id, title, user_id FROM posts ORDER BY id'),
		);
	}

	public function testCoreLayersStayStrictlyAgnosticOfConcreteRelationTypes(): void
	{
		$forbidden = ['HasManyRelation', 'HasOneRelation', 'BelongsToRelation', 'M2MRelation'];
		$roots = [
			__DIR__ . '/../../src/ORM',
			__DIR__ . '/../../src/Database',
			__DIR__ . '/../../src/Schema',
		];

		$allowedPrefix = str_replace('\\', '/', realpath(__DIR__ . '/../../src/ORM/Relation/Persistence'));

		foreach ($roots as $root) {
			$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));
			foreach ($iterator as $file) {
				if (! $file->isFile() || $file->getExtension() !== 'php') {
					continue;
				}
				$path = str_replace('\\', '/', (string) $file->getRealPath());
				if (str_starts_with($path, $allowedPrefix . '/')) {
					continue;
				}

				$source = file_get_contents($path);
				self::assertIsString($source);
				foreach ($forbidden as $className) {
					self::assertStringNotContainsString(
						$className,
						$source,
						sprintf("Concrete relation class '%s' must not be referenced in '%s'.", $className, $path),
					);
				}
			}
		}

		// Also sanity check RelationLoadKnowledge enum cases remain referenced cleanly.
		self::assertSame('Full', RelationLoadKnowledge::Full->name);
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function m2mRegistry(): array
	{
		$registry = new Registry();
		$tags = $registry->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end();
		$registry->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();

		return [$users, $tags];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function hasManyRegistry(bool $nullable, bool $exclusive = false, bool $autoIncrement = false): array
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement($autoIncrement)->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->nullable($nullable)->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement($autoIncrement)->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('user_id')
			->nullable($nullable)
			->exclusive($exclusive);

		return [$users, $posts];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function hasOneRegistry(bool $nullable, bool $exclusive): array
	{
		$registry = new Registry();
		$profiles = $registry->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->nullable($nullable)->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasOne('profile', 'profiles')
			->innerKey('id')
			->outerKey('user_id')
			->nullable($nullable)
			->exclusive($exclusive);

		return [$users, $profiles];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function belongsToRegistry(bool $nullable): array
	{
		$registry = new Registry();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('author_id', 'int')->nullable($nullable)->end();
		$posts->belongsTo('author', 'users')->innerKey('author_id')->outerKey('id')->nullable($nullable);

		return [$posts, $users];
	}
}
