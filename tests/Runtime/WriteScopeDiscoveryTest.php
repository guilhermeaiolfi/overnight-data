<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use ON\Data\Behavior\Behavior;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\SimpleServiceResolver;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

/**
 * Regression tests for Audit Finding (3):
 * - Centralized nested + junction/membership collection discovery for write scopes
 * - Write-time scopes apply to nested targets and M2M junction collections
 * - FlushHooks applies root scopes to root effects and nested scopes to nested self-relation effects
 */
#[RequiresPhpExtension('pdo_sqlite')]
final class WriteScopeDiscoveryTest extends TestCase
{
	public function testTouchedCollectionsDiscoversNestedTargetsAndJunctionMembershipWithOriginalIdentities(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id')->end()
			->relation('tags', M2MRelation::class)->collection('tags')
				->innerKey('id')->outerKey('id')
				->through('post_tags')->innerKey('post_id')->outerKey('tag_id')->end()->end();
		$definitions->collection('comments')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('post_id', 'int')->end()
			->field('body', 'string')->end()
			->relation('tags', M2MRelation::class)->collection('tags')
				->innerKey('id')->outerKey('id')
				->through('comment_tags')->innerKey('comment_id')->outerKey('tag_id')->end()->end();
		$definitions->collection('tags')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$definitions->collection('post_tags')->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$definitions->collection('comment_tags')->primaryKey('comment_id', 'tag_id')
			->field('comment_id', 'int')->end()
			->field('tag_id', 'int')->end();

		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$comments = $registry->getCollection('comments');
		$tags = $registry->getCollection('tags');
		$postTags = $registry->getCollection('post_tags');
		$commentTags = $registry->getCollection('comment_tags');
		self::assertInstanceOf(CollectionInterface::class, $posts);
		self::assertInstanceOf(CollectionInterface::class, $comments);
		self::assertInstanceOf(CollectionInterface::class, $tags);
		self::assertInstanceOf(CollectionInterface::class, $postTags);
		self::assertInstanceOf(CollectionInterface::class, $commentTags);

		$session = SqliteMemoryHarness::create()->database->session();
		$session->create(['title' => 'Hello', 'tags' => [['name' => 'News']], 'comments' => [['body' => 'Reply', 'tags' => [['name' => 'Hot']]]]], $posts);
		$session->sync();
		$touched = [];
		foreach ($session->getRelations()->getChanged() as $state) {
			$owner = $state->getOwner()->getCollection();
			$relation = $owner->getRelation($state->getRelationName());
			$touched[] = $owner;
			$touched[] = $relation->getCollection();
			if ($relation instanceof M2MRelation) {
				array_push($touched, ...$relation->getMembershipCollections());
			}
		}
		foreach ([$posts, $tags, $postTags, $comments, $commentTags] as $collection) {
			self::assertContains($collection, $touched);
		}
	}

