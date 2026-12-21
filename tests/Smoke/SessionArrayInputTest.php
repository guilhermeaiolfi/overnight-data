<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\Query\SelectQuery;
use PDOException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use WeakReference;

#[RequiresPhpExtension('pdo_sqlite')]
final class SessionArrayInputTest extends TestCase
{
	public function testMixedChildShapesAndGeneratedKeysWithoutKeepingTheBuilder(): void
	{
		[$db, $authors] = $this->fixture();
		$session = $db->database->session();
		$session->create([
			'name' => 'Ada',
			'posts' => [
				['title' => 'First'],
				['title' => 'Second', 'comments' => [['body' => 'Reply']]],
				['title' => 'Third'],
			],
		], $authors);
		$result = $session->flush();
		self::assertCount(5, $result->getExecutedWrites());
		self::assertSame(['name' => 'Ada', 'title' => 'Second', 'body' => 'Reply'], $db->fetchRow(
			'SELECT name, title, body FROM comments c JOIN posts p ON c.post_id = p.id JOIN authors a ON p.author_id = a.id',
		));
		self::assertSame(['n' => 3], $db->fetchRow('SELECT COUNT(*) AS n FROM posts WHERE author_id = 1'));
	}

	#[TestWith([false], 'arrays')]
	#[TestWith([true], 'DTOs')]
	public function testNewAuthorAndAttachedPostCanRetryAfterInsertRollback(bool $useDtos): void
	{
		[$db, $authors, $posts] = $this->fixture();
		// The trigger fails only when the post INSERT can already see its new author.
		$db->exec(<<<'SQL'
			CREATE TRIGGER reject_attached_post BEFORE INSERT ON posts
			WHEN EXISTS (SELECT 1 FROM authors WHERE id = NEW.author_id AND name = 'Tom')
			BEGIN
				SELECT RAISE(ABORT, 'Attached post insert rejected');
			END
			SQL);

		$session = $db->database->session();
		$authorInput = ['name' => 'Tom'];
		$postInput = ['title' => 'Novo'];
		if ($useDtos) {
			$authorQuery = new SelectQuery($authors);
			$postQuery = new SelectQuery($posts);
			$author = $session->create((object) $authorInput, $authorQuery->select($authorQuery->name)->projection());
			$post = $session->create((object) $postInput, $postQuery->select($postQuery->title)->projection());
		} else {
			$author = $session->create($authorInput, $authors);
			$post = $session->create($postInput, $posts);
		}
		$session->relation($author, 'posts')->attach($post);

		try {
			$session->flush();
			self::fail('Expected the attached post INSERT to fail.');
		} catch (PDOException $exception) {
			self::assertStringContainsString('Attached post insert rejected', $exception->getMessage());
		}

		self::assertFalse($db->connection->isInTransaction());
		self::assertNull($db->fetchRow('SELECT id FROM authors'));
		self::assertNull($db->fetchRow('SELECT id FROM posts'));
		foreach ([$author, $post] as $builder) {
			$representation = $builder->getRepresentation();
			$record = $session->getRepresentations()->get($representation)?->getSingleRecord();
			self::assertNotNull($record);
			self::assertTrue($record->isNew());
			self::assertFalse($record->hasKey());
			self::assertFalse($record->hasValue('id'));
			self::assertNull(get_object_vars($representation)['id'] ?? null);
		}
		$editor = $session->relation($author, 'posts');
		self::assertCount(1, $editor->diff()->getAdded());
		self::assertTrue($editor->detach($post)->diff()->isEmpty());
		$editor->attach($post);

		$db->exec('DROP TRIGGER reject_attached_post');
		// Occupy the rolled-back ID so a stale foreign key cannot pass the retry.
		$db->exec("INSERT INTO authors (id, name) VALUES (1, 'Ada')");
		$writes = $session->flush()->getExecutedWrites();
		self::assertCount(2, $writes);
		self::assertSame($authors, $writes[0]->collection);
		self::assertSame($posts, $writes[1]->collection);
		self::assertSame(RowEffectOperation::Insert, $writes[0]->operation);
		self::assertSame(RowEffectOperation::Insert, $writes[1]->operation);
		$authorId = $writes[0]->getKey()?->getValues()['id'] ?? null;
		$postId = $writes[1]->getKey()?->getValues()['id'] ?? null;
		self::assertIsInt($authorId);
		self::assertIsInt($postId);
		self::assertNotSame(1, $authorId);
		self::assertTrue($session->relation($author, 'posts')->attach($post)->diff()->isEmpty());
		self::assertSame([], $session->flush()->getExecutedWrites());
		self::assertSame([
			['id' => 1, 'name' => 'Ada'],
			['id' => $authorId, 'name' => 'Tom'],
		], $db->connection->fetchAll('SELECT id, name FROM authors ORDER BY id'));
		self::assertSame([['id' => $postId, 'author_id' => $authorId, 'title' => 'Novo']], $db->connection->fetchAll('SELECT id, author_id, title FROM posts'));
	}

