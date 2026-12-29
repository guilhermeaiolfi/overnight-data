<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use Closure;
use LogicException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Key;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Hook\SyncHook;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Record\Record;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use UnitEnum;

final class DataRuntimeTest extends TestCase
{
	private Database $db;
	private Registry $registry;
	private SimpleServiceResolver $services;
	private DataRuntime $runtime;
	private RepoPostPolicy $postPolicy;
	private RepoUser $user;
	private RepoUser $other;

	protected function setUp(): void
	{
		$this->db = Database::sqliteMemory();
		$this->db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, owner INTEGER NOT NULL DEFAULT 7, active INTEGER NOT NULL DEFAULT 1, secret TEXT)');
		$this->db->sql('CREATE TABLE comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, title TEXT NOT NULL, owner INTEGER NOT NULL DEFAULT 7, active INTEGER NOT NULL DEFAULT 1)');
		$this->db->sql('CREATE TABLE open (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL, post_id INTEGER)');
		$this->db->sql('CREATE TABLE membership (post_id INTEGER NOT NULL, open_id INTEGER NOT NULL, active INTEGER NOT NULL DEFAULT 1, owner INTEGER NOT NULL DEFAULT 7, PRIMARY KEY (post_id, open_id))');
		$this->db->sql('CREATE TABLE unconfigured (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$this->db->sql('CREATE TABLE restricted (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$this->db->sql('CREATE TABLE audit_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, label TEXT NOT NULL)');

		$this->postPolicy = new RepoPostPolicy();
		$this->services = new SimpleServiceResolver([RepoPostPolicy::class => $this->postPolicy]);
		$definitions = new Definitions();
		$definitions->collection('posts')->policy(RepoPostPolicy::class);
		$definitions->collection('comments')->policy(RepoCommentPolicy::class);
		$definitions->collection('open')->policy(AllowAllPolicy::class);
		$definitions->collection('restricted')->policy(RepoNoFieldsPolicy::class);

		foreach (['posts', 'comments', 'open', 'unconfigured', 'restricted'] as $name) {
			$definitions->collection($name)->primaryKey('id')
				->field('id', 'int')->autoIncrement(true)->end()
				->field('title', 'string')->end();
		}
		foreach (['posts', 'comments', 'membership'] as $name) {
			$definitions->collection($name)
				->field('active', 'int')->default(1)->end()
				->field('owner', 'int')->default(7)->end();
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
		$scopes = ScopeSet::empty();
		foreach (['posts', 'comments', 'membership'] as $name) {
			$scopes = $scopes->with($this->registry->getCollection($name), new Scope(
				'active',
				static fn (FieldSourceInterface $source) => $source->field('active')->eq(1),
			));
		}
		$this->runtime = DataRuntime::fromDatabase($this->db)->withServices($this->services)->withScopes($scopes);
		$this->user = new RepoUser(7);
		$this->other = new RepoUser(8);
	}

	public function testScopesFilterRootAndRelatedRowsAndPreserveOriginalCollectionIdentity(): void
	{
		$this->db->sql("INSERT INTO posts (title, owner, active, secret) VALUES
			('shown', 7, 1, 's1'), ('private', 8, 1, 's2'), ('inactive', 7, 0, 's3'), ('empty', 7, 1, 's4')");
		$this->db->sql("INSERT INTO comments (post_id, title, owner, active) VALUES
			(1, 'public', 7, 1), (1, 'other', 8, 1), (1, 'inactive', 7, 0), (4, 'other', 8, 1)");

		self::assertSame([
			['id' => 1, 'title' => 'shown', 'comments' => [['title' => 'public']]],
			['id' => 4, 'title' => 'empty', 'comments' => []],
		], $this->projection($this->runtime->forUser($this->user), 'posts', ['*', 'comments' => ['*']])->fetchAll());
		self::assertNull($this->runtime->forUser($this->user)->query($this->registry->getCollection('posts'))->fetchOne(2));
		self::assertSame(['comments' => [['title' => 'public']]], $this->projection($this->runtime->forUser($this->user), 'posts', ['comments'])->fetchOne(1));

		$posts = $this->registry->getCollection('posts');
		self::assertInstanceOf(CollectionInterface::class, $posts);
		$query = $this->runtime->forUser($this->user)->query($posts);
		self::assertSame($this->registry, $query->getCollection()->getRegistry());
		self::assertSame($posts, $query->getCollection());
		self::assertSame([1, 3, 4], array_column($query->withoutScope('*')->fetchAll(), 'id'));
	}

	public function testPageAndCountsUseOneAuthorizedListOperation(): void
	{
		$this->db->sql("INSERT INTO posts (title, owner, active) VALUES
			('A', 7, 1), ('A', 7, 1), ('B', 7, 1), ('A', 8, 1), ('A', 7, 0)");
		$query = $this->projection($this->runtime->forUser($this->user), 'posts', ['title']);
		$query->whereTagged('request.search', x()->eq($query->field('title'), 'A'))->limit(1);

		self::assertSame([
			'rows' => [['title' => 'A']],
			'counts' => ['filtered' => 2, 'all' => 3],
		], $query->fetchWithCounts(['filtered' => [], 'all' => ['request']]));
		self::assertSame(1, $this->postPolicy->listCalls);
		self::assertSame(2, $query->count());
		self::assertSame(1, $query->getLimit());

		$denied = $this->projection($this->runtime->forUser($this->user), 'posts', ['secret']);
		$this->assertDenied(fn () => $denied->fetchWithCounts(), guest: false);
	}

	public function testFilterOnlyRelationUsesItsOwnPolicyAndActiveScope(): void
	{
		$this->db->sql("INSERT INTO posts (title) VALUES ('A'), ('B'), ('C')");
		$this->db->sql("INSERT INTO comments (post_id, title, owner, active) VALUES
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

		// Account 99 has the same row scope as account 7 but is vetoed by the child policy.
		$this->create($this->runtime->forUser(new RepoUser(99)), 'posts', ['title' => 'Parent allowed']);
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
		$this->db->sql("INSERT INTO posts (title, owner, active) VALUES ('shown', 7, 1), ('private', 8, 1)");
		$this->db->sql("INSERT INTO open (title, post_id) VALUES ('first', 1), ('second', 2)");
		$this->db->sql('INSERT INTO membership (post_id, open_id, active, owner) VALUES (1, 1, 1, 7), (1, 2, 0, 7)');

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
		$this->db->sql("INSERT INTO restricted (title) VALUES ('secret')");
		self::assertSame([[]], $this->runtime->forUser(null)->query($this->registry->getCollection('restricted'))->fetchAll());
		$this->assertDenied(fn () => $this->projection($this->runtime->forUser(null), 'restricted', ['id'])->fetchAll(), guest: true);
	}

	public function testTrustedDefaultAndGuestEnforcementAreIndependentOfOptionalScopes(): void
	{
		$this->db->sql("INSERT INTO posts (title, owner, active) VALUES ('live', 7, 1), ('hidden', 7, 0), ('other', 8, 1)");
		$posts = $this->registry->getCollection('posts');
		self::assertSame(2, $this->runtime->query($posts)->count());
		self::assertSame(3, $this->runtime->query($posts)->withoutScope('*')->count());
		$this->assertDenied(fn () => $this->runtime->forUser(null)->query($posts)->withoutScope('*')->count(), guest: true);
		$request = $this->runtime->forUser($this->user);
		$query = $request->query($posts);
		self::assertSame(1, $query->count());
		self::assertSame([['id' => 1, 'title' => 'live']], iterator_to_array($query->iterate(), false));
		self::assertSame(1, $query->count());
		self::assertSame(2, $request->query($posts)->withoutScope('*')->count());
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

	public function testDeniedRootRollsBackOtherRootsInTheSameFlush(): void
	{
		$session = $this->runtime->forUser($this->user)->session($this->registry);
		$posts = $this->registry->getCollection('posts');
		$session->create(['title' => 'Allowed'], $posts);
		$session->create(['title' => 'Forbidden', 'owner' => 8], $posts);
		$this->assertDenied(fn () => $session->flush(), guest: false);
		self::assertSame([], $this->db->fetchAll('SELECT title FROM posts'));

		$session = $this->runtime->forUser($this->user)->session($this->registry);
		$session->create(['title' => 'First'], $posts);
		$session->create(['title' => 'Second'], $posts);
		self::assertTrue($session->flush());
		self::assertSame([['title' => 'First'], ['title' => 'Second']], $this->db->fetchAll('SELECT title FROM posts ORDER BY id'));
	}

	public function testCommandEnrichmentNormalizesArrayAndTrackedDtoWhenRetried(): void
	{
		$this->db->sql("INSERT INTO posts (title) VALUES ('Original')");
		$posts = $this->registry->getCollection('posts');
		$session = $this->runtime->forUser($this->user)->session($this->registry);
		$post = $session->query($posts)->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $post);
		$post->title = ' dto ';
		$session->update($post);
		$session->create(['title' => ' array '], $posts);
		$normalized = [];
		$session->forCollection($posts)->on(CommandHook::Enrich, static function (Command $command) use (&$normalized): void {
			$title = $command->values->get('title');
			self::assertIsString($title);
			$normalized[] = $title;
			$command->values->set('title', trim($title) . '!');
		});
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame(' dto ', $post->title);
		self::assertSame([['title' => 'Original']], $this->db->fetchAll('SELECT title FROM posts'));

		self::assertTrue($session->flush());
		self::assertSame([' dto ', ' array ', ' dto ', ' array '], $normalized);
		self::assertSame('dto!', $post->title);
		self::assertSame([['title' => 'dto!'], ['title' => 'array!']], $this->db->fetchAll('SELECT title FROM posts ORDER BY id'));
		self::assertTrue($session->flush());
		self::assertCount(4, $normalized);
	}

	public function testStandaloneCreateRelationOnlyPatchUpdateDeleteAndReload(): void
	{
		$runtime = $this->runtime->forUser($this->user);
		$key = $this->create($runtime, 'posts', ['title' => 'Root']);
		$session = $runtime->session($this->registry);
		$owner = $this->projection($runtime, 'posts', ['id', 'comments' => ['title']])
			->to(stdClass::class)->writable($session)->fetchOne($key);
		self::assertInstanceOf(stdClass::class, $owner);
		self::assertSame([], $owner->comments);
		$owner->comments[] = (object) ['title' => 'New'];
		$session->update($owner);
		self::assertTrue($session->flush());
		self::assertSame(['comments' => [['title' => 'New']]], $this->projection($this->runtime->forUser($this->user), 'posts', ['comments'])->fetchOne($key));

		// Reload distinguishes a missing row from a denied request.
		self::assertSame(['id' => 1, 'title' => 'Root'], $this->runtime->forUser($this->user)->query($this->registry->getCollection('posts'))->fetchOne($key));
		self::assertNull($this->runtime->forUser($this->other)->query($this->registry->getCollection('posts'))->fetchOne($key));
		$this->assertDenied(fn () => $this->runtime->forUser(null)->query($this->registry->getCollection('posts'))->fetchOne($key), guest: true);
		$this->assertDenied(fn () => $this->runtime->forUser($this->user)->query($this->registry->getCollection('comments'))->fetchOne(1), guest: false);

		// Explicit unreadable field still throws on reload when Action::Get is granted.
		$this->assertDenied(fn () => $this->projection($this->runtime->forUser($this->user), 'posts', ['owner'])->fetchOne($key), guest: false);

		// Scoped update and delete reject out-of-scope rows.
		$this->db->sql("INSERT INTO posts (title, owner, active) VALUES ('other', 8, 1)");
		$this->assertDenied(fn () => $this->update($this->runtime->forUser($this->user), 'posts', 2, ['title' => 'hacked']), guest: false);
		$this->assertDenied(fn () => $this->delete($this->runtime->forUser($this->user), 'posts', 2), guest: false);

		$this->update($this->runtime->forUser($this->user), 'posts', 1, ['title' => 'Changed']);
		self::assertSame(['id' => 1, 'title' => 'Changed'], $this->runtime->forUser($this->user)->query($this->registry->getCollection('posts'))->fetchOne(1));

		$this->delete($this->runtime->forUser($this->user), 'posts', 1);
		self::assertNull($this->runtime->forUser($this->user)->query($this->registry->getCollection('posts'))->fetchOne(1));
		self::assertSame([['title' => 'other']], $this->db->fetchAll('SELECT title FROM posts'));
	}

	public function testCommandEnrichmentPreservesCoveredAuthorization(): void
	{
		$runtime = $this->runtime->forUser($this->user);
		$this->assertDenied(fn () => $this->create($runtime, 'posts', [
			'title' => 'Forged',
			'active' => 1,
			'comments' => [['title' => 'Reply']],
		]), guest: false);

		$posts = $this->registry->getCollection('posts');
		$session = $runtime->session($this->registry);
		$session->forCollection($posts)->on(CommandHook::Enrich, static function (Command $command): void {
			$command->values->set('active', 1);
		});
		$created = $session->create(['title' => 'Hello', 'comments' => [['title' => 'Reply']]], $posts);
		self::assertTrue($session->flush());
		self::assertSame(
			['id' => 1, 'title' => 'Hello', 'comments' => [['title' => 'Reply']]],
			$this->projection($runtime, 'posts', ['*', 'comments'])->fetchOne($created->getKey()),
		);
	}

	public function testFlushRefusesAnOuterTransactionWithoutDisturbingCallerWork(): void
	{
		$this->db->transaction(function (): void {
			$this->db->sql("INSERT INTO posts (title, owner, active) VALUES ('caller', 7, 1)");

			try {
				$this->create($this->runtime->forUser($this->user), 'posts', ['title' => 'nested']);
				self::fail('Expected an active transaction to reject the flush.');
			} catch (LogicException $error) {
				self::assertStringContainsString('top-level transaction', $error->getMessage());
				self::assertTrue($this->db->connection()->isInTransaction());
				self::assertSame([['title' => 'caller']], $this->projection($this->runtime->forUser($this->user), 'posts', ['title'])->fetchAll());
			}
		});
		self::assertSame([['title' => 'caller']], $this->db->fetchAll('SELECT title FROM posts'));
	}

	public function testWithoutAuthorizationIsImmutablePreservesSchemaVisibilityAndScopes(): void
	{
		$trusted = $this->runtime->forUser($this->user)->withoutAuthorization();
		self::assertNotSame($this->runtime, $trusted);
		self::assertSame($trusted, $trusted->withoutAuthorization());

		$this->assertDenied(fn () => $this->runtime->forUser(null)->query($this->registry->getCollection('unconfigured'))->fetchAll(), guest: true);
		$this->create($trusted, 'unconfigured', ['title' => 'Trusted']);
		self::assertSame([['id' => 1, 'title' => 'Trusted']], $trusted->query($this->registry->getCollection('unconfigured'))->fetchAll());

		// The request runtime remains enforced.
		$this->assertDenied(fn () => $this->runtime->forUser($this->user)->query($this->registry->getCollection('unconfigured'))->fetchAll(), guest: false);

		// Trusted mode bypasses policy scopes & readableFields, but keeps explicit scopes, schema hidden on '*'.
		$this->db->sql("INSERT INTO posts (title, owner, active, secret) VALUES ('p1', 8, 1, 'top'), ('p2', 8, 0, 'off')");
		$rows = $trusted->query($this->registry->getCollection('posts'))->fetchAll();
		self::assertCount(1, $rows);
		self::assertSame('p1', $rows[0]['title']);
		self::assertArrayHasKey('owner', $rows[0]);
		self::assertArrayNotHasKey('secret', $rows[0]);
		// Explicit selection of schema-hidden field is allowed in trusted mode.
		self::assertSame(['secret' => 'top'], $this->projection($trusted, 'posts', ['secret'])->fetchOne(1));

		$session = $trusted->session($this->registry);
		$session->on(SyncHook::After, static fn () => throw new LogicException('Maintenance veto'));
		$session->create(['title' => 'Blocked'], $this->registry->getCollection('posts'));
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Maintenance veto');
		$session->flush();
	}

	public function testPerformRejectsStandardActionsAndUnclaimedPermissionsInTrustedSessions(): void
	{
		$this->db->sql("INSERT INTO posts (title) VALUES ('Protected')");
		$posts = $this->registry->getCollection('posts');
		$session = $this->runtime->session($this->registry);
		foreach ([Action::Delete, UnclaimedRepoPermission::Update] as $permission) {
			$this->assertDenied(fn () => $session->perform($posts, $permission, 1, ['title' => 'Changed']), guest: true);
		}
		self::assertTrue($session->flush());
		self::assertSame([['title' => 'Protected']], $this->db->fetchAll('SELECT title FROM posts'));
	}

	public function testEarlyAndBeforeCommitVetoesPreservePendingWrites(): void
	{
		$session = $this->runtime->forUser($this->user)->session($this->registry);
		$posts = $this->registry->getCollection('posts');
		$creation = $session->create(['title' => 'Pending', 'comments' => [['title' => 'Reply']]], $posts);
		$early = new RuntimeException('Draft veto');
		$late = new RuntimeException('Receipt veto');
		$attempt = 0;
		$session->on(SyncHook::After, function (array $changes) use (&$attempt, $early): void {
			self::assertCount(2, $changes);
			self::assertSame([], $this->db->fetchAll('SELECT title FROM posts'));
			if (++$attempt === 1) {
				throw $early;
			}
		});
		$session->on(ReportHook::BeforeCommit, function (array $outcomes) use (&$attempt, $late): void {
			self::assertCount(2, $outcomes);
			self::assertSame([['title' => 'Pending']], $this->db->fetchAll('SELECT title FROM posts'));
			self::assertSame([['post_id' => 1, 'title' => 'Reply']], $this->db->fetchAll('SELECT post_id, title FROM comments'));
			if ($attempt === 2) {
				throw $late;
			}
		});
		foreach ([$early, $late] as $veto) {
			try {
				$session->flush();
				self::fail('Expected the write veto.');
			} catch (RuntimeException $error) {
				self::assertSame($veto, $error, $error->getMessage());
			}
			self::assertSame([], $this->db->fetchAll('SELECT title FROM posts'));
			self::assertSame([], $this->db->fetchAll('SELECT title FROM comments'));
		}
		self::assertTrue($session->flush());
		self::assertSame(1, $creation->getKey()->getValue());
	}

	public function testDerivedWriteDoesNotReenterTheSourceHookAndRollsBackWithItsSource(): void
	{
		$session = $this->runtime->session($this->registry);
		$posts = $this->registry->getCollection('posts');
		$audit = $this->registry->getCollection('audit_entries');
		$events = [];
		$session->forCollection($posts)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($audit, &$events): void {
			self::assertTrue($outcome->applied());
			$events[] = 'posts';
			$after->schedule(ChangeSet::create(new Record($audit), causedBy: $outcome)->set('label', 'Created post'));
		});
		$session->forCollection($audit)->on(ExecutionHook::After, static function (Outcome $outcome) use (&$events): void {
			self::assertTrue($outcome->applied());
			$events[] = 'audit_entries';
		});
		$session->create(['title' => 'Audited'], $posts);
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame(['posts', 'audit_entries'], $events);
		self::assertSame([], $this->db->fetchAll('SELECT title FROM posts'));
		self::assertSame([], $this->db->fetchAll('SELECT label FROM audit_entries'));

		self::assertTrue($session->flush());
		self::assertSame(['posts', 'audit_entries', 'posts', 'audit_entries'], $events);
		self::assertSame([['title' => 'Audited']], $this->db->fetchAll('SELECT title FROM posts'));
		self::assertSame([['label' => 'Created post']], $this->db->fetchAll('SELECT label FROM audit_entries'));
		self::assertTrue($session->flush());
		self::assertCount(4, $events);
	}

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
	private function create(DataRuntime $runtime, string $name, array $data): Key
	{
		$session = $runtime->session($this->registry);
		$creation = $session->create($data, $this->registry->getCollection($name));
		self::assertTrue($session->flush());

		return $creation->getKey();
	}

	/** @param array<string, mixed> $data */
	private function update(DataRuntime $runtime, string $name, int|Key $id, array $data): void
	{
		$session = $runtime->session($this->registry);
		$collection = $this->registry->getCollection($name);
		$session->update($data, $collection)->identity($collection->getKey($id));
		$session->flush();
	}

	private function delete(DataRuntime $runtime, string $name, int $id): void
	{
		$session = $runtime->session($this->registry);
		$session->delete($session->identify($this->registry->getCollection($name), $id));
		$session->flush();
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

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		$owner = $user instanceof RepoUser ? ($user->id === 99 ? 7 : $user->id) : null;

		return new Scope('owner', static fn (FieldSourceInterface $s) => x()->eq($s->field('owner'), $owner));
	}

	public function readableFields(OperationContext $operation): array
	{
		return ['title'];
	}

	public function writableFields(OperationContext $operation): array
	{
		return $operation->parent !== null && $operation->operation === Action::Create
			? ['title', 'post_id']
			: $this->readableFields($operation);
	}
}

final class RepoPostPolicy extends RepoCommentPolicy
{
	public int $listCalls = 0;

	public function before(OperationContext $operation): ?bool
	{
		return $operation->user === null ? false : null;
	}

	public function list(OperationContext $operation): bool
	{
		++$this->listCalls;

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

enum UnclaimedRepoPermission
{
	case Update;
}
