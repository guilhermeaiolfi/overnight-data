<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use DomainException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Action;
use ON\Data\Operation\Execution;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Record\Record;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\SelectQuery;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class AffectedRecordsTest extends TestCase
{
	private AffectedRecordsPdo $pdo;
	private Database $database;
	private AffectedRecordsUser $user;
	private Execution $execution;

	protected function setUp(): void
	{
		$this->pdo = new AffectedRecordsPdo('sqlite::memory:');
		$this->database = Database::fromPdo($this->pdo, 'app_');
		$this->user = new AffectedRecordsUser();
		$this->execution = new Execution(new SimpleServiceResolver(), user: $this->user, authorize: true);
	}

	public function testBulkHookVetoKeepsTrackedRecordsUnpublishedAndRetryUsesOnlyTheDelete(): void
	{
		$registry = $this->imageRegistry();
		$images = $registry->getCollection('images');
		$session = new Session($this->database, $registry);
		$tracked = $session->load($images, ['id' => 10, 'caption' => 'confirmed']);
		$veto = true;
		$session->forCollection($images)->afterDelete(static function (Outcome $outcome) use ($tracked, &$veto): void {
			self::assertFalse($tracked->isDeleted());
			self::assertSame('confirmed', $tracked->get('caption'));
			self::assertEqualsCanonicalizing(['a', 'b'], array_column($outcome->records(), 'label'));
			if ($veto) {
				throw new DomainException('Veto');
			}
		})->returning('label');
		$bulk = $session->bulk($images);
		$bulk->where($bulk->field('newsId')->eq(1))->delete();

		try {
			$session->flush();
			self::fail('Expected hook veto.');
		} catch (DomainException $failure) {
			self::assertSame('Veto', $failure->getMessage());
		}
		self::assertFalse($tracked->isDeleted());
		self::assertSame([10, 11], $this->ownerImageIds());
		$veto = false;
		self::assertTrue($session->flush());
		self::assertTrue($tracked->isDeleted());
		self::assertSame(['DELETE', 'DELETE'], $this->pdo->statements);
	}

	public function testCollectivePolicyVetoAlsoAppliesWithoutARecordHook(): void
	{
		$registry = $this->imageRegistry();
		$session = new Session($this->database, $registry, execution: $this->execution);
		$this->user->deniedId = 11;
		$session->bulk($registry->getCollection('images'))->all()->delete();

		try {
			$session->flush();
			self::fail('Expected policy veto.');
		} catch (AccessDeniedException) {
			self::assertSame([10, 11], $this->ownerImageIds());
			self::assertSame(['DELETE'], $this->pdo->statements);
		}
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

		$seen = [];
		$session->forCollection($lines)->afterDelete(function (Outcome $outcome) use (&$seen): void {
			self::assertTrue($this->pdo->inTransaction());
			$seen[] = $outcome->records()[0]->fields();
			self::assertSame(['order_id' => 4, 'seq' => 1], $outcome->firstRow());
		});
		$session->forCollection($lines)->afterDelete(static function (Outcome $outcome) use (&$seen): void {
			$seen[] = $outcome->records()[0]->fields();
			self::assertSame('old', $outcome->records()[0]->label);
		})->returning('label');
		$session->on(ReportHook::Committed, static function (array $outcomes): void {
			self::assertSame([], $outcomes[0]->rows);
		});
		$session->delete($session->identify($lines, ['orderId' => 4, 'position' => 1]));
		self::assertTrue($session->flush());
		self::assertSame([
			['orderId' => 4, 'position' => 1],
			['orderId' => 4, 'position' => 1, 'label' => 'old'],
		], $seen);
		self::assertSame(['DELETE'], $this->pdo->statements);
	}

	/** @return iterable<string, array{bool, bool, list<string>, list<string>}> */
	public static function returnPermissions(): iterable
	{
		yield 'authorized inspection' => [true, true, ['*'], ['DELETE']];
		yield 'no inspection and no list permission' => [false, false, [], ['DELETE']];
		yield 'list denied' => [true, false, ['*'], []];
		yield 'field denied' => [true, true, ['id'], []];
	}

	/**
	 * @param list<string> $readableFields
	 * @param list<string> $statements
	 */
	#[DataProvider('returnPermissions')]
	public function testReturningRequiresReadPermissionAndUsesTheFinalWriteScope(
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
		if ($inspect) {
			$session->forCollection('images')->afterDelete(static function (Outcome $outcome) use (&$seen): void {
				$seen = [$outcome->records()[0]->fields()];
			})->returning('label');
		}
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

	public function testCollectiveReplacementVetoesActualChildrenBeforeHooksAndRetries(): void
	{
		$registry = $this->imageRegistry(true);
		$news = $registry->getCollection('news');
		$session = new Session($this->database, $registry, execution: $this->execution);
		$seen = [];
		$session->forCollection('images')->afterDelete(static function (Outcome $outcome) use (&$seen): void {
			$seen[] = array_map(static fn ($record) => $record->label, $outcome->records());
		})->returning('label');
		$session->relation($session->identify($news, 1), 'images')->replace([]);
		$this->user->deniedId = 11;

		try {
			$session->flush();
			self::fail('Expected child veto.');
		} catch (AccessDeniedException) {
			$denied = $this->user->writes[array_key_last($this->user->writes)];
			self::assertSame(['id' => 11], $denied->key?->getValues());
			self::assertSame(['id' => 1], $denied->parent?->key?->getValues());
			self::assertSame('images', $denied->relation);
		}
		self::assertSame([], $seen);
		self::assertSame([10, 11], $this->ownerImageIds());
		$this->user->deniedId = null;
		$this->pdo->exec("INSERT INTO app_images VALUES (13, 1, 'late')");
		$this->pdo->statements = [];
		self::assertTrue($session->flush());
		self::assertSame(['DELETE'], $this->pdo->statements);
		self::assertEqualsCanonicalizing(['a', 'b', 'late'], $seen[0]);
		self::assertSame([], $this->ownerImageIds());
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
		$images = $definitions->collection('images')->primaryKey('id')->policy(AffectedRecordsPolicy::class);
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

final class AffectedRecordsPdo extends PDO
{
	/** @var list<string> */
	public array $statements = [];

	public function prepare(string $query, array $options = []): PDOStatement|false
	{
		$this->statements[] = strtoupper(explode(' ', ltrim($query), 2)[0]);

		return parent::prepare($query, $options);
	}
}

final class AffectedRecordsUser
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

final class AffectedRecordsPolicy extends AbstractPolicy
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
