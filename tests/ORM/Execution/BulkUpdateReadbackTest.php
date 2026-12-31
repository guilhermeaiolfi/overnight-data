<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use function ON\Data\Query\x;
use ON\Database\Database;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use stdClass;

final class BulkUpdateReadbackTest extends TestCase
{
	private BulkReadbackPdo $pdo;
	private string $table;
	private Session $session;
	private CollectionInterface $items;

	protected function setUp(): void
	{
		$this->pdo = $this->connect();
		$this->table = 'bulk_items_' . bin2hex(random_bytes(5));
		$this->pdo->exec("CREATE TABLE {$this->table} (id INT PRIMARY KEY, label VARCHAR(80) NOT NULL, tenant_id INT NOT NULL) ENGINE=InnoDB");
		$this->pdo->exec("INSERT INTO {$this->table} VALUES (1, 'seed', 7), (2, 'seed', 7), (3, 'seed', 8)");

		$runtime = DataRuntime::fromDatabase(Database::fromPdo($this->pdo));
		$definitions = new Definitions();
		$items = $definitions->collection($this->table)->primaryKey('id')->policy(AllowAllPolicy::class);
		$items->field('id', 'int');
		$items->field('label', 'string');
		$definitions->use(TenantScoped::class);
		$services = BuiltinBehaviors::resolver(runtime: $runtime, tenants: new class () implements TenantResolverInterface {
			public function resolve(mixed $user): int|string|null
			{
				return 7;
			}
		});
		$registry = $definitions->build($services);
		$this->items = $registry->getCollection($this->table);
		$this->session = $runtime->withServices($services)->forUser((object) ['id' => 1])->session($registry);
	}

	protected function tearDown(): void
	{
		if (isset($this->table)) {
			$this->pdo->exec("DROP TABLE IF EXISTS {$this->table}");
		}
	}

	/** @return array{Session, CollectionInterface} */
	private function plainSession(): array
	{
		$definitions = new Definitions();
		$items = $definitions->collection($this->table)->primaryKey('id');
		$items->field('id', 'int');
		$items->field('label', 'string');
		$registry = $definitions->build();
		$session = new Session(Database::fromPdo($this->pdo), $registry);

		return [$session, $registry->getCollection($this->table)];
	}

	public function testPlainUntrackedUpdateExecutesOneStatement(): void
	{
		[$session, $items] = $this->plainSession();
		$session->on(ReportHook::BeforeCommit, static function (array $outcomes): void {
			self::assertSame(1, $outcomes[0]->affectedRows);
			self::assertNull($outcomes[0]->matchedRows);
		});
		$bulk = $session->bulk($items);
		$bulk->where($bulk->field('id')->eq(1))->update(['label' => 'plain']);
		$this->pdo->statements = [];

		self::assertTrue($session->flush());
		self::assertCount(1, $this->pdo->statements);
		self::assertStringStartsWith('UPDATE ', $this->pdo->statements[0]);
		self::assertSame(['plain', 'seed', 'seed'], $this->labels());
	}

