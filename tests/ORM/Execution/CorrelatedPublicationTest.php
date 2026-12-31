<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RelationCoverage;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class CorrelatedPublicationTest extends TestCase
{
	/** @return iterable<string, array{bool, bool}> */
	public static function moves(): iterable
	{
		yield 'DTO update before exclusive replace' => [true, false];
		yield 'DTO update before nullable replace' => [false, false];
		yield 'bulk update before exclusive replace' => [true, true];
		yield 'bulk update before nullable replace' => [false, true];
	}

	/** @return iterable<string, array{bool, bool, bool}> */
	public static function replaceOrders(): iterable
	{
		foreach (self::moves() as $label => [$exclusive, $bulk]) {
			yield $label => [$exclusive, $bulk, false];
			yield str_replace('before', 'after', $label) => [$exclusive, $bulk, true];
		}
	}

	public function testLaterBulkMoveInvalidatesTheEmptySliceEvenWhenTheIncomingRowWasNeverLoaded(): void
	{
		[$database, $registry, $session] = $this->fixture(false);
		$authors = $registry->getCollection('authors');
		$posts = $registry->getCollection('posts');
		$owner = $session->load($authors, ['id' => 2]);
		$relation = $authors->getRelation('posts');
		$session->loadRelation($relation, [2]);
		$slice = $session->recordStore->query($posts)->where('author', 2);
		self::assertSame(RelationCoverage::Full, $slice->getCoverage());

		$session->relation($owner, 'posts')->replace([]);
		$bulk = $session->bulk($posts);
		$bulk->where($bulk->field('id')->eq(10))->update(['author' => 2]);
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame(RelationCoverage::Full, $slice->getCoverage());
		self::assertTrue($slice->isEmpty());

		self::assertTrue($session->flush());
		self::assertSame(['id' => 10], $database->fetchOne('SELECT id FROM posts WHERE author_id = 2'));
		self::assertNotSame(RelationCoverage::Full, $slice->getCoverage());
		self::assertSame([10], array_map(static fn (Record $row) => $row->get('id'), $session->loadRelation($relation, [2])));
		self::assertSame(RelationCoverage::Full, $slice->getCoverage());
	}

	#[DataProvider('replaceOrders')]
	public function testReplaceAndExplicitUpdateFollowSubmissionOrder(bool $exclusive, bool $bulkMove, bool $replaceFirst): void
	{
		[$database, $registry, $session] = $this->fixture($exclusive);
		$database->sql('UPDATE posts SET author_id = 2 WHERE id = 11');
		$database->sql('INSERT INTO posts (id, author_id) VALUES (12, 2), (13, 1)');
		$posts = $registry->getCollection('posts');
		$owner = $session->identify($registry->getCollection('authors'), 2);
		$projection = $session->query($posts)->to(stdClass::class)->writable($session)->fetchOne(13);
		self::assertInstanceOf(stdClass::class, $projection);
		$child = $session->identify($posts, 13)->getInternalRecord();
		$kept = [
			$session->identify($posts, 11)->getInternalRecord(),
			$session->identify($posts, 12)->getInternalRecord(),
		];
		$relation = $session->relation($owner, 'posts');

		if ($replaceFirst) {
			$relation->replace([11, 12]);
		}
		if ($bulkMove) {
			$bulk = $session->bulk($posts);
			$bulk->where($bulk->field('id')->eq(13))->update(['author' => 2]);
		} else {
			$projection->author = 2;
			$session->update($projection);
		}
		if (! $replaceFirst) {
			$relation->replace([11, 12]);
		}

		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame(['author_id' => 1], $database->fetchOne('SELECT author_id FROM posts WHERE id = 13'));
		self::assertFalse($session->recordStore->isDeleted($child));
		self::assertSame(1, $child->getFields()['author']);
		self::assertSame([$child], $session->recordStore->query(new RecordSlice($posts, ['id', 'author'], [13, 1]))->getAll());
		self::assertSame($bulkMove ? 1 : 2, $projection->author);

		self::assertTrue($session->flush());
		$expectedIds = $replaceFirst ? [11, 12, 13] : [11, 12];
		self::assertSame($expectedIds, array_column($database->fetchAll('SELECT id FROM posts WHERE author_id = 2 ORDER BY id'), 'id'));
		$members = $session->recordStore->query(new RecordSlice($posts, ['author'], [2]))->getAll();
		self::assertCount(count($expectedIds), $members);
		foreach ($replaceFirst ? [...$kept, $child] : $kept as $member) {
			self::assertTrue($member->isIn($members));
		}
		if (! $replaceFirst && $exclusive) {
			self::assertNull($database->fetchOne('SELECT id FROM posts WHERE id = 13'));
			self::assertTrue($session->recordStore->isDeleted($child));
			self::assertNull($session->recordStore->query(new RecordSlice($posts, ['id'], [13]))->getOne());
		} else {
			$expectedAuthor = $replaceFirst ? 2 : null;
			self::assertSame(['author_id' => $expectedAuthor], $database->fetchOne('SELECT author_id FROM posts WHERE id = 13'));
			self::assertSame($child->getIdentity(), $session->recordStore->query(new RecordSlice($posts, ['id'], [13]))->getOne()->getIdentity());
			self::assertSame($expectedAuthor, $session->recordStore->getCurrent($child)->getFields()['author']);
			self::assertSame($expectedAuthor, $projection->author);
		}
	}

	public function testTwoPatchesOfTheSameChildAreKeptOnOppositeSidesOfReplace(): void
	{
		[$database, $registry, $session] = $this->fixture(exclusive: false);
		$posts = $registry->getCollection('posts');
		$owner = $session->identify($registry->getCollection('authors'), 2);
		$database->sql('CREATE TABLE moves (author_id INTEGER)');
		$database->sql('CREATE TRIGGER log_move AFTER UPDATE ON posts WHEN OLD.id = 10 '
			. 'BEGIN INSERT INTO moves (author_id) VALUES (NEW.author_id); END');

		$session->update(['id' => 10, 'author' => 2], $posts);
		$session->relation($owner, 'posts')->replace([]);
		$session->update(['id' => 10, 'author' => 2], $posts);
		$session->on(PlanHook::Plan, static function (ChangeSet $change, Planning $plan) use ($posts): void {
			$record = $change->getRecord();
			if ($record !== null && $record->collection === $posts) {
				self::assertSame($change, $plan->primaryCommandFor($record)?->source);
			}
		});

		self::assertTrue($session->flush());
		self::assertSame([2, null, 2], array_column($database->fetchAll('SELECT author_id FROM moves ORDER BY rowid'), 'author_id'));
		self::assertSame(['author_id' => 2], $database->fetchOne('SELECT author_id FROM posts WHERE id = 10'));
	}

	public function testPatchesOnAnUnrelatedCollectionStillCoalesceAcrossReplace(): void
	{
		[$database, $registry, $session] = $this->fixture(exclusive: false);
		$owner = $session->identify($registry->getCollection('authors'), 2);
		$topics = $registry->getCollection('topics');
		$database->sql('CREATE TABLE topic_edits (name TEXT)');
		$database->sql('CREATE TRIGGER log_edit AFTER UPDATE ON topics '
			. 'BEGIN INSERT INTO topic_edits (name) VALUES (NEW.name); END');

		$session->update(['id' => 42, 'name' => 'first'], $topics);
		$session->relation($owner, 'posts')->replace([]);
		$session->update(['id' => 42, 'name' => 'second'], $topics);

		self::assertTrue($session->flush());
		self::assertSame([['name' => 'second']], $database->fetchAll('SELECT name FROM topic_edits'));
	}

	public function testAnUnsubmittedPropertyChangeIsStillObservedAtFlush(): void
	{
		[$database, $registry, $session] = $this->fixture(exclusive: false);
		$owner = $session->identify($registry->getCollection('authors'), 2);
		$projection = $session->query($registry->getCollection('posts'))->to(stdClass::class)->writable($session)->fetchOne(10);
		self::assertInstanceOf(stdClass::class, $projection);

		$session->relation($owner, 'posts')->replace([]);
		$projection->author = 2;

		self::assertTrue($session->flush());
		self::assertSame(['author_id' => null], $database->fetchOne('SELECT author_id FROM posts WHERE id = 10'));
		self::assertNull($projection->author);
	}

	public function testRepeatedReplacementsCanRelinkAChildWithAGeneratedKey(): void
	{
		[$database, $registry, $session] = $this->fixture(exclusive: false);
		$owner = $session->identify($registry->getCollection('authors'), 2);
		$child = $session->create([], $registry->getCollection('posts'));
		$relation = $session->relation($owner, 'posts');
		$relation->replace([$child]);
		$relation->replace([]);
		$relation->replace([$child]);

		self::assertFalse($session->flush(forceRollback: true));
		self::assertFalse($child->hasKey());
		self::assertSame([], $database->fetchAll('SELECT id FROM posts WHERE author_id = 2'));
		self::assertTrue($session->flush());
		self::assertSame([['id' => $child->getKey()->getValues()['id']]], $database->fetchAll('SELECT id FROM posts WHERE author_id = 2'));
		self::assertSame(2, $child->getInternalRecord()->getFields()['author']);
	}

	public function testADependentCommandCannotPullTheLaterUpdateAheadOfReplace(): void
	{
		[$database, $registry, $session] = $this->fixture(exclusive: true);
		$posts = $registry->getCollection('posts');
		$owner = $session->identify($registry->getCollection('authors'), 2);
		$topic = $session->update(['id' => 42, 'name' => 'after'], $registry->getCollection('topics'))->getInternalRecord();
		$session->relation($owner, 'posts')->replace([]);
		$post = $session->update(['id' => 10, 'author' => 2], $posts)->getInternalRecord();
		$session->on(PlanHook::Plan, static function (ChangeSet $change, Planning $plan) use ($post, $topic): void {
			if ($change->getRecord() === $post) {
				$after = $plan->primaryCommandFor($topic);
				$before = $plan->primaryCommandFor($post);
				self::assertNotNull($after);
				self::assertNotNull($before);
				$after->after($before);
			}
		});
		$executed = [];
		$session->on(ExecutionHook::After, static function (Outcome $outcome) use (&$executed): void {
			$executed[] = [$outcome->command->getCollection()->getName(), $outcome->command->kind];
		});

		self::assertTrue($session->flush());
		self::assertSame([
			['posts', ChangeOperation::Delete],
			['posts', ChangeOperation::Update],
			['topics', ChangeOperation::Update],
		], $executed);
		self::assertSame(['author_id' => 2], $database->fetchOne('SELECT author_id FROM posts WHERE id = 10'));
	}

	/** @return iterable<string, array{?bool, bool}> */
	public static function bulkOrders(): iterable
	{
		yield 'bulk then patch' => [null, true];
		yield 'patch then bulk' => [null, false];
		yield 'replace then bulk then patch' => [true, true];
		yield 'replace then patch then bulk' => [true, false];
		yield 'bulk then patch then replace' => [false, true];
		yield 'patch then bulk then replace' => [false, false];
	}

	#[DataProvider('bulkOrders')]
	public function testOrderOfBulkAndPatchOnTheSameChild(?bool $replaceFirst, bool $bulkFirst): void
	{
		[$database, $registry, $session] = $this->fixture(exclusive: false);
		$posts = $registry->getCollection('posts');
		$owner = $session->identify($registry->getCollection('authors'), 2);
		$relation = $session->relation($owner, 'posts');
		$bulk = $session->bulk($posts);
		$bulk->where($bulk->field('id')->eq(10));
		$patchAuthor = $replaceFirst === false ? 1 : 2;
		$bulkAuthor = 3 - $patchAuthor;

		if ($replaceFirst === true) {
			$relation->replace([]);
		}
		if ($bulkFirst) {
			$bulk->update(['author' => $bulkAuthor]);
		}
		$session->update(['id' => 10, 'author' => $patchAuthor], $posts);
		if (! $bulkFirst) {
			$bulk->update(['author' => $bulkAuthor]);
		}
		if ($replaceFirst === false) {
			$relation->replace([]);
		}

		self::assertTrue($session->flush());
		$expected = $replaceFirst === false && ! $bulkFirst ? null : ($bulkFirst ? $patchAuthor : $bulkAuthor);
		self::assertSame(['author_id' => $expected], $database->fetchOne('SELECT author_id FROM posts WHERE id = 10'));
	}

	#[DataProvider('moves')]
	public function testReplacePublishesARecordMovedIntoItsSliceInTheSameFlush(bool $exclusive, bool $bulkMove): void
	{
		[$database, $registry, $session] = $this->fixture($exclusive);
		$posts = $registry->getCollection('posts');
		$author2 = $session->identify($registry->getCollection('authors'), 2);
		$post = $session->identify($posts, 10)->getInternalRecord();
		$otherPost = $session->identify($posts, 11)->getInternalRecord();

		$query = $session->query($posts);
		$projection = $query->to(stdClass::class)->writable($session)->fetchOne(10);
		self::assertInstanceOf(stdClass::class, $projection);
		self::assertSame(1, $projection->author);
		$post = $session->recordStore->getCurrent($post);
		self::assertSame([$post], $session->recordStore->query(new RecordSlice($posts, ['author'], [1]))->getAll());
		self::assertSame([], $session->recordStore->query(new RecordSlice($posts, ['author'], [2]))->getAll());

		if ($bulkMove) {
			$bulk = $session->bulk($posts);
			$bulk->where($bulk->field('id')->eq(10))->update(['author' => 2]);
		} else {
			$projection->author = 2;
			$session->update($projection);
		}
		$session->relation($author2, 'posts')->replace([]);

		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame(['id' => 10, 'author_id' => 1], $database->fetchOne('SELECT * FROM posts WHERE id = 10'));
		self::assertFalse($session->recordStore->isDeleted($post));
		self::assertSame(1, $post->getFields()['author']);
		self::assertSame([$post], $session->recordStore->query(new RecordSlice($posts, ['author'], [1]))->getAll());
		self::assertSame([], $session->recordStore->query(new RecordSlice($posts, ['author'], [2]))->getAll());

		self::assertTrue($session->flush());
		$expectedRows = [['id' => 11, 'author_id' => 1]];
		if (! $exclusive) {
			array_unshift($expectedRows, ['id' => 10, 'author_id' => null]);
		}
		self::assertSame($expectedRows, $database->fetchAll('SELECT * FROM posts ORDER BY id'));
		$post = $session->recordStore->getCurrent($post);
		self::assertSame($exclusive, $session->recordStore->isDeleted($post));
		self::assertSame($exclusive ? null : $post, $session->recordStore->query(new RecordSlice($posts, ['id'], [10]))->getOne());
		if (! $exclusive) {
			self::assertNull($post->getFields()['author']);
			self::assertNull($projection->author);
		}
		self::assertSame($otherPost, $session->recordStore->query(new RecordSlice($posts, ['id'], [11]))->getOne());
		self::assertFalse($session->recordStore->isDeleted($otherPost));
		self::assertSame([], $session->recordStore->query(new RecordSlice($posts, ['author'], [2]))->getAll());
	}

	public function testBulkUpdateOnlyPublishesToTheNewRecordAfterDeletingAndReusingAKey(): void
	{
		[$database, $registry, $session] = $this->fixture(exclusive: false);
		$posts = $registry->getCollection('posts');
		$ref = $session->identify($posts, 10);
		$deleted = $ref->getInternalRecord();
		$query = $session->query($posts);
		$original = $query->to(stdClass::class)->writable($session)->fetchOne(10);
		$replacement = new Record($posts);

		$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($posts, $replacement): void {
			if ($outcome->command->kind === ChangeOperation::Delete) {
				$after->schedule(ChangeSet::create($replacement, causedBy: $outcome)->set(['id' => 10, 'author' => 1]));
				$update = ChangeSet::update($posts, causedBy: $outcome);
				$after->schedule($update->where($update->field('id')->eq(10))->set('author', 2));
			}
		});
		$session->delete($ref);

		self::assertTrue($session->flush());
		self::assertSame(['id' => 10, 'author_id' => 2], $database->fetchOne('SELECT * FROM posts WHERE id = 10'));
		self::assertFalse($replacement->hasKey());
		$published = $session->recordStore->find($posts->getKey(10));
		self::assertSame(2, $published->getFields()['author']);
		self::assertTrue($session->recordStore->isDeleted($deleted));
		self::assertTrue($session->recordStore->isDeleted($session->representations->getRecord($original)));
		self::assertSame(1, $original->author);
		self::assertFalse($session->recordStore->isDeleted($published));
	}

	/** @return array{Database, Registry, Session} */
	private function fixture(bool $exclusive): array
	{
		$definitions = new Definitions();
		$authors = $definitions->collection('authors')->primaryKey('id');
		$authors->field('id', 'int');
		$authors->hasMany('posts', 'posts')->innerKey('id')->outerKey('author')->exclusive($exclusive)->nullable(! $exclusive);
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('author', 'int')->column('author_id');
		$topics = $definitions->collection('topics')->primaryKey('id');
		$topics->field('id', 'int');
		$topics->field('name', 'string');
		$registry = $definitions->build();

		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE authors (id INTEGER PRIMARY KEY)');
		$authorConstraint = $exclusive ? ' NOT NULL' : '';
		$database->sql("CREATE TABLE posts (id INTEGER PRIMARY KEY, author_id INTEGER{$authorConstraint} REFERENCES authors (id))");
		$database->sql('INSERT INTO authors (id) VALUES (1), (2)');
		$database->sql('INSERT INTO posts (id, author_id) VALUES (10, 1), (11, 1)');
		$database->sql('CREATE TABLE topics (id INTEGER PRIMARY KEY, name TEXT)');
		$database->sql("INSERT INTO topics (id, name) VALUES (42, 'initial')");

		return [$database, $registry, new Session($database, $registry)];
	}
}
