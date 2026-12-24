<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use DomainException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Action;
use ON\Data\Operation\Execution;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\BeforeExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use WeakMap;

#[RequiresPhpExtension('pdo_sqlite')]
final class PreviousRowsTest extends TestCase
{
	private PreviousRowsPdo $pdo;
	private Database $database;
	private PreviousRowsUser $user;
	private Execution $execution;

	protected function setUp(): void
	{
		$this->pdo = new PreviousRowsPdo('sqlite::memory:');
		$this->database = Database::fromPdo($this->pdo, 'app_');
		$this->user = new PreviousRowsUser();
		$this->execution = new Execution(new SimpleServiceResolver(), user: $this->user, authorize: true);
	}

	public function testReadsLogicalFieldsAndCompositeIdentityWithoutHydratingTheRecord(): void
	{
		$this->pdo->exec("CREATE TABLE app_lines (order_id INTEGER, seq INTEGER, caption TEXT, PRIMARY KEY (order_id, seq));
			INSERT INTO app_lines VALUES (4, 1, 'old'), (4, 2, 'other'), (5, 1, 'unrelated')");
		$definitions = new Definitions();
		$lines = $definitions->collection('lines')->primaryKey('orderId', 'position');
		$lines->field('orderId', 'int')->column('order_id');
		$lines->field('position', 'int')->column('seq');
		$lines->field('label', 'string')->column('caption');
		$registry = $definitions->build();
		$lines = $registry->getCollection('lines');
		$session = new Session($this->database, $registry);

		$session->on(CommandHook::BeforeExecute, function (Command $command, BeforeExecution $before): void {
			self::assertTrue($command->isFrozen());
			self::assertTrue($this->pdo->inTransaction());
			self::assertSame([], $this->pdo->statements);
			self::assertSame([['orderId' => 4, 'position' => 1]], $before->previousRows());
			self::assertSame([['orderId' => 4, 'position' => 1, 'label' => 'old']], $before->previousRows('label'));
			self::assertSame(['SELECT', 'SELECT'], $this->pdo->statements);
			self::assertSame(['orderId' => 4, 'position' => 1], $command->record()?->fields());
		});

		$session->update(['orderId' => 4, 'position' => 1, 'label' => 'changed'], $lines);
		self::assertTrue($session->flush());
		self::assertSame(['SELECT', 'SELECT', 'UPDATE', 'SELECT'], $this->pdo->statements);
		self::assertSame(['changed', 'other', 'unrelated'], $this->pdo->query(
			'SELECT caption FROM app_lines ORDER BY order_id, seq',
		)->fetchAll(PDO::FETCH_COLUMN));
	}

	public function testInsertHasNoPreviousRows(): void
	{
		$registry = $this->imageRegistry();
		$session = new Session($this->database, $registry);
		$session->on(CommandHook::BeforeExecute, static function (Command $command, BeforeExecution $before): void {
			self::assertSame(ChangeOperation::Create, $command->kind);
			$before->previousRows();
		});
		$session->create(['id' => 13, 'newsId' => 1, 'label' => 'new'], $registry->getCollection('images'));

		try {
			$session->flush();
			self::fail('Expected inspection of an INSERT to fail.');
		} catch (LogicException $exception) {
			self::assertStringContainsString('UPDATE or DELETE', $exception->getMessage());
		}
		self::assertSame([], $this->pdo->statements);
		self::assertSame(3, $this->pdo->query('SELECT COUNT(*) FROM app_images')->fetchColumn());
	}

	/** @return iterable<string, array{bool, bool, list<string>, list<string>}> */
	public static function inspectionPermissions(): iterable
	{
		yield 'authorized inspection' => [true, true, ['*'], ['SELECT', 'SELECT', 'DELETE']];
		yield 'no inspection and no list permission' => [false, false, [], ['DELETE']];
		yield 'list denied' => [true, false, ['*'], []];
		yield 'field denied' => [true, true, ['id'], []];
	}

	/**
	 * @param list<string> $readableFields
	 * @param list<string> $statements
	 */
	#[DataProvider('inspectionPermissions')]
	public function testInspectionRequiresReadPermissionAndUsesTheFinalWriteScope(
		bool $inspect,
		bool $canList,
		array $readableFields,
		array $statements,
	): void {
		$registry = $this->imageRegistry();
		$this->user->newsScope = 1;
		$this->user->canList = $canList;
		$this->user->readableFields = $readableFields;
		$session = new Session($this->database, $registry, execution: $this->execution);
		$session->on(CommandHook::Enrich, static function (Command $command): void {
			$command->where($command->field('id')->neq(10));
		});
		$seen = null;
		$session->on(CommandHook::BeforeExecute, static function (Command $command, BeforeExecution $before) use ($inspect, &$seen): void {
			if ($inspect) {
				$seen = $before->previousRows('label');
			}
		});
		$session->bulk($registry->getCollection('images'))->all()->delete();

		$denied = $statements === [];
		if ($denied) {
			try {
				$session->flush();
				self::fail('Expected inspection to be denied before any SQL.');
			} catch (AccessDeniedException $exception) {
				self::assertFalse($exception->isGuest());
			}
		} else {
			self::assertTrue($session->flush());
		}
		self::assertSame($inspect && ! $denied ? [['id' => 11, 'label' => 'b']] : null, $seen);
		self::assertSame($statements, $this->pdo->statements);
		self::assertSame($denied ? [10, 11, 12] : [10, 12], $this->pdo->query(
			'SELECT id FROM app_images ORDER BY id',
		)->fetchAll(PDO::FETCH_COLUMN));
	}

	/** @return iterable<string, array{bool, ChangeOperation, Action, string}> */
	public static function removalModes(): iterable
	{
		yield 'exclusive children are deleted' => [true, ChangeOperation::Delete, Action::Delete, 'DELETE'];
		yield 'nullable foreign keys are cleared' => [false, ChangeOperation::Update, Action::Update, 'UPDATE'];
	}

	#[DataProvider('removalModes')]
	public function testDetachRemovesOnlyTheSelectedChildren(
		bool $exclusive,
		ChangeOperation $operation,
		Action $permission,
		string $statement,
	): void {
		$registry = $this->imageRegistry($exclusive);
		$news = $registry->getCollection('news');
		$this->user->allowCollectiveWrites = false;
		$session = new Session($this->database, $registry, execution: $this->execution);
		$selection = $session->loadRelation($news->getRelation('images'), [1]);
		$keys = array_map(static fn (Record $record) => $record->get('id'), $selection);
		sort($keys);
		self::assertSame([10, 11], $keys);

		$session->forCollection('images')->on(CommandHook::BeforeExecute, static function (Command $command) use ($operation): void {
			self::assertSame($operation, $command->kind);
		});
		$session->relation($session->identify($news, 1), 'images')->detach(...$selection);
		$this->pdo->exec("INSERT INTO app_images VALUES (13, 1, 'late')");
		$this->pdo->statements = [];
		self::assertTrue($session->flush());
		self::assertSame($exclusive ? [$statement] : [$statement, 'SELECT'], array_values(array_unique($this->pdo->statements)));

		$authorizedKeys = [];
		foreach ($this->user->writes as $context) {
			self::assertSame($permission, $context->operation);
			self::assertNotNull($context->key);
			$authorizedKeys[] = $context->key->getValues()['id'];
		}
		self::assertEqualsCanonicalizing([10, 11], array_values(array_unique($authorizedKeys)));
		self::assertSame([13], $this->ownerImageIds());
		self::assertSame($exclusive ? [12, 13] : [10, 11, 12, 13], $this->pdo->query(
			'SELECT id FROM app_images ORDER BY id',
		)->fetchAll(PDO::FETCH_COLUMN));
	}

	#[DataProvider('removalModes')]
	public function testAuthorizesCollectiveReplacementByChildAndChecksTheAffectedKeysBeforeCommit(
		bool $exclusive,
		ChangeOperation $operation,
		Action $permission,
		string $statement,
	): void {
		$registry = $this->imageRegistry($exclusive);
		$news = $registry->getCollection('news');
		$images = $registry->getCollection('images');
		$session = new Session($this->database, $registry, execution: $this->execution);
		$approved = new WeakMap();
		$affected = [];
		$published = [];
		$inspection = null;
		$changeMembership = false;

		$session->forCollection($images)->on(CommandHook::Enrich, static function (Command $command): void {
			$command->returning->add('id', 'newsId');
		});
		$session->forCollection($images)->on(CommandHook::BeforeExecute, function (Command $command, BeforeExecution $before) use (
			$session,
			$news,
			$images,
			$approved,
			$operation,
			$permission,
			$exclusive,
			&$inspection,
		): void {
			$inspection = $before;
			self::assertTrue($this->pdo->inTransaction());
			self::assertTrue($command->isFrozen());
			self::assertSame($operation, $command->kind);
			self::assertCount(1, $command->realizedItems());
			$replacement = $command->realizedItems()[0];
			self::assertInstanceOf(RelationReplace::class, $replacement);
			$owner = $command->source->record();
			self::assertSame(['id' => 1], $owner->primaryKeyMap());
			$parent = new OperationContext($news, Action::Update, $this->user, $news->getKeyFromRecord($owner->fields()));
			$rows = $before->previousRows('newsId', 'label');
			$rows = array_column($rows, null, 'id');
			ksort($rows);
			self::assertSame([
				['id' => 10, 'newsId' => 1, 'label' => 'a'],
				['id' => 11, 'newsId' => 1, 'label' => 'b'],
			], array_values($rows));
			self::assertSame(0, $session->records()->countCollection($images));

			$keys = [];
			foreach ($rows as $row) {
				$key = $images->getKeyFromRecord($row);
				$this->execution->authorize(new OperationContext(
					$images,
					$permission,
					$this->user,
					$key,
					data: $exclusive ? [] : ['newsId' => null],
					parent: $parent,
					relation: $replacement->relation,
				));
				$keys[] = $row['id'];
			}
			sort($keys);
			$approved[$command] = $keys;
		});
		$session->on(CommandHook::BeforeExecute, function () use (&$changeMembership): void {
			if ($changeMembership) {
				$this->pdo->exec("DELETE FROM app_images WHERE id = 11; INSERT INTO app_images VALUES (13, 1, 'late')");
			}
		});
		$session->on(ReportHook::BeforeCommit, function (array $outcomes) use ($images, $approved, $exclusive, &$affected): void {
			self::assertTrue($this->pdo->inTransaction());
			self::assertCount(1, $outcomes);
			$outcome = $outcomes[0];
			self::assertInstanceOf(Outcome::class, $outcome);
			$rows = array_map($images->mapRowFromColumns(...), $outcome->rows);
			$keys = array_column($rows, 'id');
			sort($keys);
			$affected[] = $keys;
			self::assertSame([$exclusive ? 1 : null, $exclusive ? 1 : null], array_column($rows, 'newsId'));
			if ($keys !== $approved[$outcome->command]) {
				throw new DomainException('Affected children differ from the authorized children.');
			}
		});
		$session->on(ReportHook::Committed, function (array $outcomes) use (&$published): void {
			self::assertFalse($this->pdo->inTransaction());
			$keys = array_column($outcomes[0]->rows, 'id');
			sort($keys);
			$published[] = $keys;
		});
		$session->relation($session->identify($news, 1), 'images')->replace([]);

		$this->user->allowCollectiveWrites = false;

		try {
			$session->flush();
			self::fail('Expected a key-based write policy to reject the collective command.');
		} catch (AccessDeniedException) {
			self::assertCount(1, $this->user->writes);
			self::assertSame($permission, $this->user->writes[0]->operation);
			self::assertNull($this->user->writes[0]->key);
		}
		self::assertNull($inspection);
		self::assertSame([], $this->pdo->statements);

		$this->user->allowCollectiveWrites = true;
		$this->user->deniedId = 11;

		try {
			$session->flush();
			self::fail('Expected the child policy to veto before writing.');
		} catch (AccessDeniedException) {
			$denied = $this->user->writes[array_key_last($this->user->writes)];
			self::assertSame(['id' => 11], $denied->key?->getValues());
			self::assertSame(['id' => 1], $denied->parent?->key?->getValues());
			self::assertSame('images', $denied->relation);
			self::assertSame($exclusive ? [] : ['newsId' => null], $denied->data);
		}
		self::assertSame(['SELECT'], $this->pdo->statements);
		self::assertSame([], $affected);
		self::assertSame([10, 11], $this->ownerImageIds());
		self::assertSame([], $published);
		self::assertInstanceOf(BeforeExecution::class, $inspection);

		try {
			$inspection->previousRows();
			self::fail('Expected the inspection scope to expire when its hook throws.');
		} catch (LogicException $exception) {
			self::assertSame('Hook scope has expired.', $exception->getMessage());
		}

		$this->user->deniedId = null;
		$changeMembership = true;
		$this->pdo->statements = [];

		try {
			$session->flush();
			self::fail('Expected the affected key comparison to veto the replacement.');
		} catch (DomainException $exception) {
			self::assertSame('Affected children differ from the authorized children.', $exception->getMessage());
		}
		self::assertSame(['SELECT', $statement], $this->pdo->statements);
		self::assertSame([[10, 13]], $affected);
		self::assertSame([10, 11], $this->ownerImageIds());
		self::assertSame([], $published);

		$changeMembership = false;
		$this->pdo->statements = [];
		self::assertTrue($session->flush());
		self::assertSame(['SELECT', $statement], $this->pdo->statements);
		self::assertSame([[10, 13], [10, 11]], $affected);
		self::assertSame([[10, 11]], $published);
		self::assertSame([], $this->ownerImageIds());
		self::assertSame($exclusive ? [12 => 2] : [10 => null, 11 => null, 12 => 2], $this->pdo->query(
			'SELECT id, news_id FROM app_images ORDER BY id',
		)->fetchAll(PDO::FETCH_KEY_PAIR));
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testScopedReplacementCannotRemoveHiddenChildren(bool $exclusive): void
	{
		$registry = $this->imageRegistry($exclusive);
		$this->user->newsScope = 1;
		$session = new Session($this->database, $registry, execution: $this->execution);
		$owner = $session->identify($registry->getCollection('news'), 2);
		$session->relation($owner, 'images')->replace([]);

		try {
			$session->flush();
			self::fail('A restricted listing cannot authorize clearing hidden children.');
		} catch (AccessDeniedException) {
			self::assertSame(2, $this->pdo->query('SELECT news_id FROM app_images WHERE id = 12')->fetchColumn());
			self::assertSame([], $this->user->writes);
		}
	}

	public function testTransferRequiresChildUpdatePermissionAndCanBeRetried(): void
	{
		$registry = $this->imageRegistry();
		$session = new Session($this->database, $registry, execution: $this->execution);
		$owner = $session->identify($registry->getCollection('news'), 1);
		$session->relation($owner, 'images')->attach(12);
		$this->user->deniedId = 12;
		$this->pdo->statements = [];

		try {
			$session->flush();
			self::fail('The child policy must authorize the transfer.');
		} catch (AccessDeniedException) {
			self::assertSame([10, 11], $this->ownerImageIds());
			self::assertSame([], $this->pdo->statements);
			$denied = $this->user->writes[0];
			self::assertSame(Action::Update, $denied->operation);
			self::assertSame(12, $denied->key->getValue());
			self::assertSame(1, $denied->data['newsId']);
			self::assertSame(2, $this->pdo->query('SELECT news_id FROM app_images WHERE id = 12')->fetchColumn());
		}
		$this->user->deniedId = null;
		self::assertTrue($session->flush());
		self::assertSame([10, 11, 12], $this->ownerImageIds());
	}

	#[TestWith([true, ['DELETE', 'SELECT', 'UPDATE', 'SELECT']])]
	#[TestWith([false, ['SELECT', 'UPDATE', 'SELECT', 'UPDATE', 'SELECT']])]
	public function testReplacingFiftyThousandLinksUsesBoundedSqlAndRecordStorage(bool $exclusive, array $expected): void
	{
		$registry = $this->imageRegistry($exclusive);
		$images = $registry->getCollection('images');
		$session = new Session($this->database, $registry, execution: $this->execution);
		$owner = $session->identify($registry->getCollection('news'), 1);
		$session->loadRelation($registry->getCollection('news')->getRelation('images'), [1]);
		$this->pdo->exec("WITH RECURSIVE ids(id) AS (SELECT 13 UNION ALL SELECT id + 1 FROM ids WHERE id < 50010)
			INSERT INTO app_images SELECT id, 1, 'extra' FROM ids");
		self::assertSame(2, $session->records()->countCollection($images));
		$this->pdo->statements = [];
		$this->pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PreviousRowsStatement::class, [$this->pdo]]);
		$session->relation($owner, 'images')->replace([10]);
		self::assertTrue($session->flush());
		self::assertLessThanOrEqual(2, $this->pdo->largestBatch);
		self::assertSame($expected, $this->pdo->statements);
		self::assertSame([10], $this->ownerImageIds());
		self::assertSame($exclusive ? 2 : 50001, $this->pdo->query('SELECT count(*) FROM app_images')->fetchColumn());
		self::assertSame($exclusive ? 1 : 2, $session->records()->countCollection($images));
	}

	private function imageRegistry(bool $exclusive = false): Registry
	{
		$nullability = $exclusive ? 'NOT NULL' : 'NULL';
		$this->pdo->exec("CREATE TABLE app_news (id INTEGER PRIMARY KEY);
			CREATE TABLE app_images (id INTEGER PRIMARY KEY, news_id INTEGER {$nullability}, caption TEXT);
			INSERT INTO app_news VALUES (1), (2);
			INSERT INTO app_images VALUES (10, 1, 'a'), (11, 1, 'b'), (12, 2, 'c')");
		$definitions = new Definitions();
		$news = $definitions->collection('news')->primaryKey('id')->policy(AllowAllPolicy::class);
		$news->field('id', 'int');
		$news->hasMany('images', 'images')->innerKey('id')->outerKey('newsId')->exclusive($exclusive)->nullable(! $exclusive);
		$images = $definitions->collection('images')->primaryKey('id')->policy(PreviousRowsPolicy::class);
		$images->field('id', 'int');
		$images->field('newsId', 'int')->column('news_id')->nullable(! $exclusive);
		$images->field('label', 'string')->column('caption');

		return $definitions->build();
	}

	/** @return list<int> */
	private function ownerImageIds(): array
	{
		return $this->pdo->query('SELECT id FROM app_images WHERE news_id = 1 ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
	}
}

final class PreviousRowsStatement extends PDOStatement
{
	protected function __construct(private readonly PreviousRowsPdo $connection)
	{
	}

	public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array
	{
		$rows = parent::fetchAll($mode, ...$args);
		$this->connection->largestBatch = max($this->connection->largestBatch, count($rows));

		return $rows;
	}
}

final class PreviousRowsPdo extends PDO
{
	public int $largestBatch = 0;

	/** @var list<string> */
	public array $statements = [];

	public function prepare(string $query, array $options = []): PDOStatement|false
	{
		$this->statements[] = strtoupper(explode(' ', ltrim($query), 2)[0]);

		return parent::prepare($query, $options);
	}
}

final class PreviousRowsUser
{
	public bool $allowCollectiveWrites = true;
	public bool $canList = true;
	public ?int $deniedId = null;
	public ?int $newsScope = null;

	/** @var list<string> */
	public array $readableFields = ['*'];

	/** @var list<OperationContext> */
	public array $writes = [];
}

final class PreviousRowsPolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		$user = $context->user;
		if ($context->operation === Action::Update || $context->operation === Action::Delete) {
			$user->writes[] = $context;

			return $context->key === null
				? $user->allowCollectiveWrites
				: $context->key->getValues()['id'] !== $user->deniedId;
		}

		return $context->operation === Action::Get || ($context->operation === Action::List && $user->canList);
	}

	public function readableFields(OperationContext $context): array
	{
		return $context->user->readableFields;
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return $user->newsScope === null ? null : new Scope(
			'news',
			static fn (SelectQuery $query) => $query->field('newsId')->eq($user->newsScope),
			required: true,
		);
	}
}
