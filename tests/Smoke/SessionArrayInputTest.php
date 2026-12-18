<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Exception\StateException;
use ON\Data\Query\SelectQuery;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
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

	/** @return array{SqliteMemoryHarness, CollectionInterface} */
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
		$authors = $defs->build()->getCollection('authors');
		self::assertInstanceOf(CollectionInterface::class, $authors);

		return [$db, $authors];
	}
}
