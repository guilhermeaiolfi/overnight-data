<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use DateTimeImmutable;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ExpectedAffectedRows;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

#[RequiresPhpExtension('pdo_sqlite')]
final class BulkWriteConditionsTest extends TestCase
{
	public function testBulkUpdateAndDeleteRespectBooleanGroupsAndTypedConditions(): void
	{
		[$pdo, $posts] = $this->sqlitePostsHarness();
		$pdo->exec("INSERT INTO app_posts VALUES (1, 10, 'Draft', NULL, '2026-06-18 13:45:12', 'A')");
		$pdo->exec("INSERT INTO app_posts VALUES (2, 20, 'Locked', 'keep', '2026-06-18 13:45:12', 'B')");
		$pdo->exec("INSERT INTO app_posts VALUES (3, 10, 'Future', NULL, '2026-06-19 13:45:12', 'C')");
		$database = Database::fromPdo($pdo);
		$session = new Session($database);

		$update = $session->query($posts);
		$update->where(
			x()->or(
				$update->field('user_id')->eq(10),
				x()->and(
					x()->not(x()->isNull($update->field('tag'))),
					x()->in($update->field('id'), [2, 3]),
				),
			),
			x()->isNull($update->field('tag')),
			$update->field('published_at')->lte(new DateTimeImmutable('2026-06-18 13:45:12')),
		);
		$session->bulk($update)->update(['title' => 'Published']);

		self::assertTrue($session->flush());
		self::assertSame(
			[['title' => 'Published'], ['title' => 'Locked'], ['title' => 'Future']],
			$database->fetchAll('SELECT title FROM app_posts ORDER BY id'),
		);

		$delete = $session->query($posts);
		$delete->where($delete->field('user_id')->eq(20), x()->in($delete->field('tag'), ['keep', 'archive']));
		$session->bulk($delete)->delete();

		self::assertTrue($session->flush());
		self::assertSame([['id' => 1], ['id' => 3]], $database->fetchAll('SELECT id FROM app_posts ORDER BY id'));
	}

	public function testBulkDeleteUsesCorrelatedExistsOverDerivedRowsFromTheSameTable(): void
	{
		[$pdo, $posts] = $this->sqlitePostsHarness();
		$pdo->exec("INSERT INTO app_posts (id, title, author_code) VALUES (1, 'Parent', 'root'), (2, 'Child', 'root'), (3, 'Other', 'other')");
		$database = Database::fromPdo($pdo);
		$session = new Session($database);
		$parent = new SelectQuery($posts);
		$parent->select($parent->field('author_code'))->where($parent->field('id')->eq(1))->limit(1);
		$matchingParent = new SelectQuery($parent->as('parent'));
		$children = $session->query($posts);
		$matchingParent->select(x()->literal(1))->where($matchingParent->field('author_code')->eq($children->field('author_code')));
		$children->where(x()->not($children->field('id')->eq(1)), x()->exists($matchingParent));

		$session->bulk($children)->delete();

		self::assertTrue($session->flush());
		self::assertSame([['id' => 1], ['id' => 3]], $database->fetchAll('SELECT id FROM app_posts ORDER BY id'));
	}

	public function testFailedRowExpectationRollsBackEarlierWrites(): void
	{
		[$pdo, $posts] = $this->sqlitePostsHarness();
		$database = Database::fromPdo($pdo);
		$session = new Session($database);
		$session->create(['id' => 1, 'user_id' => 10, 'title' => 'Draft'], $posts);
		$filter = $session->query($posts);
		$filter->where($filter->field('id')->eq(2));
		$session->bulk($filter)->delete();
		$strict = true;
		$session->on(CommandHook::Enrich, static function (Command $command) use (&$strict): void {
			if ($command->record() === null) {
				$command->expect($strict ? ExpectedAffectedRows::exactly(1) : ExpectedAffectedRows::zeroOrOne());
			}
		});
		$reports = [];
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$reports): void {
			$reports[] = array_map(static fn ($outcome) => $outcome->applied(), $outcomes);
		});

		try {
			$session->flush();
			self::fail('Expected the unmatched delete to fail.');
		} catch (UnexpectedValueException $failure) {
			self::assertStringContainsString('exactly', $failure->getMessage());
		}

		self::assertSame([], $database->fetchAll('SELECT id FROM app_posts'));
		self::assertSame([], $reports);

		$strict = false;
		self::assertTrue($session->flush());
		self::assertSame([['id' => 1]], $database->fetchAll('SELECT id FROM app_posts'));
		self::assertTrue($session->flush());
		self::assertSame([[true, false]], $reports);
	}

	/** @return array{PDO, CollectionInterface} */
	private function sqlitePostsHarness(): array
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE app_posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT, tag TEXT, published_at TEXT, author_code TEXT)');

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->table('app_posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('title', 'string')->end()
			->field('tag', 'string')->end()
			->field('published_at', 'datetime')->end()
			->field('author_code', 'string')->end();
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');

		return [$pdo, $posts];
	}
}
