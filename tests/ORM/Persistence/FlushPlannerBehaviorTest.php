<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use DateTimeImmutable;
use ON\Data\Behavior\Behavior;
use ON\Data\Behavior\Clock;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\ChangeSet;
use ON\Data\ORM\Persistence\FlushPlan;
use ON\Data\ORM\Persistence\FlushPlanner;
use ON\Data\ORM\Persistence\FlushPlanTransformerInterface;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\RecordLifecycle;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\SimpleServiceResolver;
use PDO;
use PHPUnit\Framework\TestCase;
use stdClass;
use function ON\Data\Query\x;

final class FlushPlannerBehaviorTest extends TestCase
{
	public function testPatchArrayAndDtoProduceEquivalentAuthorizedOperations(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL, tenant_id INTEGER NOT NULL)');
		$pdo->exec("INSERT INTO posts VALUES (1, 'Original', 7), (2, 'Original', 7)");

		$definitions = new Definitions();
		$postsDef = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('tenant_id', 'int')->end();

		$authorized = [];
		$policy = new class ($authorized) extends AbstractPolicy {
			/** @param list<array{action: Action, data: array<string, mixed>}> $log */
			public function __construct(private array &$log)
			{
			}

			public function update(OperationContext $context): bool
			{
				$this->log[] = ['action' => $context->operation, 'data' => $context->data];

				return true;
			}

			public function scope(mixed $user, ScopeContext $scope): ?Scope
			{
				return new Scope('tenant', static fn (FieldSourceInterface $row) => x()->eq($row->field('tenant_id'), 7), required: true);
			}
		};
		$postsDef->policy($policy::class);
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');

		$services = new SimpleServiceResolver([$policy::class => $policy]);
		$runtime = (new SqlRuntimeFactory())->create($pdo)->withServices($services)->forUser(['id' => 1]);

		// Path 1: PATCH array
		$session1 = $runtime->session();
		$session1->update(['id' => 1, 'title' => 'Updated'], $posts);
		$result1 = $session1->flush();

		// Path 2: DTO object
		$dto = new stdClass();
		$dto->id = 2;
		$dto->title = 'Updated';
		$q = $runtime->withoutAuthorization()->query($posts);
		$schema = $q->select($q->field('id'), $q->field('title'))->projection();
		$session2 = $runtime->session();
		$session2->update($dto, $schema);
		$result2 = $session2->flush();

		self::assertCount(2, $authorized);
		self::assertSame($authorized[0], $authorized[1]);
		self::assertSame(Action::Update, $authorized[0]['action']);
		self::assertSame(['title' => 'Updated'], $authorized[0]['data']);

