<?php

declare(strict_types=1);

namespace Tests\ON\Data\Repository;

use Closure;
use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Exception\PersistenceException;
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
use ON\Data\Repository\AuthorizedSelection;
use ON\Data\Repository\CollectionWriter;
use ON\Data\Repository\QueryScopePlanner;
use ON\Data\Repository\RepositoryManager;
use ON\Data\Repository\WriteGraph;
use ON\Data\Repository\WriteValidatorInterface;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\SimpleServiceResolver;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use Throwable;
use UnitEnum;

#[RequiresPhpExtension('pdo_sqlite')]
final class RepositoryManagerTest extends TestCase
{
	private SqliteMemoryHarness $db;
	private Registry $registry;
	private SimpleServiceResolver $services;
	private RepoHookLog $log;
	private RepoPublishingBehavior $publishing;
	private RepositoryManager $repository;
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
		$this->repository = RepositoryManager::fromRuntime($this->registry, $this->db->database, $this->services);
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
		], $this->repository->list('posts', ['*', 'comments' => ['*']], $this->user));
		self::assertNull($this->repository->get('posts', 2, user: $this->user));
		self::assertSame(['comments' => [['title' => 'public']]], $this->repository->get('posts', 1, ['comments'], $this->user));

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
		$this->repository->list('posts', ['title'], $this->user);
		self::assertSame($this->registry, $seenRegistry);
		self::assertSame($posts, $seenCollection);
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

		$rows = $this->repository->getReader()->run(
			new OperationContext($posts, Action::List, $this->user, fields: ['id']),
			static function (SelectQuery $query, AuthorizedSelection $selection): array {
				$selection->select($query);
				$query->where(x()->exists($query->relatedQuery($query->relation('comments'))));

				return $query->fetchAll();
			},
			additionalCollections: WriteGraph::collectionsForRelation($comments),
		);
		self::assertSame([['id' => 3]], $rows);
	}

	public function testDeniedActionsFieldsUncoveredRelationsAndChildVeto(): void
	{
		$this->assertDenied(fn () => $this->repository->list('unconfigured'), guest: true);
		$this->assertDenied(fn () => $this->repository->list('posts'), guest: true);
		$this->assertDenied(fn () => $this->repository->list('comments', user: $this->user), guest: false);
		$this->assertDenied(fn () => $this->repository->get('posts', 1, ['owner'], $this->user), guest: false);
		$this->assertDenied(fn () => $this->repository->get('posts', 1, ['secret'], $this->user), guest: false);
		$this->assertDenied(fn () => $this->repository->list('posts', ['comments' => ['owner']], $this->user), guest: false);
		$this->assertDenied(fn () => $this->repository->list('posts', ['otherComments'], $this->user), guest: false);
		$this->assertDenied(fn () => $this->repository->create('posts', ['owner' => 8], $this->user), guest: false);
		$this->assertDenied(fn () => $this->repository->create('posts', ['comments' => [['owner' => 8]]], $this->user), guest: false);
		$this->assertDenied(fn () => $this->repository->create('posts', ['otherComments' => [['title' => 'x']]], $this->user), guest: false);

		// Child before() veto blocks even when parent covers() the relation.
		$vetoedUser = new RepoUser(99);
		$this->assertDenied(fn () => $this->repository->list('posts', ['comments' => ['title']], $vetoedUser), guest: false);
		$this->assertDenied(fn () => $this->repository->create('posts', [
			'title' => 'OK',
			'comments' => [['title' => 'Vetoed']],
		], $vetoedUser), guest: false);

		self::assertSame([], $this->repository->list('open'));
	}

	public function testMembershipScopesAndToOneScopesPreserveParents(): void
	{
		$this->db->exec("INSERT INTO posts (title, owner, active) VALUES ('shown', 7, 1), ('private', 8, 1)");
		$this->db->exec("INSERT INTO open (title, post_id) VALUES ('first', 1), ('second', 2)");
		$this->db->exec('INSERT INTO membership (post_id, open_id, active, owner) VALUES (1, 1, 1, 7), (1, 2, 0, 7)');

		self::assertSame(
			[['items' => [['title' => 'first']]]],
			$this->repository->list('posts', ['items' => ['title']], $this->user),
		);
		self::assertSame(
			[['post' => ['title' => 'shown']], ['post' => null]],
			$this->repository->list('open', ['post' => ['title']], $this->user),
		);
	}

	public function testWildcardWithNoReadableScalarsDoesNotExposeDefaultFields(): void
	{
		$this->db->exec("INSERT INTO restricted (title) VALUES ('secret')");
		self::assertSame([[]], $this->repository->list('restricted'));
		$this->assertDenied(fn () => $this->repository->list('restricted', ['id']), guest: true);
	}

	public function testStandaloneCreateRelationOnlyPatchUpdateDeleteAndReload(): void
	{
		$result = $this->repository->create('posts', ['title' => 'Root'], $this->user);
		self::assertInstanceOf(FlushResult::class, $result);
		$key = $result->getExecutedWrites()[0]->getKey();

		$this->repository->update('posts', $key, ['comments' => [['title' => 'New']]], $this->user);
		self::assertSame(['comments' => [['title' => 'New']]], $this->repository->get('posts', $key, ['comments'], $this->user));

		// Authorized reload succeeds for owner and returns null for out-of-scope user or write-only user.
		self::assertSame(['id' => 1, 'title' => 'Root'], $this->repository->reload('posts', $key, ['*'], $this->user));
		self::assertNull($this->repository->reload('posts', $key, ['*'], $this->other));
		self::assertNull($this->repository->reload('posts', $key, ['*'], null));
		self::assertNull($this->repository->reload('comments', 1, ['*'], $this->user));

		// Explicit unreadable field still throws on reload when Action::Get is granted.
		$this->assertDenied(fn () => $this->repository->reload('posts', $key, ['owner'], $this->user), guest: false);

		// Scoped update and delete reject out-of-scope rows.
		$this->db->exec("INSERT INTO posts (title, owner, active) VALUES ('other', 8, 1)");
		$this->assertDenied(fn () => $this->repository->update('posts', 2, ['title' => 'hacked'], $this->user), guest: false);
		$this->assertDenied(fn () => $this->repository->delete('posts', 2, $this->user), guest: false);

		$this->repository->update('posts', 1, ['title' => 'Changed'], $this->user);
		self::assertSame(['id' => 1, 'title' => 'Changed'], $this->repository->get('posts', 1, user: $this->user));

		$this->repository->delete('posts', 1, $this->user);
		self::assertNull($this->repository->get('posts', 1, user: $this->user));
		self::assertSame(['other'], $this->pdo()->query('SELECT title FROM posts')->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testGraphMiddlewareOrderSingleFlushAndBehaviorMutatedDataPreservesCoveredAuthorization(): void
	{
		$this->assertDenied(fn () => $this->repository->create('posts', [
			'title' => 'Forged',
			'active' => 1,
			'comments' => [['title' => 'Reply']],
		], $this->user), guest: false);

		$this->publishing->injectActive = true;
		$result = $this->repository->create('posts', [
			'title' => 'Hello',
			'comments' => [['title' => 'Reply']],
		], $this->user);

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
			$this->repository->get('posts', 1, ['*', 'comments'], $this->user),
		);
	}

	public function testFlushRefusesAnOuterTransactionWithoutDisturbingCallerWork(): void
	{
		$pdo = $this->pdo();
		$pdo->beginTransaction();
		$pdo->exec("INSERT INTO posts (title, owner, active) VALUES ('caller', 7, 1)");

		try {
			$this->repository->create('posts', ['title' => 'nested'], $this->user);
			self::fail('Expected an active transaction to reject the flush.');
		} catch (PersistenceException $error) {
			self::assertStringContainsString('outermost', $error->getMessage());
			self::assertTrue($pdo->inTransaction());
			self::assertSame([['title' => 'caller']], $this->repository->list('posts', ['title'], $this->user));
		} finally {
			$pdo->rollBack();
		}
	}

	public function testWithoutAuthorizationIsImmutablePreservesBehaviorsSchemaVisibilityAndGuards(): void
	{
		$trusted = $this->repository->withoutAuthorization();
		self::assertNotSame($this->repository, $trusted);
		self::assertSame($trusted, $trusted->withoutAuthorization());

		$this->assertDenied(fn () => $this->repository->list('unconfigured'), guest: true);
		$trusted->create('unconfigured', ['title' => 'Trusted']);
		self::assertSame([['id' => 1, 'title' => 'Trusted']], $trusted->list('unconfigured'));

		// Original manager remains enforced.
		$this->assertDenied(fn () => $this->repository->list('unconfigured', user: $this->user), guest: false);

		// Trusted mode bypasses policy scopes & readableFields, but keeps behavior scopes, schema hidden on '*', and behavior guards.
		$this->db->exec("INSERT INTO posts (title, owner, active, secret) VALUES ('p1', 8, 1, 'top'), ('p2', 8, 0, 'off')");
		$rows = $trusted->list('posts', ['*'], $this->user);
		self::assertCount(1, $rows);
		self::assertSame('p1', $rows[0]['title']);
		self::assertArrayHasKey('owner', $rows[0]);
		self::assertArrayNotHasKey('secret', $rows[0]);
		// Explicit selection of schema-hidden field is allowed in trusted mode.
		self::assertSame(['secret' => 'top'], $trusted->get('posts', 1, ['secret'], $this->user));

		// Policy-independent behavior guard still runs even in withoutAuthorization() mode!
		$this->publishing->requireHardGuard = true;
		$this->assertDenied(fn () => $trusted->create('posts', ['title' => 'BlockedByBehavior'], $this->other), guest: false);
	}

	public function testPerformTranslatesPermissionsAndEnforcesClaimAndArgumentGuards(): void
	{
		$this->db->exec("INSERT INTO posts (title, owner, active) VALUES ('Live', 7, 1), ('Inactive', 7, 0)");

		self::assertSame(
			[['title' => 'Inactive']],
			$this->repository->perform('posts', RepoPermission::ViewInactive, $this->user, fields: ['title']),
		);

		$this->repository->perform('posts', RepoPermission::Activate, $this->user, key: 2);
		self::assertSame(['id' => 2, 'title' => 'Inactive'], $this->repository->get('posts', 2, user: $this->user));

		// Raw Action or unclaimed permissions are denied even under withoutAuthorization().
		$trusted = $this->repository->withoutAuthorization();
		$this->assertDenied(fn () => $trusted->perform('posts', Action::Delete, $this->user, key: 1), guest: false);
		$this->assertDenied(fn () => $trusted->perform('posts', RepoPermission::Unclaimed, $this->user), guest: false);
		$this->assertDenied(fn () => $trusted->perform('unconfigured', RepoPermission::ViewInactive, $this->user), guest: false);

		// Invalid key/selection arguments fail with InvalidArgumentException.
		try {
			$this->repository->perform('posts', RepoPermission::ViewInactive, $this->user, key: 1);
			self::fail('Expected invalid key rejection.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('ViewInactive', $error->getMessage());
		}

		try {
			$this->repository->perform('posts', RepoPermission::Activate, $this->user, key: 1, fields: ['title']);
			self::fail('Expected invalid fields rejection.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Activate', $error->getMessage());
		}

		// Translated update permission that supplies no write data throws LogicException.
		try {
			$trusted->perform('posts', RepoPermission::EmptyUpdate, $this->user, key: 1);
			self::fail('Expected empty translated update failure.');
		} catch (LogicException $error) {
			self::assertStringContainsString('EmptyUpdate', $error->getMessage());
		}
	}

	public function testOptionalWriteValidatorPreservesReceiptOnlyRepositoryDefaultAndSupportsEarlyDraftValidation(): void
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

		$repoWithValidator = RepositoryManager::fromRuntime($this->registry, $this->db->database, $this->services, validator: $validator);

		// RepositoryManager default is receipt-only (validateDraft: false).
		$validator->failOnCommentId2 = true;

		try {
			$repoWithValidator->create('posts', [
				'title' => 'Will Rollback',
				'comments' => [['title' => 'First'], ['title' => 'Second']],
			], $this->user);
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

		// CollectionWriter::flush(validateDraft: true) runs draft validation AFTER behavior transforms and BEFORE SQL.
		$validator->failOnCommentId2 = false;
		$validator->failDraft = true;
		$this->log->calls = [];

		$posts = $this->registry->getCollection('posts');
		self::assertInstanceOf(CollectionInterface::class, $posts);
		$context = new OperationContext($posts, Action::Create, $this->user, data: ['title' => 'Early']);
		$session = $this->db->database->session();
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));
		$earlyRow = (object) ['title' => 'Early'];
		$session->create($earlyRow, $schema);

		$writer = $repoWithValidator->getWriter();

		try {
			$plan = $repoWithValidator->getScopePlanner()->planForWrite(ScopeSet::empty(), $context);
			$writer->flush($session, $plan, validateDraft: true);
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

		$result = $this->repository->create('posts', ['title' => 'Audited'], $this->user);
		self::assertCount(2, $result->getExecutedWrites());
		self::assertSame(1, $this->publishing->transformCalls);
		self::assertSame(['post:Audited'], $this->pdo()->query('SELECT label FROM audit_entries')->fetchAll(PDO::FETCH_COLUMN));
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