	public function testCascadeReadbackSeesOwnChangesWithoutLockingUnrelatedChildren(): void
	{
		$this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
		$this->pdo->exec("UPDATE {$this->table} SET tenant_id = id * 10");
		$this->pdo->exec("ALTER TABLE {$this->table} ADD UNIQUE (tenant_id)");
		$children = $this->table . '_children';
		$this->pdo->exec("CREATE TABLE $children (id INT PRIMARY KEY, tenant_id INT, label INT DEFAULT 0,
			FOREIGN KEY (tenant_id) REFERENCES {$this->table}(tenant_id) ON UPDATE CASCADE) ENGINE=InnoDB");

		try {
			$this->pdo->exec("INSERT INTO $children (id, tenant_id) VALUES (1, 10), (2, 30)");
			$definitions = new Definitions();
			$items = $definitions->collection($this->table)->primaryKey('id');
			$items->field('id', 'int');
			$items->field('tenant_id', 'int');
			$items->unique('tenant_id');
			$child = $definitions->collection($children)->primaryKey('id');
			$child->field('id', 'int');
			$child->field('tenant_id', 'int');
			$child->belongsTo('item', $this->table)->innerKey('tenant_id')->outerKey('tenant_id')->onUpdate('cascade');
			$registry = $definitions->build();
			$session = new Session(Database::fromPdo($this->pdo), $registry);
			$child = $registry->getCollection($children);
			$session->load($child, ['id' => 1, 'tenant_id' => 10]);
			$session->load($child, ['id' => 2, 'tenant_id' => 30]);

			$other = $this->connect();
			$other->exec('SET innodb_lock_wait_timeout = 1');
			$session->on(CommandHook::BeforeExecute, function () use ($children, $other): void {
				self::assertSame(10, $this->pdo->query("SELECT tenant_id FROM $children WHERE id = 1")->fetchColumn());
				$other->exec("UPDATE $children SET label = 1 WHERE id = 2");
			});
			$session->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $tx) use ($child, $children, $other): void {
				self::assertSame(11, $tx->getRecord($child->getKey(1))->get('tenant_id'));
				self::assertSame(1, $other->exec("UPDATE $children SET label = 2 WHERE id = 2"));
			});
			$session->update(['id' => 1, 'tenant_id' => 11], $registry->getCollection($this->table));
			self::assertTrue($session->flush());
		} finally {
			$this->pdo->exec("DROP TABLE $children");
		}
	}

	public function testPlainNoOpRefreshesOnlyTrackedMatchesAcrossAnOlderSnapshot(): void
	{
		$this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
		[$session, $items] = $this->plainSession();
		$query = $session->query($items);
		$dtos = $query->where($query->field('id')->lte(2))->to(stdClass::class)->writable($session)->fetchAll();
		$byId = array_column($dtos, null, 'id');
		$record = $session->recordStore->find($items->getKey(1));
		$other = $this->connect();
		$session->on(CommandHook::BeforeExecute, function () use ($other): void {
			self::assertSame(['seed', 'seed', 'seed'], $this->labels());
			$other->exec("UPDATE {$this->table} SET label='same' WHERE id IN (1, 3)");
		});
		$session->on(ReportHook::BeforeCommit, static function (array $outcomes) use ($byId, $record): void {
			self::assertSame(0, $outcomes[0]->affectedRows);
			self::assertNull($outcomes[0]->matchedRows);
			self::assertSame([], $outcomes[0]->getRows());
			self::assertSame('seed', $byId[1]->label);
			self::assertSame('seed', $record->get('label'));
		});
		$bulk = $session->bulk($items);
		$bulk->where($bulk->field('label')->eq('same'))->update(['label' => 'same']);
		$this->pdo->statements = [];

		self::assertTrue($session->flush());
		self::assertSame('same', $byId[1]->label);
		self::assertSame('seed', $record->get('label'));
		self::assertSame('same', $session->recordStore->find($items->getKey(1))->get('label'));
		self::assertSame('seed', $byId[2]->label);
		self::assertNull($session->recordStore->find($items->getKey(3)));
		self::assertCount(3, $this->pdo->statements);
		self::assertStringEndsWith('FOR UPDATE', $this->pdo->statements[0]);
		self::assertStringEndsWith('FOR UPDATE', $this->pdo->statements[2]);
		$this->pdo->statements = [];
		$session->flush();
		self::assertSame([], $this->pdo->statements);
	}

	public function testPlainNoOpDiscardsSynchronizationOnRollbackAndRetries(): void
	{
		[$session, $items] = $this->plainSession();
		$dto = $session->query($items)->to(stdClass::class)->writable($session)->fetchOne(1);
		$this->connect()->exec("UPDATE {$this->table} SET label='same' WHERE id=1");
		$bulk = $session->bulk($items);
		$bulk->where($bulk->field('id')->eq(1))->update(['label' => 'same']);

		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame('seed', $dto->label);
		self::assertTrue($session->flush());
		self::assertSame('same', $dto->label);
	}

	public function testTrackedRowsReuseTheLockedReadbackWithoutExpandingTheReport(): void
	{
		$this->pdo->exec("CREATE TRIGGER normalize_{$this->table} BEFORE UPDATE ON {$this->table} FOR EACH ROW SET NEW.label = UPPER(NEW.label)");
		$dtos = $this->session->query($this->items)->to(stdClass::class)->writable($this->session)->fetchAll();
		$byId = array_column($dtos, null, 'id');
		self::assertCount(2, $byId);
		$this->pdo->statements = [];
		$outcome = $this->update('publish', [1, 3]);
		self::assertSame([['id' => 1]], $outcome->getRows());
		self::assertSame('PUBLISH', $byId[1]->label);
		self::assertSame('seed', $byId[2]->label);
		self::assertNotNull($this->session->recordStore->find($this->items->getKey(2)));
		self::assertSame(['PUBLISH', 'seed', 'seed'], $this->labels());
		// Lock keys, update, read values under the post-write scope, then validate the tenant.
		self::assertCount(4, $this->pdo->statements);
		foreach (array_slice($this->pdo->statements, 0, 3) as $sql) {
			self::assertSame(1, substr_count($sql, 'tenant_id'), $sql);
		}
		$this->pdo->statements = [];
		$this->session->flush();
		self::assertSame([], $this->pdo->statements);
	}

	public function testMixedBatchRefreshesAnUnchangedRecordAcrossValidationChunks(): void
	{
		$values = array_map(static fn (int $id): string => "($id, 'seed', 7)", range(4, 129));
		$this->pdo->exec("INSERT INTO {$this->table} VALUES " . implode(', ', $values));
		$query = $this->session->query($this->items);
		$dto = $query->where($query->field('id')->eq(1))->to(stdClass::class)->writable($this->session)->fetchOne();
		$this->pdo->exec("UPDATE {$this->table} SET label = 'same' WHERE id = 1");
		$this->pdo->statements = [];

		$outcome = $this->update('same', range(1, 129));
		self::assertSame(127, $outcome->affectedRows);
		self::assertSame(128, $outcome->matchedRows);
		self::assertSame('same', $dto->label);
		self::assertCount(128, $outcome->getRows());
		self::assertNotContains(3, array_column($outcome->getRows(), 'id'));
		self::assertCount(4, $this->pdo->statements);
	}

	public function testReadbackDoesNotRepeatTheOriginalSelectionAfterUpdatingItsField(): void
	{
		$bulk = $this->session->bulk($this->session->query($this->items));
		$bulk->where($bulk->field('label')->eq('seed'))->update(['label' => 'published']);

		self::assertTrue($this->session->flush());
		self::assertSame(['published', 'published', 'seed'], $this->labels());
	}

	public function testIndividualDeleteAfterBulkRetiresOnlyItsOwnTenantCheck(): void
	{
		$bulk = $this->session->bulk($this->session->query($this->items));
		$bulk->all()->update(['label' => 'new']);
		$this->session->delete($this->session->identify($this->items, 1));
		self::assertTrue($this->session->flush());
		self::assertSame(['new', 'seed'], $this->labels());
	}

	public function testUnchangedMatchUsesCurrentTenantDespiteAnOlderSnapshot(): void
	{
		$this->pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
		$other = $this->connect();
		$this->session->on(CommandHook::BeforeExecute, function () use ($other): void {
			self::assertTrue($this->pdo->inTransaction());
			self::assertSame(8, $this->pdo->query("SELECT tenant_id FROM {$this->table} WHERE id = 3")->fetchColumn());
			$other->exec("UPDATE {$this->table} SET tenant_id = 7, label = 'same' WHERE id = 3");
		});

		$outcome = $this->update('same', [3]);
		self::assertSame(0, $outcome->affectedRows);
		self::assertSame(1, $outcome->matchedRows);
		self::assertSame([['id' => 3]], $outcome->getRows());
	}

	public function testTriggerLeavingScopeRollsBackTheWholeBatch(): void
	{
		$dtos = $this->session->query($this->items)->to(stdClass::class)->writable($this->session)->fetchAll();
		$values = array_map(static fn (int $id): string => "($id, 'seed', 7)", range(4, 902));
		$this->pdo->exec("INSERT INTO {$this->table} VALUES " . implode(', ', $values));
		$this->pdo->exec("CREATE TRIGGER move_{$this->table} BEFORE UPDATE ON {$this->table} FOR EACH ROW SET NEW.tenant_id = IF(OLD.id = 902, 8, OLD.tenant_id)");

		try {
			$this->update('escape', range(1, 902));
			self::fail('Expected the scope check to reject the batch.');
		} catch (AccessDeniedException) {
			self::assertFalse($this->pdo->inTransaction());
			self::assertSame(array_fill(0, 902, 'seed'), $this->labels());
			self::assertSame(['seed', 'seed'], array_column($dtos, 'label'));
		}
	}

	/** @param list<int> $ids */
	private function update(string $label, array $ids): Outcome
	{
		$outcome = null;
		$this->session->on(ReportHook::Committed, static function (array $outcomes) use (&$outcome): void {
			$outcome = $outcomes[0] ?? null;
		});
		$bulk = $this->session->bulk($this->session->query($this->items));
		$bulk->where(x()->in($bulk->field('id'), $ids))->update(['label' => $label]);
		$this->session->flush();
		self::assertInstanceOf(Outcome::class, $outcome);

		return $outcome;
	}

	/** @return list<string> */
	private function labels(): array
	{
		return $this->pdo->query("SELECT label FROM {$this->table} ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
	}

	private function connect(): BulkReadbackPdo
	{
		$dsn = getenv('ON_DATABASE_TEST_MYSQL_DSN');
		if (! is_string($dsn) || $dsn === '') {
			self::markTestSkipped('Set ON_DATABASE_TEST_MYSQL_DSN to run on MySQL.');
		}

		return new BulkReadbackPdo($dsn, getenv('ON_DATABASE_TEST_MYSQL_USER') ?: null, getenv('ON_DATABASE_TEST_MYSQL_PASSWORD') ?: null);
	}
}

final class BulkReadbackPdo extends PDO
{
	/** @var list<string> */
	public array $statements = [];

	public function prepare(string $query, array $options = []): PDOStatement|false
	{
		$this->statements[] = $query;

		return parent::prepare($query, $options);
	}
}
