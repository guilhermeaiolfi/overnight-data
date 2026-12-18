<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use Closure;
use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Key;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Operation\QueryScopePlanner;
use ON\Data\Operation\WriteValidatorInterface;
use ON\Data\ORM\Exception\PersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Persistence\RowTarget;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\SimpleServiceResolver;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use Throwable;
use UnitEnum;

#[RequiresPhpExtension('pdo_sqlite')]
final class DataRuntimeTest extends TestCase
{
	private SqliteMemoryHarness $db;
	private Registry $registry;
	private SimpleServiceResolver $services;
	private RepoHookLog $log;
	private RepoPublishingBehavior $publishing;
	private DataRuntime $runtime;
	private RepoUser $user;
	private RepoUser $other;

	protected function setUp(): void
	{
		$this->db = SqliteMemoryHarness::create();
		$this->db->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, owner INTEGER NOT NULL DEFAULT 7, active INTEGER NOT NULL DEFAULT 1, secret TEXT)');
		$this->db->exec('CREATE TABLE comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, title TEXT NOT NULL, owner INTEGER NOT NULL DEFAULT 7, active INTEGER NOT NULL DEFAULT 1)');
		$this->db->exec('CREATE TABLE open (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, post_id INTEGER)');
		$this->db->exec('CREATE TABLE membership (post_id INTEGER NOT NULL, open_id INTEGER NOT NULL, active INTEGER NOT NULL DEFAULT 1, owner INTEGER NOT NULL DEFAULT 7, PRIMARY KEY (post_id, open_id))');
		$this->db->exec('CREATE TABLE unconfigured (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$this->db->exec('CREATE TABLE restricted (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$this->db->exec('CREATE TABLE audit_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT NOT NULL)');

		$this->log = new RepoHookLog();
		$this->services = new SimpleServiceResolver();
		$this->services->instance(RepoHookLog::class, $this->log);

		$policies = new PolicyResolver($this->services);
		$gate = new PolicyGate($policies);
		$this->publishing = new RepoPublishingBehavior($this->log, $gate);
		$this->services->instance(RepoPublishingBehavior::class, $this->publishing);
		$this->services->instance(RepoActiveBehavior::class, new RepoActiveBehavior($this->log));
		$this->services->instance(RepoRegistryHook::class, new RepoRegistryHook($this->log));

		$definitions = new Definitions();
		$definitions->use(RepoRegistryHook::class);
		$definitions->use(RepoActiveBehavior::class, ['label' => 'active'], only: ['posts', 'comments', 'membership']);
		$definitions->collection('posts')->policy(RepoPostPolicy::class)->use(RepoPublishingBehavior::class);
		$definitions->collection('comments')->policy(RepoCommentPolicy::class);
		$definitions->collection('open')->policy(AllowAllPolicy::class);
		$definitions->collection('restricted')->policy(RepoNoFieldsPolicy::class);

		foreach (['posts', 'comments', 'open', 'unconfigured', 'restricted'] as $name) {
			$definitions->collection($name)->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->end();
		}
		$definitions->collection('posts')
			->field('secret', 'string')->nullable(true)->hidden(true)->end()
			->relation('items', M2MRelation::class)->collection('open')
				->innerKey('id')->outerKey('id')
				->through('membership')->innerKey('post_id')->outerKey('open_id')->end()->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id')->end()
			->hasMany('otherComments', 'comments')->innerKey('id')->outerKey('post_id')->foreignKey(false)->end();
		$definitions->collection('comments')
			->field('post_id', 'int')->end();
		$definitions->collection('open')
			->field('post_id', 'int')->nullable(true)->end()
			->belongsTo('post', 'posts')->innerKey('post_id')->outerKey('id')->nullable(true)->end();
		$definitions->collection('membership')->primaryKey('post_id', 'open_id')
			->field('post_id', 'int')->end()
			->field('open_id', 'int')->end();
		$definitions->collection('audit_entries')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('label', 'string')->end();

		$this->registry = $definitions->build($this->services);
		$this->runtime = $this->db->database->withServices($this->services);
		$this->user = new RepoUser(7);
		$this->other = new RepoUser(8);
	}

	public function testScopesFilterRootAndRelatedRowsAndPreserveOriginalCollectionIdentity(): void
	{
		$this->db->exec("INSERT INTO posts (title, owner, active, secret) VALUES
			('shown', 7, 1, 's1'), ('private', 8, 1, 's2'), ('inactive', 7, 0, 's3'), ('empty', 7, 1, 's4')");
		$this->db->exec("INSERT INTO comments (post_id, title, owner, active) VALUES
			(1, 'public', 7, 1), (1, 'other', 8, 1), (1, 'inactive', 7, 0), (4, 'other', 8, 1)");

		self::assertSame([
			['id' => 1, 'title' => 'shown', 'comments' => [['title' => 'public']]],
			['id' => 4, 'title' => 'empty', 'comments' => []],
		], $this->projection($this->runtime->forUser($this->user), 'posts', ['*', 'comments' => ['*']])->fetchAll());
		self::assertNull($this->runtime->forUser($this->user)->query($this->registry->getCollection('posts'))->fetchOne(2));
		self::assertSame(['comments' => [['title' => 'public']]], $this->projection($this->runtime->forUser($this->user), 'posts', ['comments'])->fetchOne(1));

		$posts = $this->registry->getCollection('posts');
		self::assertInstanceOf(CollectionInterface::class, $posts);
		$planner = new QueryScopePlanner(new BehaviorResolver($this->services), new PolicyResolver($this->services));
		$planned = $planner->plan(ScopeSet::empty(), [$posts], $this->user);
		self::assertSame(['scope.active', 'policy.owner'], array_column($planned->activeFor($posts), 'name'));
		self::assertSame(['policy.owner'], array_column($planned->without('*')->activeFor($posts), 'name'));

		// Original sealed registry and collection object identities must be preserved throughout operations.
		$seenRegistry = null;
		$seenCollection = null;
		$this->log->onHandle = static function (OperationContext $ctx) use (&$seenRegistry, &$seenCollection): void {
			$seenRegistry = $ctx->collection->getRegistry();
			$seenCollection = $ctx->collection;
		};
		$this->projection($this->runtime->forUser($this->user), 'posts', ['title'])->fetchAll();
		self::assertSame($this->registry, $seenRegistry);
		self::assertSame($posts, $seenCollection);
	}

	public function testPageAndCountsUseOneAuthorizedListOperation(): void
	{
		$this->db->exec("INSERT INTO posts (title, owner, active) VALUES
			('A', 7, 1), ('A', 7, 1), ('B', 7, 1), ('A', 8, 1), ('A', 7, 0)");
		$query = $this->projection($this->runtime->forUser($this->user), 'posts', ['title']);
		$query->whereTagged('request.search', x()->eq($query->field('title'), 'A'))->limit(1);

		self::assertSame([
			'rows' => [['title' => 'A']],
			'counts' => ['filtered' => 2, 'all' => 3],
		], $query->fetchWithCounts(['filtered' => [], 'all' => ['request']]));
		self::assertSame(['registry in', 'active in', 'publishing in', 'publishing out', 'active out', 'registry out'], $this->log->calls);
		self::assertSame(2, $query->count());
		self::assertSame(1, $query->getLimit());

		$denied = $this->projection($this->runtime->forUser($this->user), 'posts', ['secret']);
		$this->assertDenied(fn () => $denied->fetchWithCounts(), guest: false);
	}

	public function testFilterOnlyRelationUsesItsOwnPolicyAndBehaviorScopes(): void
	{
		$this->db->exec("INSERT INTO posts (title) VALUES ('A'), ('B'), ('C')");
		$this->db->exec("INSERT INTO comments (post_id, title, owner, active) VALUES
			(1, 'other owner', 8, 1), (2, 'inactive', 7, 0), (3, 'visible', 7, 1)");
		$posts = $this->registry->getCollection('posts');
		self::assertNotNull($posts);
		$comments = $posts->getRelation('comments');
		self::assertNotNull($comments);

		$query = $this->runtime->forUser($this->user)->query($posts);
		$query->select($query->field('id'));
		$query->where(x()->exists($query->relatedQuery($query->relation('comments'))));
		$rows = $query->fetchAll();
		self::assertSame([['id' => 3]], $rows);
	}

	public function testDeniedActionsFieldsUncoveredRelationsAndChildVeto(): void
	{
		$this->assertDenied(fn () => $this->runtime->forUser(null)->query($this->registry->getCollection('unconfigured'))->fetchAll(), guest: true);
		$this->assertDenied(fn () => $this->runtime->forUser(null)->query($this->registry->getCollection('posts'))->fetchAll(), guest: true);
		$this->assertDenied(fn () => $this->runtime->forUser($this->user)->query($this->registry->getCollection('comments'))->fetchAll(), guest: false);
		$this->assertDenied(fn () => $this->projection($this->runtime->forUser($this->user), 'posts', ['owner'])->fetchOne(1), guest: false);
		$this->assertDenied(fn () => $this->projection($this->runtime->forUser($this->user), 'posts', ['secret'])->fetchOne(1), guest: false);
		$this->assertDenied(fn () => $this->projection($this->runtime->forUser($this->user), 'posts', ['comments' => ['owner']])->fetchAll(), guest: false);
		$this->assertDenied(fn () => $this->projection($this->runtime->forUser($this->user), 'posts', ['otherComments'])->fetchAll(), guest: false);
		$this->assertDenied(fn () => $this->create($this->runtime->forUser($this->user), 'posts', ['owner' => 8]), guest: false);
		$this->assertDenied(fn () => $this->create($this->runtime->forUser($this->user), 'posts', ['comments' => [['owner' => 8]]]), guest: false);
		$this->assertDenied(fn () => $this->create($this->runtime->forUser($this->user), 'posts', ['otherComments' => [['title' => 'x']]]), guest: false);

		// Child before() veto blocks even when parent covers() the relation.
		$vetoedUser = new RepoUser(99);
		$this->assertDenied(fn () => $this->projection($this->runtime->forUser($vetoedUser), 'posts', ['comments' => ['title']])->fetchAll(), guest: false);
		$this->assertDenied(fn () => $this->create($this->runtime->forUser($vetoedUser), 'posts', [
			'title' => 'OK',
			'comments' => [['title' => 'Vetoed']],
		]), guest: false);

		self::assertSame([], $this->runtime->forUser(null)->query($this->registry->getCollection('open'))->fetchAll());
	}

	public function testMembershipScopesAndToOneScopesPreserveParents(): void
	{
		$this->db->exec("INSERT INTO posts (title, owner, active) VALUES ('shown', 7, 1), ('private', 8, 1)");
		$this->db->exec("INSERT INTO open (title, post_id) VALUES ('first', 1), ('second', 2)");
		$this->db->exec('INSERT INTO membership (post_id, open_id, active, owner) VALUES (1, 1, 1, 7), (1, 2, 0, 7)');

		self::assertSame(
			[['items' => [['title' => 'first']]]],
			$this->projection($this->runtime->forUser($this->user), 'posts', ['items' => ['title']])->fetchAll(),
		);
		self::assertSame(
			[['post' => ['title' => 'shown']], ['post' => null]],
			$this->projection($this->runtime->forUser($this->user), 'open', ['post' => ['title']])->fetchAll(),
		);
	}

	public function testWildcardWithNoReadableScalarsDoesNotExposeDefaultFields(): void
	{
		$this->db->exec("INSERT INTO restricted (title) VALUES ('secret')");
		self::assertSame([[]], $this->runtime->forUser(null)->query($this->registry->getCollection('restricted'))->fetchAll());
		$this->assertDenied(fn () => $this->projection($this->runtime->forUser(null), 'restricted', ['id'])->fetchAll(), guest: true);
	}

	public function testTrustedDefaultAndGuestEnforcementAreIndependentOfBehaviorSwitches(): void
	{
		$this->db->exec("INSERT INTO posts (title, owner, active) VALUES ('live', 7, 1), ('hidden', 7, 0), ('other', 8, 1)");
		$posts = $this->registry->getCollection('posts');
		self::assertSame(2, $this->runtime->query($posts)->count());
		$maintenance = $this->runtime->withoutBehaviors(RepoActiveBehavior::class);
		self::assertSame(3, $maintenance->query($posts)->count());
		self::assertSame(3, $this->runtime->withoutBehaviors()->query($posts)->count());
		$this->assertDenied(fn () => $maintenance->forUser(null)->query($posts)->count(), guest: true);
		$request = $maintenance->forUser($this->user);
		$query = $request->query($posts);
		self::assertSame(1, $query->count());
		self::assertSame([['id' => 1, 'title' => 'live']], iterator_to_array($query->iterate(), false));
		self::assertSame(1, $query->count());
		self::assertSame(2, $request->query($posts)->withoutScope('*')->count());
		$this->expectException(LogicException::class);
		$request->withoutBehaviors();
	}

	public function testPrivateFieldsCannotBeReadThroughAliasesOrFilters(): void
	{
		$runtime = $this->runtime->forUser($this->user);
		$posts = $this->registry->getCollection('posts');
		$query = $runtime->query($posts);
		$query->select($query->field('secret')->as('title'));
		$this->assertDenied(fn () => $query->fetchAll(), guest: false);
		$query = $runtime->query($posts);
		$query->where(x()->eq($query->field('secret'), 'guess'));
		$this->assertDenied(fn () => $query->count(), guest: false);
		$query = $runtime->query($posts);
		$child = $query->relatedQuery($query->relation('comments'));
		$child->where(x()->eq($child->field('post_id'), 1));
		$query->where(x()->exists($child));
		$this->assertDenied(fn () => $query->fetchAll(), guest: false);
	}

	public function testMultipleRootsAreAuthorizedBeforeAnyWriteEvenAfterSync(): void
	{
		$session = $this->runtime->forUser($this->user)->session();
		$posts = $this->registry->getCollection('posts');
		$session->create(['title' => 'Allowed'], $posts);
		$session->create(['title' => 'Forbidden', 'owner' => 8], $posts);
		$session->sync();
		$this->assertDenied(fn () => $session->flush(), guest: false);
		self::assertSame(0, $this->runtime->query($posts)->count());
		$session->clear();
		$session->create(['title' => 'First'], $posts);
		$session->create(['title' => 'Second'], $posts);
		self::assertCount(2, $session->flush()->getExecutedWrites());
		self::assertSame(2, $this->publishing->transformCalls);
	}

	public function testMiddlewareNormalizesArrayAndDtoEditsOnlyOnceAndCanRetryAfterRollback(): void
	{
		$this->db->exec("INSERT INTO posts (title) VALUES ('old')");
		$posts = $this->registry->getCollection('posts');
		$runtime = $this->runtime->forUser($this->user);
		$this->log->onHandle = static function (OperationContext $context): void {
			if (isset($context->data['title'])) {
				$context->data['title'] = trim($context->data['title']);
			}
		};
		$this->update($runtime, 'posts', 1, ['title' => ' array ']);
		$session = $runtime->session();
		$dto = $runtime->query($posts)->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertSame('array', $dto->title);
		$dto->title = ' dto ';
		$session->create(['title' => ' other '], $posts);
		$failure = new RuntimeException('reject');

		try {
			$session->flush(beforeCommit: static fn () => throw $failure);
			self::fail('Expected rollback.');
		} catch (Throwable $error) {
			self::assertSame($failure, $error);
		}
		self::assertSame(1, array_count_values($this->log->calls)['rollback:active']);
		self::assertSame('array', $session->getRepresentations()->get($dto)->requireRootRecord()->getValue('title'));
		self::assertCount(2, $session->flush()->getExecutedWrites());
		self::assertEqualsCanonicalizing(['dto', 'other'], array_column($runtime->query($posts)->fetchAll(), 'title'));
		self::assertSame([], $session->flush()->getExecutedWrites());
	}

	public function testStandaloneCreateRelationOnlyPatchUpdateDeleteAndReload(): void
	{
		$result = $this->create($this->runtime->forUser($this->user), 'posts', ['title' => 'Root']);
		self::assertInstanceOf(FlushResult::class, $result);
		$key = $result->getExecutedWrites()[0]->getKey();

		$this->update($this->runtime->forUser($this->user), 'posts', $key, ['comments' => [['title' => 'New']]]);
		self::assertSame(['comments' => [['title' => 'New']]], $this->projection($this->runtime->forUser($this->user), 'posts', ['comments'])->fetchOne($key));

		// Reload distinguishes a missing row from a denied request.
		self::assertSame(['id' => 1, 'title' => 'Root'], $this->runtime->forUser($this->user)->query($this->registry->getCollection('posts'))->fetchOne($key));
		self::assertNull($this->runtime->forUser($this->other)->query($this->registry->getCollection('posts'))->fetchOne($key));
		$this->assertDenied(fn () => $this->runtime->forUser(null)->query($this->registry->getCollection('posts'))->fetchOne($key), guest: true);
		$this->assertDenied(fn () => $this->runtime->forUser($this->user)->query($this->registry->getCollection('comments'))->fetchOne(1), guest: false);

		// Explicit unreadable field still throws on reload when Action::Get is granted.
		$this->assertDenied(fn () => $this->projection($this->runtime->forUser($this->user), 'posts', ['owner'])->fetchOne($key), guest: false);

		// Scoped update and delete reject out-of-scope rows.
		$this->db->exec("INSERT INTO posts (title, owner, active) VALUES ('other', 8, 1)");
		$this->assertDenied(fn () => $this->update($this->runtime->forUser($this->user), 'posts', 2, ['title' => 'hacked']), guest: false);
		$this->assertDenied(fn () => $this->delete($this->runtime->forUser($this->user), 'posts', 2), guest: false);

		$this->update($this->runtime->forUser($this->user), 'posts', 1, ['title' => 'Changed']);
		self::assertSame(['id' => 1, 'title' => 'Changed'], $this->runtime->forUser($this->user)->query($this->registry->getCollection('posts'))->fetchOne(1));

		$this->delete($this->runtime->forUser($this->user), 'posts', 1);
		self::assertNull($this->runtime->forUser($this->user)->query($this->registry->getCollection('posts'))->fetchOne(1));
		self::assertSame(['other'], $this->pdo()->query('SELECT title FROM posts')->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testExistingChildWriteKeepsItsExplicitRelationContextForOneFlush(): void
	{
		$this->db->exec("INSERT INTO posts (id, title) VALUES (1, 'Parent'), (2, 'Other parent')");
		$this->db->exec("INSERT INTO comments (id, post_id, title) VALUES (1, 1, 'Before'), (2, 2, 'Not related')");

		$runtime = $this->runtime->forUser($this->user);
		$session = $runtime->session();
		$query = $runtime->query($this->registry->getCollection('posts'));
		$query->select($query->field('id'));
		$query->relation('comments')->select('title');
		$parent = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$parent->comments[0]->title = 'After';
		$this->assertDenied($session->flush(...), guest: false);

		$comments = $this->registry->getCollection('comments');
		$unrelated = $session->identify($comments, 2);
		$editor = $session->relation($parent, 'comments');

		try {
			$editor->update($unrelated, ['title' => 'Wrong post']);
			self::fail('Expected the editor to reject an unrelated record.');
		} catch (StateException $error) {
			self::assertStringContainsString('existing member', $error->getMessage());
		}

		$parent->comments[0]->title = 'Before';
		$editor->update($parent->comments[0], ['title' => 'After']);
		self::assertCount(1, $session->flush()->getExecutedWrites());
		self::assertSame('After', $this->pdo()->query('SELECT title FROM comments WHERE id = 1')->fetchColumn());

		$session->update(['id' => 1, 'title' => 'Direct'], $comments);
		$this->assertDenied($session->flush(...), guest: false);
		self::assertSame('After', $this->pdo()->query('SELECT title FROM comments WHERE id = 1')->fetchColumn());
	}

	public function testCancelingAttachmentAlsoCancelsItsPatch(): void
	{
		$this->db->exec("INSERT INTO posts (id, title) VALUES (1, 'Parent'), (2, 'Other')");
		$this->db->exec("INSERT INTO comments (id, post_id, title) VALUES (2, 2, 'Before')");
		$session = $this->runtime->forUser($this->user)->session();
		$parent = $session->identify($this->registry->getCollection('posts'), 1);
		$editor = $session->relation($parent, 'comments');
		$editor->attach(2)->update(2, ['title' => 'Canceled'])->detach(2);
		self::assertTrue($editor->diff()->isEmpty());
		$session->update(['id' => 2, 'title' => 'Direct'], $this->registry->getCollection('comments'));
		$this->assertDenied($session->flush(...), guest: false);
		self::assertSame('Before', $this->pdo()->query('SELECT title FROM comments WHERE id = 2')->fetchColumn());
	}

	public function testRelatedUpdateChecksMembershipAtWriteTimeAndCanRetry(): void
	{
		$this->db->exec("INSERT INTO posts (id, title) VALUES (1, 'Parent'), (2, 'Other')");
		$this->db->exec("INSERT INTO comments (id, post_id, title) VALUES (1, 1, 'Before')");
		$session = $this->runtime->forUser($this->user)->session();
		$query = $this->runtime->query($this->registry->getCollection('posts'));
		$query->select($query->field('id'));
		$query->relation('comments')->select('title');
		$parent = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$session->relation($parent, 'comments')->update(1, ['title' => 'After']);
		$this->db->exec('UPDATE comments SET post_id = 2 WHERE id = 1');

		try {
			$session->flush();
			self::fail('Expected the stale member update to fail.');
		} catch (PersistenceException) {
			self::assertSame('Before', $this->pdo()->query('SELECT title FROM comments WHERE id = 1')->fetchColumn());
		}
		$this->db->exec('UPDATE comments SET post_id = 1 WHERE id = 1');
		self::assertCount(1, $session->flush()->getExecutedWrites());
		self::assertSame('After', $this->pdo()->query('SELECT title FROM comments WHERE id = 1')->fetchColumn());
	}

	public function testMembershipGuardRejectsRemovedJunctionRow(): void
	{
		$this->db->exec("INSERT INTO posts (id, title) VALUES (1, 'Parent')");
		$this->db->exec("INSERT INTO open (id, title) VALUES (1, 'Before')");
		$this->db->exec('INSERT INTO membership (post_id, open_id) VALUES (1, 1)');
		$session = $this->runtime->session();
		$query = $this->runtime->query($this->registry->getCollection('posts'));
		$query->select($query->field('id'));
		$query->relation('items')->select('title');
		$parent = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$session->relation($parent, 'items')->update(1, ['title' => 'After']);
		$this->db->exec('DELETE FROM membership');

		try {
			$session->flush();
			self::fail('Expected the stale junction update to fail.');
		} catch (PersistenceException) {
			self::assertSame('Before', $this->pdo()->query('SELECT title FROM open WHERE id = 1')->fetchColumn());
		}
		$this->db->exec('INSERT INTO membership (post_id, open_id) VALUES (1, 1)');
		$session->flush();
		self::assertSame('After', $this->pdo()->query('SELECT title FROM open WHERE id = 1')->fetchColumn());
	}

	public function testToOneMemberUpdateRejectsChangedOwnerForeignKey(): void
	{
		$this->db->exec("INSERT INTO posts (id, title) VALUES (1, 'Before'), (2, 'Other')");
		$this->db->exec("INSERT INTO open (id, post_id, title) VALUES (1, 1, 'Child')");
		$session = $this->runtime->session();
		$query = $this->runtime->query($this->registry->getCollection('open'));
		$query->select($query->field('id'));
		$query->relation('post')->select('title');
		$item = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$session->relation($item, 'post')->update($item->post, ['title' => 'After']);
		$this->db->exec('UPDATE open SET post_id = 2');

		try {
			$session->flush();
			self::fail('Expected the stale to-one edit to fail.');
		} catch (PersistenceException) {
			self::assertSame('Before', $this->pdo()->query('SELECT title FROM posts WHERE id = 1')->fetchColumn());
		}
		$this->db->exec('UPDATE open SET post_id = 1');
		$session->flush();
		self::assertSame('After', $this->pdo()->query('SELECT title FROM posts WHERE id = 1')->fetchColumn());
	}

	public function testSharedExistingChildIsAuthorizedThroughEachSubmittedRelation(): void
	{
		$this->db->exec("INSERT INTO posts (id, title) VALUES (1, 'Parent')");
		$this->db->exec("INSERT INTO comments (id, post_id, title) VALUES (1, 1, 'Before')");

		$session = $this->runtime->forUser($this->user)->session();
		$query = $this->runtime->query($this->registry->getCollection('posts'));
		$query->select($query->field('id'));
		$query->relation('comments')->select('title');
		$query->relation('otherComments')->select('title');
		$parent = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$session->relation($parent, 'comments')->update(1, ['title' => 'After']);
		$session->relation($parent, 'otherComments')->update(1, ['title' => 'After']);
		$this->assertDenied($session->flush(...), guest: false);
		self::assertSame('Before', $this->pdo()->query('SELECT title FROM comments WHERE id = 1')->fetchColumn());
	}

	public function testGraphMiddlewareOrderSingleFlushAndBehaviorMutatedDataPreservesCoveredAuthorization(): void
	{
		$this->assertDenied(fn () => $this->create($this->runtime->forUser($this->user), 'posts', [
			'title' => 'Forged',
			'active' => 1,
			'comments' => [['title' => 'Reply']],
		]), guest: false);

		$this->publishing->injectActive = true;
		$result = $this->create($this->runtime->forUser($this->user), 'posts', [
			'title' => 'Hello',
			'comments' => [['title' => 'Reply']],
		]);

		self::assertCount(2, $result->getExecutedWrites());
		self::assertSame(1, $result->getExecutedWrites()[1]->values['post_id']);
		self::assertSame([
			'registry in',
			'active in',
			'publishing in',
			'transform:posts',
			'transform:comments',
			'publishing out',
			'active out',
			'registry out',
		], $this->log->calls);
		self::assertSame(
			['id' => 1, 'title' => 'Hello', 'comments' => [['title' => 'Reply']]],
			$this->projection($this->runtime->forUser($this->user), 'posts', ['*', 'comments'])->fetchOne(1),
		);
	}

	public function testFlushRefusesAnOuterTransactionWithoutDisturbingCallerWork(): void
	{
		$pdo = $this->pdo();
		$pdo->beginTransaction();
		$pdo->exec("INSERT INTO posts (title, owner, active) VALUES ('caller', 7, 1)");

		try {
			$this->create($this->runtime->forUser($this->user), 'posts', ['title' => 'nested']);
			self::fail('Expected an active transaction to reject the flush.');
		} catch (PersistenceException $error) {
			self::assertStringContainsString('outermost', $error->getMessage());
			self::assertTrue($pdo->inTransaction());
			self::assertSame([['title' => 'caller']], $this->projection($this->runtime->forUser($this->user), 'posts', ['title'])->fetchAll());
		} finally {
			$pdo->rollBack();
		}
	}

	public function testWithoutAuthorizationIsImmutablePreservesBehaviorsSchemaVisibilityAndGuards(): void
	{
		$trusted = $this->runtime->forUser($this->user)->withoutAuthorization();
		self::assertNotSame($this->runtime, $trusted);
		self::assertSame($trusted, $trusted->withoutAuthorization());

		$this->assertDenied(fn () => $this->runtime->forUser(null)->query($this->registry->getCollection('unconfigured'))->fetchAll(), guest: true);
		$this->create($trusted, 'unconfigured', ['title' => 'Trusted']);
		self::assertSame([['id' => 1, 'title' => 'Trusted']], $trusted->query($this->registry->getCollection('unconfigured'))->fetchAll());

		// The request runtime remains enforced.
		$this->assertDenied(fn () => $this->runtime->forUser($this->user)->query($this->registry->getCollection('unconfigured'))->fetchAll(), guest: false);

		// Trusted mode bypasses policy scopes & readableFields, but keeps behavior scopes, schema hidden on '*', and behavior guards.
		$this->db->exec("INSERT INTO posts (title, owner, active, secret) VALUES ('p1', 8, 1, 'top'), ('p2', 8, 0, 'off')");
		$rows = $trusted->query($this->registry->getCollection('posts'))->fetchAll();
		self::assertCount(1, $rows);
		self::assertSame('p1', $rows[0]['title']);
		self::assertArrayHasKey('owner', $rows[0]);
		self::assertArrayNotHasKey('secret', $rows[0]);
		// Explicit selection of schema-hidden field is allowed in trusted mode.
		self::assertSame(['secret' => 'top'], $this->projection($trusted, 'posts', ['secret'])->fetchOne(1));

		// Policy-independent behavior guard still runs even in withoutAuthorization() mode!
		$this->publishing->requireHardGuard = true;
		$this->assertDenied(fn () => $this->create($this->runtime->forUser($this->other)->withoutAuthorization(), 'posts', ['title' => 'BlockedByBehavior']), guest: false);
	}

	public function testPerformTranslatesPermissionsAndEnforcesClaimAndArgumentGuards(): void
	{
		$this->db->exec("INSERT INTO posts (title, owner, active) VALUES ('Live', 7, 1), ('Inactive', 7, 0)");

		self::assertSame(
			[['title' => 'Inactive']],
			$this->projection($this->runtime->forUser($this->user), 'posts', ['title'], RepoPermission::ViewInactive)->fetchAll(),
		);

		$session = $this->runtime->forUser($this->user)->session();
		$session->perform($this->registry->getCollection('posts'), RepoPermission::Activate, 2);
		$session->flush();
		self::assertSame(['id' => 2, 'title' => 'Inactive'], $this->runtime->forUser($this->user)->query($this->registry->getCollection('posts'))->fetchOne(2));

		// Raw Action or unclaimed permissions are denied even under withoutAuthorization().
		$trusted = $this->runtime->forUser($this->user)->withoutAuthorization();
		$this->assertDenied(fn () => $trusted->session()->perform($this->registry->getCollection('posts'), Action::Delete, 1), guest: false);
		$this->assertDenied(fn () => $trusted->session()->perform($this->registry->getCollection('posts'), RepoPermission::Unclaimed, 1), guest: false);
		$this->assertDenied(fn () => $trusted->session()->perform($this->registry->getCollection('unconfigured'), RepoPermission::ViewInactive, 1), guest: false);

		try {
			$trusted->session()->perform($this->registry->getCollection('posts'), RepoPermission::Activate);
			self::fail('Expected missing key rejection.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Activate', $error->getMessage());
		}

		// Translated update permission that supplies no write data throws LogicException.
		try {
			$session = $trusted->session();
			$session->perform($this->registry->getCollection('posts'), RepoPermission::EmptyUpdate, 1);
			$session->flush();
			self::fail('Expected empty translated update failure.');
		} catch (LogicException $error) {
			self::assertStringContainsString('EmptyUpdate', $error->getMessage());
		}
	}

	public function testOptionalWriteValidatorPreservesReceiptOnlyDefaultAndSupportsEarlyDraftValidation(): void
	{
		$validator = new class () implements WriteValidatorInterface {
			public int $draftCalls = 0;
			public int $resultCalls = 0;
			public bool $failDraft = false;
			public bool $failOnCommentId2 = false;
			/** @var list<array<string, mixed>> */
			public array $draftValues = [];

			public function validateDraft(FlushDraft $draft): void
			{
				++$this->draftCalls;
				foreach ($draft->getWrites() as $effect) {
					$this->draftValues[] = $effect->values;
				}
				if ($this->failDraft) {
					throw new RuntimeException('Draft validation failed.');
				}
			}

			public function validateFlushResult(FlushResult $result): void
			{
				++$this->resultCalls;
				foreach ($result->getExecutedWrites() as $write) {
					if ($this->failOnCommentId2 && $write->collection->getName() === 'comments' && ($write->values['id'] ?? null) === 2) {
						throw new RuntimeException('Generated comment id 2 rejected.');
					}
				}
			}
		};

		$validated = $this->runtime->withValidator($validator);

		// The default is receipt-only (validateDraft: false).
		$validator->failOnCommentId2 = true;

		try {
			$this->create($validated->forUser($this->user), 'posts', [
				'title' => 'Will Rollback',
				'comments' => [['title' => 'First'], ['title' => 'Second']],
			]);
			self::fail('Expected beforeCommit receipt validation to roll back.');
		} catch (RuntimeException $error) {
			self::assertSame('Generated comment id 2 rejected.', $error->getMessage());
		}

		self::assertSame(0, $validator->draftCalls);
		self::assertSame(1, $validator->resultCalls);
		self::assertFalse($this->pdo()->inTransaction());
		self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM posts')->fetchColumn());
		self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM comments')->fetchColumn());
		self::assertContains('rollback:active', $this->log->calls);

		// withValidator(validateDraft: true) runs draft validation AFTER behavior transforms and BEFORE SQL.
		$validator->failOnCommentId2 = false;
		$validator->failDraft = true;
		$this->log->calls = [];

		$posts = $this->registry->getCollection('posts');
		self::assertInstanceOf(CollectionInterface::class, $posts);
		$context = new OperationContext($posts, Action::Create, $this->user, data: ['title' => 'Early']);
		$session = $this->runtime->forUser($this->user)->withValidator($validator, validateDraft: true)->session();
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));
		$earlyRow = (object) ['title' => 'Early'];
		$session->create($earlyRow, $schema);

		try {
			$session->flush();
			self::fail('Expected early draft validation failure.');
		} catch (RuntimeException $error) {
			self::assertSame('Draft validation failed.', $error->getMessage());
		}
		unset($earlyRow);

		self::assertSame(1, $validator->draftCalls);
		self::assertSame(1, $validator->resultCalls);
		// Draft validation saw behavior-injected values (owner + active) from ActiveBehavior::transform()!
		self::assertSame(7, $validator->draftValues[0]['owner']);
		self::assertSame(1, $validator->draftValues[0]['active']);
		self::assertSame(0, (int) $this->pdo()->query('SELECT COUNT(*) FROM posts')->fetchColumn());
		self::assertContains('rollback:active', $this->log->calls);
	}

	public function testAppendedDraftEffectsAreNonRecursive(): void
	{
		$auditCollection = $this->registry->getCollection('audit_entries');
		self::assertInstanceOf(CollectionInterface::class, $auditCollection);
		$this->publishing->appendAuditTarget = $auditCollection;

		$result = $this->create($this->runtime->forUser($this->user), 'posts', ['title' => 'Audited']);
		self::assertCount(2, $result->getExecutedWrites());
		self::assertSame(1, $this->publishing->transformCalls);
		self::assertSame(['post:Audited'], $this->pdo()->query('SELECT label FROM audit_entries')->fetchAll(PDO::FETCH_COLUMN));
	}

	/** @param array<int|string, mixed> $fields */
	private function projection(DataRuntime $runtime, string $name, array $fields, ?UnitEnum $permission = null): SelectQuery
	{
		$query = $runtime->query($this->registry->getCollection($name), $permission);
		$selected = [];
		foreach ($fields as $key => $value) {
			$field = is_int($key) ? $value : $key;
			if ($query->getCollection()->hasRelation($field)) {
				$relation = $query->relation($field);
				$children = is_array($value) ? $value : ['*'];
				$relation->select(...($children === ['*'] ? [$relation->all()] : $children));
			} else {
				$selected[] = $field === '*' ? $query->all() : $query->field($field);
			}
		}
		if ($selected === []) {
			$query->getSelections()->clearDefault();
		} else {
			$query->select(...$selected);
		}

		return $query;
	}

	/** @param array<string, mixed> $data */
	private function create(DataRuntime $runtime, string $name, array $data): FlushResult
	{
		$session = $runtime->session();
		$session->create($data, $this->registry->getCollection($name));

		return $session->flush();
	}

	/** @param array<string, mixed> $data */
	private function update(DataRuntime $runtime, string $name, int|Key $id, array $data): void
	{
		$session = $runtime->session();
		$collection = $this->registry->getCollection($name);
		$session->update($data, $collection)->identity($collection->getKey($id));
		$session->flush();
	}

	private function delete(DataRuntime $runtime, string $name, int $id): void
	{
		$session = $runtime->session();
		$session->remove($session->identify($this->registry->getCollection($name), $id));
		$session->flush();
	}

	private function pdo(): PDO
	{
		$pdo = $this->db->connection->nativeDriver();
		self::assertInstanceOf(PDO::class, $pdo);

		return $pdo;
	}

	private function assertDenied(Closure $call, bool $guest): void
	{
		try {
			$call();
			self::fail('Expected AccessDeniedException.');
		} catch (AccessDeniedException $error) {
			self::assertSame($guest, $error->isGuest());
		}
	}
}

final readonly class RepoUser
{
	public function __construct(public int $id)
	{
	}
}

enum RepoPermission: string
{
	case Publish = 'publish';
	case ViewInactive = 'view_inactive';
	case Activate = 'activate';
	case EmptyUpdate = 'empty_update';
	case Unclaimed = 'unclaimed';
}

final class RepoHookLog
{
	/** @var list<string> */
	public array $calls = [];

	/** @var (Closure(OperationContext): void)|null */
	public ?Closure $onHandle = null;
}

final class RepoNoFieldsPolicy extends AbstractPolicy
{
	public function list(OperationContext $operation): bool
	{
		return true;
	}

	public function readableFields(OperationContext $operation): array
	{
		return [];
	}
}

class RepoCommentPolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		if ($context->user instanceof RepoUser && $context->user->id === 99) {
			return false;
		}

		return null;
	}

	public function update(OperationContext $context): bool
	{
		return $context->parent?->collection->getName() === 'posts' && $context->relation === 'comments';
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('owner', static fn (FieldSourceInterface $s) => x()->eq($s->field('owner'), $user instanceof RepoUser ? $user->id : null));
	}

	public function readableFields(OperationContext $operation): array
	{
		return ['title'];
	}

	public function writableFields(OperationContext $operation): array
	{
		return $this->readableFields($operation);
	}
}

final class RepoPostPolicy extends RepoCommentPolicy
{
	public function before(OperationContext $operation): ?bool
	{
		if ($operation->permission === RepoPermission::Publish) {
			return $operation->user instanceof RepoUser && in_array($operation->user->id, [7, 99], true);
		}
		if ($operation->permission === RepoPermission::ViewInactive || $operation->permission === RepoPermission::Activate) {
			return $operation->user instanceof RepoUser && $operation->user->id === 7;
		}

		return $operation->user === null ? false : null;
	}

	public function list(OperationContext $operation): bool
	{
		return true;
	}

	public function get(OperationContext $operation): bool
	{
		return true;
	}

	public function create(OperationContext $operation): bool
	{
		return true;
	}

	public function update(OperationContext $operation): bool
	{
		return true;
	}

	public function delete(OperationContext $operation): bool
	{
		return true;
	}

	public function readableFields(OperationContext $operation): array
	{
		return ['id', 'title', 'comments', 'otherComments', 'items'];
	}

	public function covers(OperationContext $operation): array
	{
		return ['comments'];
	}
}

final class RepoRegistryHook extends RegistryBehavior
{
	public function __construct(private readonly RepoHookLog $log)
	{
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		($this->log->onHandle)?->__invoke($context);
		$this->log->calls[] = 'registry in';
		$result = $next();
		$this->log->calls[] = 'registry out';

		return $result;
	}
}

final class RepoActiveBehavior extends Behavior
{
	public function __construct(private readonly RepoHookLog $log)
	{
	}

	public function define(Collection $collection, array $options): void
	{
		$collection->field('active', 'int')->end()->field('owner', 'int')->end();
	}

	public function operationFor(UnitEnum $permission, array $options): ?Action
	{
		return match ($permission) {
			RepoPermission::ViewInactive => Action::List,
			RepoPermission::Activate, RepoPermission::EmptyUpdate => Action::Update,
			default => null,
		};
	}

	public function scope(mixed $user, ScopeContext $scope, array $options): ?Scope
	{
		return new Scope('active', static fn (FieldSourceInterface $s) => x()->eq($s->field('active'), 1));
	}

	public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
	{
		if ($context->permission === RepoPermission::ViewInactive || $context->permission === RepoPermission::Activate) {
			return new Scope('inactive', static fn (FieldSourceInterface $s) => x()->eq($s->field('active'), 0));
		}

		return $this->scope($context->user, $scope, $options);
	}

	public function handle(OperationContext $operation, Closure $next, array $options): mixed
	{
		if ($operation->permission === RepoPermission::Activate) {
			$operation->data['active'] = 1;
		}
		$this->log->calls[] = $options['label'] . ' in';
		$result = $next();
		$this->log->calls[] = $options['label'] . ' out';

		return $result;
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $operation, array $options): void
	{
		$effect = $draft->get($id);
		$this->log->calls[] = 'transform:' . $effect->collection->getName();
		if ($effect->operation === RowEffectOperation::Insert && $operation->user instanceof RepoUser) {
			$draft->replace($id, $effect->withValues(['owner' => $operation->user->id, 'active' => 1]));
		}
	}

	public function afterFlushRollback(Throwable $exception, OperationContext $context, array $registrations): void
	{
		$this->log->calls[] = 'rollback:active';
	}
}

final class RepoPublishingBehavior extends Behavior
{
	public bool $injectActive = false;
	public bool $requireHardGuard = false;
	public ?CollectionInterface $appendAuditTarget = null;
	public int $transformCalls = 0;

	public function __construct(
		private readonly RepoHookLog $log,
		private readonly PolicyGate $authorization,
	) {
	}

	public function handle(OperationContext $context, Closure $next, array $options): mixed
	{
		if ($context->operation === Action::Create) {
			if ($this->requireHardGuard && (! $context->user instanceof RepoUser || $context->user->id !== 7)) {
				throw AccessDeniedException::forUser($context->user);
			}
			$this->authorization->authorize(OperationContext::permission(
				$context->collection,
				RepoPermission::Publish,
				$context->user,
			));
			if ($this->injectActive) {
				$context->data['active'] = 1;
			}
		}
		$this->log->calls[] = 'publishing in';
		$result = $next();
		$this->log->calls[] = 'publishing out';

		return $result;
	}

	public function transform(FlushDraft $draft, int $id, OperationContext $context, array $options): void
	{
		++$this->transformCalls;
		if ($this->appendAuditTarget !== null) {
			$effect = $draft->get($id);
			$draft->append(RowEffect::insert(
				RowTarget::collection($this->appendAuditTarget),
				['label' => 'post:' . (string) ($effect->values['title'] ?? '')],
			));
		}
	}
}