		self::assertCount(1, $result1->getExecutedWrites());
		self::assertCount(1, $result2->getExecutedWrites());
		self::assertSame('Updated', $pdo->query('SELECT title FROM posts WHERE id = 1')->fetchColumn());
		self::assertSame('Updated', $pdo->query('SELECT title FROM posts WHERE id = 2')->fetchColumn());
	}

	public function testM2mChangeEmitsNoOwnerWriteByDefaultAndExternalBehaviorCanObserveAndContribute(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL, touched INTEGER NOT NULL DEFAULT 0)');
		$pdo->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$pdo->exec('CREATE TABLE post_tags (post_id INTEGER NOT NULL, tag_id INTEGER NOT NULL, PRIMARY KEY (post_id, tag_id))');
		$pdo->exec("INSERT INTO posts VALUES (1, 'Hello', 0)");
		$pdo->exec("INSERT INTO tags VALUES (10, 'php'), (11, 'orm')");

		// 1. Without owner-touching behavior: M2M attach emits ONLY pivot insert (no owner write).
		$definitions1 = $this->m2mDefinitions();
		$registry1 = $definitions1->build();
		$runtime1 = (new SqlRuntimeFactory())->create($pdo);
		$session1 = $runtime1->session();
		$post1 = $session1->identify($registry1->getCollection('posts'), 1);
		$tag10 = $session1->identify($registry1->getCollection('tags'), 10);
		$session1->relation($post1, 'tags')->attach($tag10);
		$result1 = $session1->flush();

		self::assertCount(1, $result1->getExecutedWrites());
		self::assertSame('post_tags', $result1->getExecutedWrites()[0]->collection->getName());
		self::assertSame(0, (int) $pdo->query('SELECT touched FROM posts WHERE id = 1')->fetchColumn());

		// 2. With external behavior using planOperation(): observes M2M-only logical operation and adds owner write.
		$observedOwners = [];
		$touchOnRelation = new class ($observedOwners) extends Behavior {
			/** @param list<string> $observed */
			public function __construct(private array &$observed)
			{
			}

			public function planOperation(FlushPlan $plan, RecordSnapshot $record, OperationContext $context, array $options): void
			{
				foreach ($plan->getChangeSet()->getRelationChanges() as $change) {
					if ($change->getOwner() === $record) {
						$this->observed[] = $change->getRelationName();
						$plan->add(RowEffect::update($record, ['touched' => 1], origin: 'behavior:touch'));
					}
				}
			}
		};

		$definitions2 = $this->m2mDefinitions();
		$definitions2->getCollection('posts')->use($touchOnRelation::class);
		$services = new SimpleServiceResolver([$touchOnRelation::class => $touchOnRelation]);
		$registry2 = $definitions2->build($services);
		$runtime2 = (new SqlRuntimeFactory())->create($pdo)->withServices($services);

		$session2 = $runtime2->session();
		$post2 = $session2->identify($registry2->getCollection('posts'), 1);
		$tag11 = $session2->identify($registry2->getCollection('tags'), 11);
		$session2->relation($post2, 'tags')->attach($tag11);
		$result2 = $session2->flush();

		self::assertSame(['tags'], $observedOwners);
		self::assertCount(2, $result2->getExecutedWrites());
		self::assertSame(1, (int) $pdo->query('SELECT touched FROM posts WHERE id = 1')->fetchColumn());
		self::assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM post_tags WHERE post_id = 1')->fetchColumn());
	}

	public function testSoftDeleteTranslatesLogicalDeleteToUpdatePreservingMandatoryPolicyConditions(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT NOT NULL, deleted_at TEXT)');
		$pdo->exec("INSERT INTO posts VALUES (1, 'Keep', NULL)");

		$definitions = new Definitions();
		$postsDef = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->use(SoftDeletes::class);

		$authorizedActions = [];
		$policy = new class ($authorizedActions) extends AbstractPolicy {
			/** @param list<Action> $actions */
			public function __construct(private array &$actions)
			{
			}

			public function delete(OperationContext $context): bool
			{
				$this->actions[] = $context->operation;

				return true;
			}
		};
		$postsDef->policy($policy::class);

		$clock = new class () extends Clock {
			public function now(): DateTimeImmutable
			{
				return new DateTimeImmutable('2026-12-21T12:00:00Z');
			}
		};
		$services = new SimpleServiceResolver([
			Clock::class => $clock,
			SoftDeletes::class => new SoftDeletes($clock),
			$policy::class => $policy,
		]);
		$registry = $definitions->build($services);
		$posts = $registry->getCollection('posts');
		$runtime = (new SqlRuntimeFactory())->create($pdo)->withServices($services)->forUser(['id' => 1]);

		$session = $runtime->session();
		$post = $session->identify($posts, 1);
		$session->remove($post);
		$result = $session->flush();

		self::assertSame([Action::Delete], $authorizedActions);
		self::assertCount(1, $result->getExecutedWrites());
		self::assertSame(RowEffectOperation::Update, $result->getExecutedWrites()[0]->operation);
		self::assertTrue($result->getExecutedWrites()[0]->removesRecord);
		self::assertSame('2026-12-21 12:00:00', $pdo->query('SELECT deleted_at FROM posts WHERE id = 1')->fetchColumn());
	}

	public function testNewParentAndChildAttachedViaRelationBuilderUseGeneratedKey(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE authors (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, author_id INTEGER NOT NULL REFERENCES authors(id), title TEXT NOT NULL)');

		$definitions = new Definitions();
		$authorsDef = $definitions->collection('authors')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('author_id', 'int')->end()
			->field('title', 'string')->end();
		$authorsDef->hasMany('posts', 'posts')->innerKey('id')->outerKey('author_id');
		$registry = $definitions->build();
		$authors = $registry->getCollection('authors');
		$posts = $registry->getCollection('posts');

		$runtime = (new SqlRuntimeFactory())->create($pdo);
		$session = $runtime->session();

		$author = $session->create(['name' => 'Ada'], $authors);
		$session->relation($author, 'posts')->attach(
			$session->create(['title' => 'Notes'], $posts),
		);
		$result = $session->flush();

		self::assertCount(2, $result->getExecutedWrites());
		self::assertSame('authors', $result->getExecutedWrites()[0]->collection->getName());
		self::assertSame('posts', $result->getExecutedWrites()[1]->collection->getName());
		$authorId = (int) $pdo->query('SELECT id FROM authors')->fetchColumn();
		$postRow = $pdo->query('SELECT author_id, title FROM posts')->fetch(PDO::FETCH_ASSOC);
		self::assertSame($authorId, (int) $postRow['author_id']);
		self::assertSame('Notes', $postRow['title']);
	}

	public function testPostTransformConsolidatesUnorderedContributionsAndPreservesOrderedDistinctWrites(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('updated_at', 'string')->nullable(true)->end()
			->field('updated_by', 'int')->nullable(true)->end();
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');

		$post = new RecordSnapshot(
			$posts,
			$posts->getKey(1),
			$posts->getKey(1)->getHash(),
			RecordLifecycle::DIRTY,
			['id' => 1, 'title' => 'Old', 'updated_at' => null, 'updated_by' => null],
			['id' => 1, 'title' => 'New', 'updated_at' => null, 'updated_by' => null],
		);

		// 1. Two independent unordered behavior contributions on the same row consolidate into ONE update.
		$consolidated = (new FlushPlanner())->plan(
			new ChangeSet([$post]),
			new class ($post) implements FlushPlanTransformerInterface {
				public function __construct(private readonly RecordSnapshot $post)
				{
				}

				public function transform(FlushPlan $plan): void
				{
					$plan->add(RowEffect::update($this->post, ['updated_at' => '2026-12-21'], origin: 'behavior:timestamps'));
					$plan->add(RowEffect::update($this->post, ['updated_by' => 42], origin: 'behavior:blameable'));
				}
			},
		);

		self::assertTrue($consolidated->isSealed());
		self::assertCount(1, $consolidated->getWrites());
		$only = $consolidated->getWrites()[0];
		self::assertSame(['title' => 'New', 'updated_at' => '2026-12-21', 'updated_by' => 42], $only->values);
		self::assertSame('behavior:timestamps', $only->fieldOrigins['updated_at']);
		self::assertSame('behavior:blameable', $only->fieldOrigins['updated_by']);

		// 2. Two explicitly ordered writes on the same row keep distinct identities and order.
		$distinct = (new FlushPlanner())->plan(
			new ChangeSet([$post]),
			new class ($post) implements FlushPlanTransformerInterface {
				public function __construct(private readonly RecordSnapshot $post)
				{
				}

				public function transform(FlushPlan $plan): void
				{
					$firstId = array_key_first($plan->getWrites());
					assert(is_int($firstId));
					$plan->add(RowEffect::update($this->post, ['title' => 'Final'], after: [$firstId], origin: 'behavior:finalize'));
				}
			},
		);

		self::assertCount(2, $distinct->getWrites());
		self::assertSame(['title' => 'New'], $distinct->getWrites()[0]->values);
		self::assertSame(['title' => 'Final'], $distinct->getWrites()[1]->values);

		// 3. Sealed plan rejects post-seal mutation.
		$this->expectException(StateException::class);
		$this->expectExceptionMessage('Cannot modify a sealed FlushPlan.');
		$distinct->add(RowEffect::update($post, ['title' => 'Too late']));
	}

	public function testTransitivelyOrderedWritesOnSameRowExecuteInOrderAndReconcileLastValue(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$pdo->exec("INSERT INTO posts (id, title) VALUES (1, 'initial')");

		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');

		$runtime = (new SqlRuntimeFactory())->create($pdo);
		$session = $runtime->session();

		$q = $runtime->query($posts);
		$post = $q->select($q->field('id'), $q->field('title'))->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $post);
		$post->title = 'first';

		$transformer = new class () implements FlushPlanTransformerInterface {
			public function transform(FlushPlan $plan): void
			{
				foreach ($plan as $id => $write) {
					if ($write->operation === RowEffectOperation::Update && $write->record !== null) {
						$b = $plan->add(RowEffect::insert($write->collection, ['title' => 'middle'])->after($id));
						$plan->add(RowEffect::update($write->record, ['title' => 'last'])->after($b));
					}
				}
			}
		};

		$result = $session->flush(transformer: $transformer);

		$writes = $result->getExecutedWrites();
		self::assertCount(3, $writes);
		self::assertSame(RowEffectOperation::Update, $writes[0]->operation);
		self::assertSame(['title' => 'first'], $writes[0]->values);
		self::assertSame(RowEffectOperation::Insert, $writes[1]->operation);
		self::assertSame('middle', $writes[1]->values['title']);
		self::assertSame(RowEffectOperation::Update, $writes[2]->operation);
		self::assertSame(['title' => 'last'], $writes[2]->values);

		self::assertSame('last', $pdo->query('SELECT title FROM posts WHERE id = 1')->fetchColumn());
		self::assertSame('middle', $pdo->query('SELECT title FROM posts WHERE id != 1')->fetchColumn());
		self::assertSame('last', $post->title);
	}

	public function testPlanIntegrityRejectsWriteReferencingRemovedRecord(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('name', 'string')->end();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('author_id', 'int')->end()->field('title', 'string')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');

		$author = new RecordSnapshot($users, $users->getKey(7), $users->getKey(7)->getHash(), RecordLifecycle::REMOVED, ['id' => 7, 'name' => 'Ada'], ['id' => 7, 'name' => 'Ada']);
		$post = RecordSnapshot::new($posts, ['id' => 10, 'author_id' => $author->getValueRef('id'), 'title' => 'Hi']);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('is marked for deletion while another relation writes to it');

		(new FlushPlanner())->plan(new ChangeSet([$author, $post]));
	}

	public function testPlanIntegrityRejectsMissingNonGeneratedSourceFieldOnExistingRecord(): void
	{
		$definitions = new Definitions();
		$usersDef = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('code', 'string')->nullable(true)->end();
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->field('user_code', 'string')->end();
		$usersDef->hasOne('profile', 'profiles')->innerKey('code')->outerKey('user_code');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$profiles = $registry->getCollection('profiles');

		$owner = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$profile = RecordSnapshot::clean($profiles->getKey(9), ['id' => 9, 'user_code' => null]);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("missing required key field 'code'");

		(new FlushPlanner())->plan(new ChangeSet(
			[],
			[new ToOneRelationChange($owner, 'profile', null, $profile, RelationLoadKnowledge::Full)],
			[$owner, $profile],
		));
	}

	private function m2mDefinitions(): Definitions
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('touched', 'int')->end();
		$definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$definitions->collection('post_tags')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$posts->manyToMany('tags', 'tags')
			->innerKey('id')->outerKey('id')
			->through('post_tags')
				->innerKey('post_id')
				->outerKey('tag_id')
				->end();

		return $definitions;
	}
}
