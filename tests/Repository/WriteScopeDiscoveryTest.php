<?php

declare(strict_types=1);

namespace Tests\ON\Data\Repository;

use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Session;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use function ON\Data\Query\x;
use ON\Data\Repository\CollectionWriter;
use ON\Data\Repository\QueryScopePlanner;
use ON\Data\Repository\RepositoryManager;
use ON\Data\Repository\WriteGraph;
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

		$touched = WriteGraph::touchedCollections($posts, [
			'title' => 'Hello',
			'tags' => [['name' => 'News']],
			'comments' => [
				['body' => 'Reply', 'tags' => [['name' => 'Hot']]],
			],
		]);

		// Deduplicated and preserving exact sealed CollectionInterface object identities.
		self::assertSame([$posts, $tags, $postTags, $comments, $commentTags], $touched);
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
		$repo = RepositoryManager::fromRuntime($registry, $db->database, $services);

		// RepositoryManager::create with nested M2M MUST plan scopes for posts, tags, AND post_tags!
		$repo->create('posts', [
			'title' => 'Tagged',
			'tags' => [['name' => 'PHP']],
		]);

		self::assertContains('posts', $scopedCollectionsObserved->scopedCollections);
		self::assertContains('tags', $scopedCollectionsObserved->scopedCollections);
		self::assertContains('post_tags', $scopedCollectionsObserved->scopedCollections);

		// Now verify that detaching an inactive junction row through CollectionWriter::flush()
		// enforces post_tags' planned scope (WHERE active = 1), leaving inactive junction row untouched!
		$db->exec('INSERT INTO tags (id, name, active) VALUES (2, \'ArchivedLink\', 1)');
		$db->exec('INSERT INTO post_tags (post_id, tag_id, active) VALUES (1, 2, 0)');

		$posts = $registry->getCollection('posts');
		$tags = $registry->getCollection('tags');
		$postTags = $registry->getCollection('post_tags');
		self::assertInstanceOf(CollectionInterface::class, $posts);
		self::assertInstanceOf(CollectionInterface::class, $tags);
		self::assertInstanceOf(CollectionInterface::class, $postTags);

		$behaviors = new BehaviorResolver($services);
		$policies = new PolicyResolver($services);
		$planner = new QueryScopePlanner($behaviors, $policies);
		$writer = new CollectionWriter(new PolicyGate($policies), $behaviors);

		$context = new OperationContext($posts, Action::Update, key: $posts->getKey(1), data: ['tags' => []]);
		$plan = $planner->planForWrite(ScopeSet::empty(), $context);
		self::assertSame(['scope.active'], array_column($plan->scopes->activeFor($postTags), 'name'));

		$session = $db->database->session();
		$postRep = $session->identify($posts, 1);
		$tagRep = $session->identify($tags, 2);
		$session->relation($postRep, 'tags')->detach($tagRep);

		$result = $writer->flush($session, $plan);
		// ExpectedAffectedRows::zeroOrOne() accepts 0 when the scope WHERE active = 1 prevented deleting the inactive link!
		self::assertCount(1, $result->getExecutedWrites());
		self::assertSame(0, $result->getExecutedWrites()[0]->getAffectedRows());

		$pdo = $db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);
		self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM post_tags WHERE post_id = 1 AND tag_id = 2 AND active = 0')->fetchColumn());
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
		$repo = RepositoryManager::fromRuntime($definitions->build($services), $db->database, $services);

		try {
			$repo->withoutAuthorization()->create('posts', ['title' => 'New']);
			self::fail('The inactive attachment must be protected even with policy checks disabled.');
		} catch (UnexpectedAffectedRowsException $error) {
			self::assertStringContainsString('attachments', $error->getMessage());
		}
		$pdo = $db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);
		self::assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM attachments')->fetchColumn());
		self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn());
	}

	public function testFlushHooksAppliesRootScopesToRootAndNestedScopesToNestedSelfRelationUpdates(): void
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

		$behaviors = new BehaviorResolver($services);
		$policies = new PolicyResolver($services);
		$planner = new QueryScopePlanner($behaviors, $policies);
		$writer = new CollectionWriter(new PolicyGate($policies), $behaviors);

		$context = new OperationContext($items, Action::Update, key: $items->getKey(1));
		$plan = $planner->planForWrite(ScopeSet::empty(), $context);

		// Stage an update to root (draft, id=1) AND nested child (published, id=3): both MUST succeed under their respective scopes!
		$session = $db->database->session();
		$rootObj = (object) ['title' => 'RootUpdated'];
		$childObj = (object) ['title' => 'ChildUpdated'];
		$schema = new RepresentationSchema($items);
		$schema->addField(new RepresentationFieldSchema('id', $items, 'id'));
		$schema->addField(new RepresentationFieldSchema('title', $items, 'title'));
		$session->update($rootObj, $schema)->identity($items->getKey(1));
		$session->update($childObj, $schema)->identity($items->getKey(3));
		$session->sync();

		$rootHash = $session->getRepresentations()->get($rootObj)?->getSingleRecord()?->getStateHash();
		$childHash = $session->getRepresentations()->get($childObj)?->getSingleRecord()?->getStateHash();
		self::assertIsString($rootHash);
		self::assertIsString($childHash);
		$context->recordParents[$childHash] = $rootHash;

		$result = $writer->flush($session, $plan);
		self::assertCount(2, $result->getExecutedWrites());

		$pdo = $db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);
		self::assertSame('RootUpdated', $pdo->query('SELECT title FROM items WHERE id = 1')->fetchColumn());
		self::assertSame('ChildUpdated', $pdo->query('SELECT title FROM items WHERE id = 3')->fetchColumn());
	}
}

final class ScopedCollectionsRecorder
{
	/** @var list<string> */
	public array $scopedCollections = [];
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