	public function testInlineCreateAttachesToAnExistingOwnerWithoutKeepingTheBuilder(): void
	{
		[$db, $authors, $posts] = $this->fixture();
		$db->exec("INSERT INTO authors (id, name) VALUES (7, 'Ada')");
		$session = $db->database->session();
		$author = $session->identify($authors, 7);

		$session->relation($author, 'posts')->attach($session->create(['title' => 'Notes'], $posts));

		self::assertCount(1, $session->flush()->getExecutedWrites());
		self::assertSame(['author_id' => 7, 'title' => 'Notes'], $db->fetchRow('SELECT author_id, title FROM posts'));
		self::assertSame([], $session->flush()->getExecutedWrites());
	}

	public function testAdmittedBuilderCannotEditRelationsAfterItsRepresentationIsRebound(): void
	{
		[$db, $authors] = $this->fixture();
		$db->exec("INSERT INTO authors (id, name) VALUES (1, 'Ada')");
		$session = $db->database->session();
		$builder = $session->create(['name' => 'Tom'], $authors);
		$representation = $builder->getRepresentation();
		$session->flush();
		$session->remove($representation);
		$session->flush();

		unset($representation->id);
		$session->identify($authors, 1, $representation);
		self::assertTrue($session->relation($representation, 'posts')->diff()->isEmpty());
		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('current write intent in this session');
		$session->relation($builder, 'posts');
	}

	public function testArrayPatchPreservesOmissionsAndExplicitNullInSameFlushAsDto(): void
	{
		[$db, $authors] = $this->fixture();
		$db->exec("INSERT INTO authors VALUES (1, 'Ada', 'math')");
		$session = $db->database->session();
		$session->update(['bio' => null], $authors)->identity(['id' => 1]);
		$query = new SelectQuery($authors);
		$schema = $query->select($query->name)->projection();
		$dto = (object) ['name' => 'Grace'];
		$session->create($dto, $schema);
		$session->create(['name' => 'Emmy'], $schema);
		$session->sync();
		$session->flush();
		self::assertSame(['name' => 'Ada', 'bio' => null], $db->fetchRow('SELECT name, bio FROM authors WHERE id = 1'));
		self::assertSame(['n' => 2], $db->fetchRow("SELECT COUNT(*) AS n FROM authors WHERE name IN ('Grace', 'Emmy')"));
	}

	public function testFailedAdmissionRetainsPendingArrayForRetryAndReleasesItAfterAdmission(): void
	{
		[$db, $authors] = $this->fixture();
		$db->exec("INSERT INTO authors VALUES (1, 'Before', 'math')");
		$session = $db->database->session();
		$weak = WeakReference::create($session->create(['name' => 'Grace'], $authors)->getRepresentation());
		$bad = $session->update(['name' => 'After'], $authors);

		try {
			$session->sync();
			self::fail('An update needs an identity.');
		} catch (StateException) {
			self::assertNotNull($weak->get());
			self::assertCount(0, $session->getRecords()->getAll());
		}
		$bad->identity(['id' => 1]);
		$session->flush();
		self::assertNull($weak->get());
		self::assertSame(['n' => 2], $db->fetchRow("SELECT COUNT(*) AS n FROM authors WHERE name IN ('Grace', 'After')"));
	}

	public function testInvalidChildrenCannotLeavePartiallyStagedWrites(): void
	{
		[$db, $authors] = $this->fixture();
		$session = $db->database->session();

		try {
			$session->create(['posts' => [['title' => 'First'], ['typo' => 'bad']]], $authors);
			self::fail('Unknown field must fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('posts.1.typo', $error->getMessage());
		}
		self::assertCount(0, $session->flush()->getExecutedWrites());
	}

	public function testClearCancelsArrayInputsAndSubsequentWritesUseTheStagedValues(): void
	{
		[$db, $authors] = $this->fixture();
		$session = $db->database->session();
		$weak = WeakReference::create($session->create(['name' => 'Cancelled'], $authors)->getRepresentation());
		$session->clear();
		self::assertNull($weak->get());
		$input = ['name' => 'Original'];
		$session->create($input, $authors);
		$input['name'] = 'Edited';
		$result = $session->flush();
		self::assertCount(1, $result->getExecutedWrites());
		self::assertSame(['id' => 1], $result->getExecutedWrites()[0]->getKey()?->getValues());
		self::assertSame(['name' => 'Original'], $db->fetchRow('SELECT name FROM authors WHERE id = 1'));
	}

	/** @return array{SqliteMemoryHarness, CollectionInterface, CollectionInterface} */
	private function fixture(): array
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT, bio TEXT)');
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, author_id INTEGER, title TEXT)');
		$db->exec('CREATE TABLE comments (id INTEGER PRIMARY KEY, post_id INTEGER, body TEXT)');
		$defs = new Definitions();
		$defs->collection('authors')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()->field('bio', 'string')->nullable(true)->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('author_id');
		$defs->collection('posts')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()->field('author_id', 'int')->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id');
		$defs->collection('comments')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('body', 'string')->end()->field('post_id', 'int');
		$registry = $defs->build();
		$authors = $registry->getCollection('authors');
		self::assertInstanceOf(CollectionInterface::class, $authors);

		return [$db, $authors, $registry->getCollection('posts')];
	}
}
