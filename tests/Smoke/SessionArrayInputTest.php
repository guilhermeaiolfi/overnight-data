<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\Query\SelectQuery;
use ON\Database\Exception\QueryExecutionException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class SessionArrayInputTest extends TestCase
{
	public function testMixedChildShapesAndGeneratedKeysWithoutKeepingTheBuilder(): void
	{
		[$db, $authors] = $this->fixture();
		$session = $db->database->session();
		$confirmed = [];
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$confirmed): void {
			$confirmed[] = count($outcomes);
		});
		$session->create([
			'name' => 'Ada',
			'posts' => [
				['title' => 'First'],
				['title' => 'Second', 'comments' => [['body' => 'Reply']]],
				['title' => 'Third'],
			],
		], $authors);
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([], $confirmed);
		self::assertSame(['n' => 0], $db->fetchRow('SELECT COUNT(*) AS n FROM authors'));
		self::assertTrue($session->flush());
		self::assertTrue($session->flush());
		self::assertSame([5], $confirmed);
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
			$author = $session->create((object) $authorInput, $authorQuery->select($authorQuery->name)->getRepresentationSchema());
			$post = $session->create((object) $postInput, $postQuery->select($postQuery->title)->getRepresentationSchema());
		} else {
			$author = $session->create($authorInput, $authors);
			$post = $session->create($postInput, $posts);
		}
		$session->relation($author, 'posts')->attach($post);

		try {
			$session->flush();
			self::fail('Expected the attached post INSERT to fail.');
		} catch (QueryExecutionException $exception) {
			self::assertStringContainsString('Attached post insert rejected', $exception->getMessage());
		}

		self::assertFalse($db->pdo->inTransaction());
		self::assertNull($db->fetchRow('SELECT id FROM authors'));
		self::assertNull($db->fetchRow('SELECT id FROM posts'));
		foreach ([$author, $post] as $intent) {
			self::assertFalse($intent->hasKey());
			self::assertFalse($intent->getInternalRecord()->hasKey());
			self::assertFalse($intent->getInternalRecord()->has('id'));
			$dto = $intent->getTargetObject();
			self::assertNull($dto->id ?? null);
		}

		$db->exec('DROP TRIGGER reject_attached_post');
		// Occupy the rolled-back ID so a stale foreign key cannot pass the retry.
		$db->exec("INSERT INTO authors (id, name) VALUES (1, 'Ada')");
		$commits = [];
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$commits): void {
			$commits[] = $outcomes;
		});
		self::assertTrue($session->flush());
		self::assertTrue($session->flush());
		self::assertCount(1, $commits);
		$writes = $commits[0];
		self::assertCount(2, $writes);
		self::assertSame($authors, $writes[0]->command->getCollection());
		self::assertSame($posts, $writes[1]->command->getCollection());
		self::assertSame(ChangeOperation::Create, $writes[0]->command->kind);
		self::assertSame(ChangeOperation::Create, $writes[1]->command->kind);
		$authorId = $writes[0]->generatedKey?->getValue();
		$postId = $writes[1]->generatedKey?->getValue();
		self::assertIsInt($authorId);
		self::assertIsInt($postId);
		self::assertNotSame(1, $authorId);
		self::assertSame([
			['id' => 1, 'name' => 'Ada'],
			['id' => $authorId, 'name' => 'Tom'],
		], $db->sql->fetchAll('SELECT id, name FROM authors ORDER BY id'));
		self::assertSame([['id' => $postId, 'author_id' => $authorId, 'title' => 'Novo']], $db->sql->fetchAll('SELECT id, author_id, title FROM posts'));
	}

	public function testInlineCreateAttachesToAnExistingOwnerWithoutKeepingTheBuilder(): void
	{
		[$db, $authors, $posts] = $this->fixture();
		$db->exec("INSERT INTO authors (id, name) VALUES (7, 'Ada')");
		$session = $db->database->session();
		$author = $session->identify($authors, 7);

		$session->relation($author, 'posts')->attach($session->create(['title' => 'Notes'], $posts));

		$commits = [];
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$commits): void {
			$commits[] = count($outcomes);
		});
		self::assertTrue($session->flush());
		self::assertSame(['author_id' => 7, 'title' => 'Notes'], $db->fetchRow('SELECT author_id, title FROM posts'));
		self::assertTrue($session->flush());
		self::assertSame([1], $commits);
	}

	public function testCommittedIntentCannotEditRelationsAfterItsRecordIsDeleted(): void
	{
		[$db, $authors] = $this->fixture();
		$db->exec("INSERT INTO authors (id, name) VALUES (1, 'Ada')");
		$session = $db->database->session();
		$representation = (object) ['name' => 'Tom'];
		$intent = $session->create($representation, $authors);
		self::assertTrue($session->flush());
		$deletedId = $intent->getKey()->getValue();
		$session->delete($representation);
		self::assertTrue($session->flush());

		self::assertNull($db->fetchRow('SELECT id FROM authors WHERE id = ?', [$deletedId]));
		unset($representation->id);

		try {
			$session->adopt($representation, $session->defaultSchemaFor($authors), 1);
			self::fail('A deleted DTO must not be rebound to a different identity.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('conflicting identity', $error->getMessage());
		}
		$db->exec("INSERT INTO posts (id, title) VALUES (7, 'Unlinked')");

		try {
			$session->relation($intent, 'posts')->attach(7);
			$session->flush();
		} catch (InvalidArgumentException $error) {
			self::assertMatchesRegularExpression('/deleted|invalidat|no longer/i', $error->getMessage());
		}

		self::assertSame(['author_id' => null], $db->fetchRow('SELECT author_id FROM posts WHERE id = 7'));
	}

	public function testArrayPatchPreservesOmissionsAndExplicitNullInSameFlushAsDto(): void
	{
		[$db, $authors] = $this->fixture();
		$db->exec("INSERT INTO authors VALUES (1, 'Ada', 'math')");
		$session = $db->database->session();
		$session->update(['bio' => null], $authors)->identity(['id' => 1]);
		$query = new SelectQuery($authors);
		$schema = $query->select($query->name)->getRepresentationSchema();
		$dto = (object) ['name' => 'Grace'];
		$session->create($dto, $schema);
		$session->create(['name' => 'Emmy'], $schema);
		$session->flush();
		self::assertSame(['name' => 'Ada', 'bio' => null], $db->fetchRow('SELECT name, bio FROM authors WHERE id = 1'));
		self::assertSame(['n' => 2], $db->fetchRow("SELECT COUNT(*) AS n FROM authors WHERE name IN ('Grace', 'Emmy')"));
	}

	public function testFailedIdentityValidationRetainsPendingArrayWritesForRetry(): void
	{
		[$db, $authors] = $this->fixture();
		$db->exec("INSERT INTO authors VALUES (1, 'Before', 'math')");
		$session = $db->database->session();
		$session->create(['name' => 'Grace'], $authors);
		$patch = $session->update(['name' => 'After'], $authors);

		try {
			$session->flush();
			self::fail('An update needs an identity.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('identity', $error->getMessage());
		}
		self::assertSame([['name' => 'Before']], $db->sql->fetchAll('SELECT name FROM authors'));

		$patch->identity(1);
		self::assertTrue($session->flush());
		self::assertSame([['name' => 'After'], ['name' => 'Grace']], $db->sql->fetchAll('SELECT name FROM authors ORDER BY id'));
	}

	public function testInvalidChildrenCannotLeavePartiallyStagedWrites(): void
	{
		[$db, $authors] = $this->fixture();
		$session = $db->database->session();


		try {
			$session->create(['posts' => [['title' => 'First'], ['typo' => 'bad']]], $authors);
			$session->flush();
			self::fail('Unknown field must fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('typo', $error->getMessage());
		}
		self::assertNull($db->fetchRow('SELECT id FROM authors'));
		self::assertNull($db->fetchRow('SELECT id FROM posts'));
	}

	public function testCancellingArrayCreatePreservesIndependentStagedValues(): void
	{
		[$db, $authors] = $this->fixture();
		$session = $db->database->session();
		$cancelled = $session->create(['name' => 'Cancelled'], $authors);
		$session->delete($cancelled);

		$input = ['name' => 'Original'];
		$session->create($input, $authors);
		$input['name'] = 'Edited';

		self::assertTrue($session->flush());
		self::assertSame([['name' => 'Original']], $db->sql->fetchAll('SELECT name FROM authors'));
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