	public function testWriteScopePlanningCoversNestedTargetsAndJunctionMembershipInRealSqliteFlush(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1)');
		$db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1)');
		$db->exec('CREATE TABLE post_tags (post_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, active INTEGER NOT NULL DEFAULT 1, PRIMARY KEY (post_id, tag_id))');

		$scopedCollectionsObserved = new ScopedCollectionsRecorder();
		$services = new SimpleServiceResolver();
		$services->instance(ScopedCollectionsRecorder::class, $scopedCollectionsObserved);
		$services->instance(WriteScopedBehavior::class, new WriteScopedBehavior($scopedCollectionsObserved));

		$definitions = new Definitions();
		$definitions->use(WriteScopedBehavior::class, only: ['posts', 'tags', 'post_tags']);
		$definitions->collection('posts')->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('active', 'int')->default(1)->end()
			->relation('tags', M2MRelation::class)->collection('tags')
				->innerKey('id')->outerKey('id')
				->through('post_tags')->innerKey('post_id')->outerKey('tag_id')->end()->end();
		$definitions->collection('tags')->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->field('active', 'int')->default(1)->end();
		$definitions->collection('post_tags')->policy(AllowAllPolicy::class)
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->field('active', 'int')->default(1)->end();

		$registry = $definitions->build($services);
		$session = $db->database->withServices($services)->forUser(null)->session();
		$session->create(['title' => 'Tagged', 'tags' => [['name' => 'PHP']]], $registry->getCollection('posts'));
		$session->flush();

		self::assertContains('posts', $scopedCollectionsObserved->scopedCollections);
		self::assertContains('tags', $scopedCollectionsObserved->scopedCollections);
		self::assertContains('post_tags', $scopedCollectionsObserved->scopedCollections);

		// Now verify that detaching an inactive junction row through Session::flush()
		// enforces post_tags' planned scope (WHERE active = 1), leaving inactive junction row untouched!
		$db->exec('INSERT INTO tags (id, name, active) VALUES (2, \'ArchivedLink\', 1)');
		$db->exec('INSERT INTO post_tags (post_id, tag_id, active) VALUES (1, 2, 0)');

		$posts = $registry->getCollection('posts');
		$tags = $registry->getCollection('tags');
		$postTags = $registry->getCollection('post_tags');
		self::assertInstanceOf(CollectionInterface::class, $posts);
		self::assertInstanceOf(CollectionInterface::class, $tags);
		self::assertInstanceOf(CollectionInterface::class, $postTags);

		$session = $db->database->withServices($services)->forUser(null)->session();
		$postRep = $session->identify($posts, 1);
		$tagRep = $session->identify($tags, 2);
		$session->relation($postRep, 'tags')->detach($tagRep);

		$result = $session->flush();
		// ExpectedAffectedRows::zeroOrOne() accepts 0 when the scope WHERE active = 1 prevented deleting the inactive link!
		self::assertCount(1, $result->getExecutedWrites());
		self::assertSame(0, $result->getExecutedWrites()[0]->getAffectedRows());

		$pdo = $db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);
		self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM post_tags WHERE post_id = 1 AND tag_id = 2 AND active = 0')->fetchColumn());

		$session->create(['title' => 'Second', 'tags' => [['name' => 'A']]], $posts);
		$session->create(['title' => 'Third', 'tags' => [['name' => 'B']]], $posts);
		$session->flush();
		self::assertSame(['Tagged', 'Second', 'Third'], $scopedCollectionsObserved->junctionOwners);
	}

	public function testCompanionDeleteAddedByBeforeFlushCannotBypassItsScope(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT)');
		$db->exec('CREATE TABLE attachments (id INTEGER PRIMARY KEY, active INTEGER)');
		$db->exec('INSERT INTO attachments VALUES (1, 0)');
		$cleanup = new class () extends Behavior {
			public function beforeFlush(Session $session, OperationContext $context, array $registrations): void
			{
				$attachments = $context->collection->getRegistry()->getCollection('attachments');
				$session->remove($session->identify($attachments, 1));
			}
		};
		$definitions = new Definitions();
		$definitions->collection('posts')->policy(AllowAllPolicy::class)->use($cleanup::class)
			->primaryKey('id')->field('id', 'int')->autoIncrement(true)->end()->field('title', 'string');
		$definitions->collection('attachments')->use(WriteScopedBehavior::class)
			->primaryKey('id')->field('id', 'int')->end()->field('active', 'int');
		$services = new SimpleServiceResolver([WriteScopedBehavior::class => new WriteScopedBehavior(new ScopedCollectionsRecorder())]);
		$registry = $definitions->build($services);

		try {
			$session = $db->database->withServices($services)->session();
			$session->create(['title' => 'New'], $registry->getCollection('posts'));
			$session->flush();
			self::fail('The inactive attachment must be protected even with policy checks disabled.');
		} catch (UnexpectedAffectedRowsException $error) {
			self::assertStringContainsString('attachments', $error->getMessage());
		}
		$pdo = $db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);
		self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM attachments')->fetchColumn());
		self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());
	}

	public function testTwoIndependentUpdatesEachApplyRootScopes(): void
	{
		$db = SqliteMemoryHarness::create();
		$db->exec("CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, status TEXT NOT NULL)");
		$db->exec("INSERT INTO items (id, title, status) VALUES (1, 'RootDraft', 'draft'), (2, 'ChildDraft', 'draft'), (3, 'ChildPub', 'published')");

		$services = new SimpleServiceResolver();
		$definitions = new Definitions();
		$definitions->collection('items')
			->policy(AllowAllPolicy::class)
			->use(RootDraftNestedPublishedBehavior::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->field('status', 'string')->end();

		$registry = $definitions->build($services);
		$items = $registry->getCollection('items');
		self::assertInstanceOf(CollectionInterface::class, $items);

		$session = $db->database->withServices($services)->forUser(null)->session();
		$rootObj = (object) ['title' => 'RootUpdated'];
		$childObj = (object) ['title' => 'ChildUpdated'];
		$schema = new RepresentationSchema($items);
		$schema->addField(new RepresentationFieldSchema('id', $items, 'id'));
		$schema->addField(new RepresentationFieldSchema('title', $items, 'title'));
		$session->update($rootObj, $schema)->identity($items->getKey(1));
		$session->update($childObj, $schema)->identity($items->getKey(2));
		$session->sync();

		$result = $session->flush();
		self::assertCount(2, $result->getExecutedWrites());

		$pdo = $db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);
		self::assertSame('RootUpdated', $pdo->query('SELECT title FROM items WHERE id = 1')->fetchColumn());
		self::assertSame('ChildUpdated', $pdo->query('SELECT title FROM items WHERE id = 2')->fetchColumn());
	}
}

final class ScopedCollectionsRecorder
{
	/** @var list<string> */
	public array $scopedCollections = [];
	/** @var list<string> */
	public array $junctionOwners = [];
}

final class WriteScopedBehavior extends Behavior
{
	public function __construct(private readonly ScopedCollectionsRecorder $recorder)
	{
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('active', static fn (FieldSourceInterface $s) => x()->eq($s->field('active'), 1));
	}

	public function afterCommit(ExecutedWrite $write, OperationContext $context, array $options): void
	{
		if ($write->collection->getName() === 'post_tags') {
			$this->recorder->junctionOwners[] = $context->data['title'];
		}
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		$effect = $draft->get($id);
		$this->recorder->scopedCollections[] = $effect->collection->getName();
		if ($effect->operation === RowEffectOperation::Insert && ! array_key_exists('active', $effect->values)) {
			$draft->replace($id, $effect->withValue('active', 1));
		}
	}
}

final class RootDraftNestedPublishedBehavior extends Behavior
{
	public function scope(mixed $user, ScopeContext $scope, array $options): Scope
	{
		return new Scope('visibility', static fn (FieldSourceInterface $s) => x()->eq($s->field('status'), 'published'));
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): Scope
	{
		return new Scope('visibility', static fn (FieldSourceInterface $s) => x()->eq($s->field('status'), 'draft'));
	}
}
