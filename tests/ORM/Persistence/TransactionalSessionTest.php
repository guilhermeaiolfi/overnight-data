<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Execution\PostCommitException;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\FinishHook;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Hook\FlushStatus;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class TransactionalSessionTest extends TestCase
{
	public function testAtomicStoreRejectsFlushBeforeHooksOrConsumingPendingWork(): void
	{
		[$database, $registry] = $this->postsDatabase();
		$session = new Session($database, $registry);
		$calls = 0;
		$session->on(FlushHook::Before, static function () use (&$calls): void {
			++$calls;
		});
		foreach ([false, true] as $pending) {
			if ($pending) {
				$session->create(['title' => 'Pending'], $registry->getCollection('posts'));
			}

			try {
				$session->recordStore->atomic(fn () => $session->flush());
				self::fail('Flush must not run inside an atomic store operation.');
			} catch (LogicException $error) {
				self::assertStringContainsString('Cannot flush', $error->getMessage());
			}
			self::assertSame(0, $calls);
		}
		self::assertTrue($session->flush());
		self::assertSame(1, $calls);
		self::assertSame(['title' => 'Pending'], $database->fetchOne('SELECT post_title AS title FROM app_posts'));
	}

	public function testAnEmptyFlushFinishesWithoutAnnouncingACommitOrReplayingTheLastBatch(): void
	{
		[$database, $registry] = $this->postsDatabase();
		$session = new Session($database, $registry);
		$events = [];
		$session->on(ReportHook::BeforeCommit, static function () use (&$events): void {
			$events[] = 'before commit';
		});
		$session->on(ReportHook::Committed, static function () use (&$events): void {
			$events[] = 'committed';
		});
		$session->on(FinishHook::Finished, static function (bool $committed, FlushStatus $status) use (&$events): void {
			$events[] = [$committed, $status->getError(), count($status->getOutcomes())];
		});

		self::assertTrue($session->flush());
		self::assertSame([[false, null, 0]], $events);

		$events = [];
		$session->create(['title' => 'Only once'], $registry->getCollection('posts'));
		self::assertTrue($session->flush());
		self::assertSame(['before commit', 'committed', [true, null, 1]], $events);

		$events = [];
		self::assertTrue($session->flush());
		self::assertSame([[false, null, 0]], $events);
		self::assertSame([['post_title' => 'Only once']], $database->fetchAll('SELECT post_title FROM app_posts'));
	}

	public function testVetoRollsBackWritableProjectionAndRetryCommitsItOnce(): void
	{
		[$database, $registry] = $this->postsDatabase();
		$posts = $registry->getCollection('posts');
		$session = new Session($database, $registry);
		$creation = $session->create(['title' => 'Draft'], $posts);

		self::assertFalse($creation->hasKey());
		self::assertTrue($session->flush());
		self::assertSame(1, $creation->getKey()->getValue());

		$query = $session->query($posts);
		$projection = $query->select($query->field('title')->as('headline'))
			->to(stdClass::class)->writable($session)->fetchOne(1);

		self::assertInstanceOf(stdClass::class, $projection);
		self::assertSame(['headline' => 'Draft'], get_object_vars($projection));
		$projection->headline = 'Edited';

		$cause = new RuntimeException('Commit vetoed');
		$attempts = 0;
		$session->on(ReportHook::BeforeCommit, static function (array $outcomes) use ($database, $cause, &$attempts): void {
			++$attempts;
			self::assertTrue($database->connection()->isInTransaction());
			self::assertCount(1, $outcomes);
			self::assertTrue($outcomes[0]->applied());
			self::assertSame(['post_title' => 'Edited'], $database->fetchOne('SELECT post_title FROM app_posts WHERE id = 1'));

			if ($attempts === 1) {
				throw $cause;
			}
		});

		try {
			$session->flush();
			self::fail('Expected the commit veto.');
		} catch (RuntimeException $failure) {
			self::assertSame($cause, $failure);
		}

		self::assertFalse($database->connection()->isInTransaction());
		self::assertSame(['post_title' => 'Draft'], $database->fetchOne('SELECT post_title FROM app_posts WHERE id = 1'));
		self::assertSame('Edited', $projection->headline);
		self::assertTrue($session->flush());
		self::assertSame(['post_title' => 'Edited'], $database->fetchOne('SELECT post_title FROM app_posts WHERE id = 1'));
		self::assertTrue($session->getLastReconciliation()->isComplete());

		$changes = $database->fetchOne('SELECT total_changes() AS writes');
		self::assertTrue($session->flush());
		self::assertSame(2, $attempts);
		self::assertSame($changes, $database->fetchOne('SELECT total_changes() AS writes'));
	}

	public function testEnrichmentPublishesTheFinalValueAndAdvancesTheProjectionBaseline(): void
	{
		[$database, $registry] = $this->postsDatabase();
		$posts = $registry->getCollection('posts');
		$database->sql("INSERT INTO app_posts (id, post_title) VALUES (1, 'Draft')");
		$session = new Session($database, $registry);
		$query = $session->query($posts);
		$projection = $query->select($query->field('title')->as('headline'))
			->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $projection);
		$projection->headline = 'Edited';
		$enrichments = 0;
		$session->on(CommandHook::Enrich, static function (Command $command) use (&$enrichments): void {
			++$enrichments;
			$command->values->set('title', 'Final');
		});

		self::assertTrue($session->flush());
		self::assertSame(['post_title' => 'Final'], $database->fetchOne('SELECT post_title FROM app_posts'));
		self::assertSame('Final', $projection->headline);
		self::assertTrue($session->getLastReconciliation()->isComplete());
		self::assertTrue($session->flush());
		self::assertSame(1, $enrichments);
	}

	public function testBulkCriteriaUsesLogicalFieldsOnPrefixedTables(): void
	{
		[$database, $registry] = $this->postsDatabase();
		$posts = $registry->getCollection('posts');
		$session = new Session($database, $registry);
		$session->create(['title' => 'Draft'], $posts);
		$session->create(['title' => 'Unchanged'], $posts);
		self::assertTrue($session->flush());

		$query = $session->query($posts);
		$projection = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $projection);
		self::assertSame('Draft', $projection->title);

		$filter = $session->query($posts);
		$filter->where($filter->field('title')->eq('Draft'));
		$session->bulk($filter)->update(['title' => 'Published']);

		self::assertTrue($session->flush());
		self::assertSame('Published', $projection->title);
		self::assertSame(
			[['post_title' => 'Published'], ['post_title' => 'Unchanged']],
			$database->fetchAll('SELECT post_title FROM app_posts ORDER BY id'),
		);
	}

	public function testTx007PostCommitHookFailureConsumesTheCreation(): void
	{
		[$database, $registry] = $this->postsDatabase();
		$session = new Session($database, $registry);
		$creation = $session->create(['title' => 'Draft'], $registry->getCollection('posts'));
		$cause = new RuntimeException('Report hook failed');
		$session->on(ReportHook::Committed, static fn () => throw $cause);

		try {
			$session->flush();
			self::fail('Expected the committed report hook to fail.');
		} catch (PostCommitException $failure) {
			self::assertSame($cause, $failure->getPrevious());
			self::assertTrue($failure->reconciled);
		}

		self::assertSame(1, $creation->getKey()->getValue());
		self::assertTrue($session->flush());
		self::assertSame([['post_title' => 'Draft']], $database->fetchAll('SELECT post_title FROM app_posts'));
	}

	public function testNativeRelationPlannersWriteAndLoadGeneratedEndpoints(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('author');
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('author', 'int')->column('author_id');
		$posts->field('title', 'string');
		$posts->belongsTo('writer', 'users')->innerKey('author')->outerKey('id');
		$posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('post')->outerKey('tag');
		$tags = $definitions->collection('tags')->primaryKey('id');
		$tags->field('id', 'int');
		$tags->field('label', 'string');
		$tags->manyToMany('posts', 'posts')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('tag')->outerKey('post');
		$pivot = $definitions->collection('post_tags')->primaryKey('post', 'tag');
		$pivot->field('post', 'int')->column('post_id');
		$pivot->field('tag', 'int')->column('tag_id');
		$registry = $definitions->build();

		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, author_id INTEGER NOT NULL REFERENCES users (id), title TEXT NOT NULL)');
		$database->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT NOT NULL)');
		$database->sql('CREATE TABLE post_tags (post_id INTEGER NOT NULL REFERENCES posts (id), tag_id INTEGER NOT NULL REFERENCES tags (id), PRIMARY KEY (post_id, tag_id))');
		$session = new Session($database, $registry);
		$user = $session->create(['name' => 'Ada'], $registry->getCollection('users'));
		$post = $session->create(['title' => 'Draft'], $registry->getCollection('posts'));
		$tag = $session->create(['label' => 'News'], $registry->getCollection('tags'));

		$session->relation($user, 'posts')->attach($post);
		$session->relation($post, 'tags')->attach($tag);
		$session->relation($tag, 'posts')->attach($post);
		self::assertTrue($session->flush());
		self::assertSame(['author_id' => $user->getKey()->getValue()], $database->fetchOne('SELECT author_id FROM posts'));
		self::assertSame(
			['post_id' => $post->getKey()->getValue(), 'tag_id' => $tag->getKey()->getValue()],
			$database->fetchOne('SELECT post_id, tag_id FROM post_tags'),
		);

		$collection = $registry->getCollection('posts');
		$tagRecords = $session->loadRelation($collection->getRelation('tags'), [$post->getKey()->getValue()]);
		self::assertCount(1, $tagRecords);
		self::assertSame($tag->getKey()->getValues(), $tagRecords[0]->getKey()->getValues());

		$otherUser = $session->create(['name' => 'Grace'], $registry->getCollection('users'));
		$session->relation($post, 'writer')->set($otherUser);
		self::assertTrue($session->flush());
		self::assertSame(['author_id' => $otherUser->getKey()->getValue()], $database->fetchOne('SELECT author_id FROM posts'));

		$otherTag = $session->create(['label' => 'Other'], $registry->getCollection('tags'));
		self::assertTrue($session->flush());
		$postId = $post->getKey()->getValue();
		$oldTagId = $tag->getKey()->getValue();
		$otherTagId = $otherTag->getKey()->getValue();
		$session->relation($post, 'tags')->detach($tag);
		$database->sql('UPDATE post_tags SET tag_id = ? WHERE post_id = ? AND tag_id = ?', [$otherTagId, $postId, $oldTagId]);

		self::assertTrue($session->flush());
		self::assertSame([['post_id' => $postId, 'tag_id' => $otherTagId]], $database->fetchAll('SELECT * FROM post_tags'));

		$session->relation($post, 'tags')->detach($otherTag);
		self::assertTrue($session->flush());
		self::assertSame([], $database->fetchAll('SELECT * FROM post_tags'));
	}

	/** @return array{Database, Registry} */
	private function postsDatabase(): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('title', 'string')->column('post_title');

		$database = Database::fromPdo(new PDO('sqlite::memory:'), 'app_');
		$database->sql('CREATE TABLE app_posts (id INTEGER PRIMARY KEY, post_title TEXT NOT NULL)');

		return [$database, $definitions->build()];
	}
}
