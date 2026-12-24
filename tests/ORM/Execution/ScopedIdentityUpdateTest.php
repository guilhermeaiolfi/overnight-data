<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Operation\Execution;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\ConnectionConfig;
use ON\Database\Database;
use ON\Database\Exception\UnsupportedOperationException;
use ON\Database\Query\Expr;
use ON\Database\Schema\Builder\TableBlueprint;
use PDO;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use UnexpectedValueException;

final class ScopedIdentityUpdateTest extends TestCase
{
	private const PREFIX = 'scope_update_';

	private ?Database $database = null;
	private ?string $table = null;
	private ?string $tenants = null;

	protected function tearDown(): void
	{
		if ($this->table !== null) {
			$this->database?->schema()->table($this->table)->drop(ifExists: true);
		}
		if ($this->tenants !== null) {
			$this->database?->schema()->table($this->tenants)->drop(ifExists: true);
		}
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testScopedUpdateAndIdempotentRepeat(bool $mysql): void
	{
		[$session, $notes] = $this->fixture($mysql);
		$outcomes = [];
		$oldTitle = 'Draft';
		$session->on(CommandHook::Enrich, static function (Command $command) use (&$oldTitle): void {
			$command->where($command->field('title')->eq($oldTitle), 'policy.compare');
		});
		$session->on(ExecutionHook::After, static function (Outcome $outcome) use (&$outcomes): void {
			$outcomes[] = [$outcome->affectedRows, $outcome->matchedRows];
		});
		for ($i = 0; $i < 2; ++$i) {
			$session->update(['title' => 'Published'], $notes)->identity(1);
			self::assertTrue($session->flush());
			$oldTitle = 'Published';
		}
		self::assertSame([[1, 1], [$mysql ? 0 : 1, 1]], $outcomes);
		self::assertSame(['Published', 'Draft'], array_column($this->rows(), 'title'));
	}

	public function testScopedUpdatePublishesDatabaseGeneratedFields(): void
	{
		[$session, $notes] = $this->fixture(true, generatedRevision: true);
		$this->beforeUpdateTrigger("NEW.db_revision = '2'");
		$outcomes = [];
		$session->on(ExecutionHook::After, static function (Outcome $outcome) use (&$outcomes): void {
			$outcomes[] = $outcome;
		});

		$session->update(['title' => 'Published'], $notes)->identity(1);
		self::assertTrue($session->flush());

		self::assertSame(['Published', 'Draft'], array_column($this->rows(), 'title'));
		self::assertSame(['note_key' => 1], $outcomes[0]->firstRow());
		self::assertSame(2, $session->records()->find($notes->getKey(['note_key' => 1]))?->fields()['db_revision']);
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testSqliteAfterTriggerPublishesFinalFields(bool $scoped): void
	{
		[$session, $notes] = $this->fixture(false, scoped: $scoped);
		$this->afterUpdateTrigger('title = lower(NEW.title)');
		$outcome = null;
		$session->on(ExecutionHook::After, static function (Outcome $result) use (&$outcome): void {
			$outcome = $result;
		});

		$session->update(['title' => 'Published'], $notes)->identity(1);
		self::assertTrue($session->flush());

		self::assertSame(['published', 'Draft'], array_column($this->rows(), 'title'));
		self::assertSame('published', $session->records()->find($notes->getKey(['note_key' => 1]))?->get('title'));
		self::assertSame($scoped ? ['note_key' => 1] : ['title' => 'published'], $outcome?->firstRow());
	}

	#[TestWith([false, false])]
	#[TestWith([false, true])]
	#[TestWith([true, false])]
	#[TestWith([true, true])]
	public function testExplicitReturningUsesFinalStateAndHonorsProjection(bool $mysql, bool $all): void
	{
		[$session, $notes] = $this->fixture($mysql, generatedRevision: true);
		if ($mysql) {
			$this->beforeUpdateTrigger("NEW.title = LOWER(NEW.title), NEW.db_revision = '2'");
		} else {
			$this->afterUpdateTrigger("title = lower(NEW.title), db_revision = '2'");
		}
		$session->on(CommandHook::Enrich, static function (Command $command) use ($all): void {
			$command->returning->add($all ? '*' : 'revision');
		});
		$outcome = null;
		$session->on(ExecutionHook::After, static function (Outcome $result) use (&$outcome): void {
			$outcome = $result;
		});
		$session->update(['title' => 'Published'], $notes)->identity(1);
		self::assertTrue($session->flush());

		$record = $session->records()->find($notes->getKey(['note_key' => 1]));
		self::assertSame('published', $record?->get('title'));
		self::assertSame(2, $record?->get('db_revision'));
		self::assertSame(1, $outcome?->matchedRows);
		self::assertSame(
			$all ? ['note_key' => 1, 'tenant_id' => 7, 'title' => 'published', 'db_revision' => 2] : ['db_revision' => 2],
			$outcome?->firstRow(),
		);
	}

	#[TestWith([false, 'note_key = 3'])]
	#[TestWith([true, 'note_key = 3'])]
	#[TestWith([true, 'tenant_id = 8'])]
	public function testSqliteAfterTriggerCanInvalidateReadback(bool $scoped, string $assignment): void
	{
		[$session, $notes] = $this->fixture(false, scoped: $scoped);
		$this->afterUpdateTrigger($assignment);
		$session->records()->ingest($notes, ['note_key' => 1, 'title' => 'Draft']);
		$session->update(['title' => 'Published'], $notes)->identity(1);

		try {
			$session->flush();
			self::fail('Expected the readback to deny the update.');
		} catch (RuntimeException $failure) {
			self::assertSame($scoped ? AccessDeniedException::class : RuntimeException::class, $failure::class);
			self::assertSame([['tenant_id' => 7, 'title' => 'Draft'], ['tenant_id' => 8, 'title' => 'Draft']], $this->rows());
			self::assertSame('Draft', $session->records()->find($notes->getKey(['note_key' => 1]))?->get('title'));
			self::assertSame([1, 2], array_column($this->database->table($this->table)->select('note_key')->orderBy('note_key')->fetchAll(), 'note_key'));
		}
	}

	#[TestWith([false, false])]
	#[TestWith([true, true])]
	public function testRelationalScopeRechecksMembershipAfterTheUpdate(bool $mysql, bool $foundRows): void
	{
		[$session, $notes] = $this->fixture($mysql, relationalScope: true, foundRows: $foundRows);
		$session->update(['title' => 'Published'], $notes)->identity(1);
		self::assertTrue($session->flush());
		$session->update(['tenant' => 8], $notes)->identity(1);

		try {
			$session->flush();
			self::fail('Expected the relational scope to deny the new tenant.');
		} catch (AccessDeniedException) {
			self::assertSame([['tenant_id' => 7, 'title' => 'Published'], ['tenant_id' => 8, 'title' => 'Draft']], $this->rows());
		}
	}

	public function testMysqlRejectsRelationalScopeWithoutReliableMatchCount(): void
	{
		[$session, $notes] = $this->fixture(true, relationalScope: true);
		$session->update(['title' => 'Published'], $notes)->identity(1);

		try {
			$session->flush();
			self::fail('Expected MySQL to reject the relational match.');
		} catch (UnsupportedOperationException) {
			self::assertSame(['Draft', 'Draft'], array_column($this->rows(), 'title'));
		}
	}

	#[TestWith([false, false])]
	#[TestWith([false, true])]
	#[TestWith([true, false])]
	#[TestWith([true, true])]
	public function testBulkDeleteHonorsLocalAndRelationalScopes(bool $mysql, bool $relationalScope): void
	{
		[$session, $notes] = $this->fixture($mysql, relationalScope: $relationalScope);
		$session->bulk($notes)->all()->delete();

		self::assertTrue($session->flush());
		self::assertSame([['tenant_id' => 8, 'title' => 'Draft']], $this->rows());
	}

	#[TestWith(['LOWER(NEW.title)', 'published', 1])]
	#[TestWith(['OLD.title', 'Draft', 0])]
	public function testScopedUpdatePublishesTitleStoredByTrigger(string $expression, string $title, int $affected): void
	{
		[$session, $notes] = $this->fixture(true);
		$this->beforeUpdateTrigger("NEW.title = {$expression}");
		$outcomes = [];
		$session->on(ExecutionHook::After, static function (Outcome $outcome) use (&$outcomes): void {
			$outcomes[] = $outcome;
		});

		$session->update(['title' => 'Published'], $notes)->identity(1);
		self::assertTrue($session->flush());

		self::assertSame([$title, 'Draft'], array_column($this->rows(), 'title'));
		self::assertSame($title, $session->records()->find($notes->getKey(['note_key' => 1]))?->fields()['title']);
		self::assertSame($affected, $outcomes[0]->affectedRows);
		self::assertSame($affected === 0, $outcomes[0]->wasMatchedWithoutByteChange());
		self::assertSame(1, $outcomes[0]->matchedRows);
		self::assertSame(['note_key' => 1], $outcomes[0]->firstRow());
	}

	#[TestWith([false, 2, 'Draft'])]
	#[TestWith([true, 2, 'Draft'])]
	#[TestWith([false, 3, 'Draft'])]
	#[TestWith([true, 3, 'Draft'])]
	#[TestWith([false, 1, 'Different'])]
	#[TestWith([true, 1, 'Different'])]
	public function testUnmatchedIdentityOrTaggedFilterDoesNotWrite(bool $mysql, int $id, string $oldTitle): void
	{
		[$session, $notes] = $this->fixture($mysql);
		$session->on(CommandHook::Enrich, static function (Command $command) use ($oldTitle): void {
			$command->where($command->field('title')->eq($oldTitle), 'policy.compare');
		});
		$session->update(['title' => 'Published'], $notes)->identity($id);

		try {
			$session->flush();
			self::fail('Expected no row to match the write.');
		} catch (UnexpectedValueException $failure) {
			self::assertStringContainsString('got 0', $failure->getMessage());
		}

		self::assertSame(['Draft', 'Draft'], array_column($this->rows(), 'title'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testLeavingTheScopeRollsBackTheUpdate(bool $mysql): void
	{
		[$session, $notes] = $this->fixture($mysql);
		$session->update(['tenant' => 8, 'title' => 'Published'], $notes)->identity(1);

		try {
			$session->flush();
			self::fail('Expected the final scope check to deny the update.');
		} catch (AccessDeniedException) {
			self::assertSame([
				['tenant_id' => 7, 'title' => 'Draft'],
				['tenant_id' => 8, 'title' => 'Draft'],
			], $this->rows());
		}
	}

	public function testTriggerChangingScopeRollsBackAnOtherwiseAllowedUpdate(): void
	{
		[$session, $notes] = $this->fixture(true);
		$this->beforeUpdateTrigger('NEW.tenant_id = 8');
		$session->update(['title' => 'Published'], $notes)->identity(1);

		try {
			$session->flush();
			self::fail('Expected the stored tenant change to be rejected.');
		} catch (AccessDeniedException) {
			self::assertSame([
				['tenant_id' => 7, 'title' => 'Draft'],
				['tenant_id' => 8, 'title' => 'Draft'],
			], $this->rows());
		}
	}

	public function testCommandFilterIsOnlyAppliedToTheInitialMatch(): void
	{
		[$session, $notes] = $this->fixture(false);
		$session->on(CommandHook::Enrich, static function (Command $command): void {
			$command->where($command->field('title')->eq(Expr::raw("'Draft'")), 'policy.compare');
		});
		$session->update(['title' => 'Published'], $notes)->identity(1);

		self::assertTrue($session->flush());
		self::assertSame(['Published', 'Draft'], array_column($this->rows(), 'title'));
	}

	public function testMysqlRejectsCommandFiltersThatCannotBeMatchedSafely(): void
	{
		[$session, $notes] = $this->fixture(true);
		$session->on(CommandHook::Enrich, static function (Command $command): void {
			$command->where($command->field('tenant')->eq(Expr::raw('7')), 'policy.external');
		});
		$session->update(['title' => 'Published'], $notes)->identity(1);

		try {
			$session->flush();
			self::fail('Expected MySQL to require a repeatable row-local filter.');
		} catch (UnsupportedOperationException) {
			self::assertSame(['Draft', 'Draft'], array_column($this->rows(), 'title'));
		}
	}

	public function testExplicitUnchangedPrimaryKeyIsNotAssigned(): void
	{
		[$session, $notes] = $this->fixture(false);
		$session->on(CommandHook::Enrich, static function (Command $command): void {
			$command->values->set(['note_key' => 1]);
		});
		$session->update(['title' => 'Published'], $notes)->identity(1);
		self::assertTrue($session->flush());
		self::assertSame(['Published', 'Draft'], array_column($this->rows(), 'title'));
	}

	public function testVisibleIdentityStillRequiresPolicyAuthorization(): void
	{
		$execution = new Execution(new SimpleServiceResolver(), authorize: true);
		[$session, $notes] = $this->fixture(true, $execution);
		$session->update(['title' => 'Published'], $notes)->identity(1);

		try {
			$session->flush();
			self::fail('Expected policy authorization to deny the update.');
		} catch (AccessDeniedException) {
			self::assertSame(['Draft', 'Draft'], array_column($this->rows(), 'title'));
		}
	}

	/** @return array{Session, CollectionInterface} */
	private function fixture(
		bool $mysql,
		?Execution $execution = null,
		bool $generatedRevision = false,
		bool $scoped = true,
		bool $relationalScope = false,
		bool $foundRows = false,
	): array {
		if ($mysql) {
			$dsn = getenv('ON_DATABASE_TEST_MYSQL_DSN');
			if (! is_string($dsn) || $dsn === '') {
				self::markTestSkipped('Set ON_DATABASE_TEST_MYSQL_DSN to run on MySQL.');
			}
			$user = getenv('ON_DATABASE_TEST_MYSQL_USER');
			$password = getenv('ON_DATABASE_TEST_MYSQL_PASSWORD');
			$database = Database::connect(new ConnectionConfig(
				$dsn,
				is_string($user) ? $user : null,
				is_string($password) ? $password : null,
				options: $foundRows ? [PDO::MYSQL_ATTR_FOUND_ROWS => true] : [],
				tablePrefix: self::PREFIX,
			));
		} else {
			$database = Database::sqliteMemory(self::PREFIX);
		}

		$this->database = $database;
		$this->table = 'notes_' . bin2hex(random_bytes(4));
		$database->schema()->table($this->table)->create(static function (TableBlueprint $table) use ($mysql, $generatedRevision): void {
			$table->column('note_key')->int()->primary()->add();
			$table->column('tenant_id')->int()->add();
			$table->column('title')->string(100)->add();
			if ($generatedRevision) {
				$table->column('db_revision')->string(10)->default('1')->add();
			}
			if ($mysql) {
				$table->engine('InnoDB');
			}
		});
		$table = $database->table($this->table);
		$table->insert(['note_key' => 1, 'tenant_id' => 7, 'title' => 'Draft'])->execute();
		$table->insert(['note_key' => 2, 'tenant_id' => 8, 'title' => 'Draft'])->execute();

		$definitions = new Definitions();
		$notes = $definitions->collection($this->table)->primaryKey('noteId');
		$notes->field('noteId', 'int')->column('note_key');
		$notes->field('tenant', 'int')->column('tenant_id');
		$notes->field('title', 'string');
		if ($generatedRevision) {
			$notes->field('revision', 'int')->column('db_revision')->generator(DatabaseGenerator::class, when: When::UPDATE);
		}
		if ($relationalScope) {
			$this->tenants = $this->table . '_tenants';
			$database->schema()->table($this->tenants)->create(static function (TableBlueprint $table): void {
				$table->column('id')->int()->primary()->add();
				$table->column('enabled')->int()->add();
			});
			$database->table($this->tenants)->insert(['id' => 7, 'enabled' => 1])->execute();
			$database->table($this->tenants)->insert(['id' => 8, 'enabled' => 0])->execute();
			$tenants = $definitions->collection($this->tenants)->primaryKey('id');
			$tenants->field('id', 'int');
			$tenants->field('enabled', 'int');
			$notes->belongsTo('account', $this->tenants)->innerKey('tenant')->outerKey('id')->nullable(false);
		}
		$registry = $definitions->build();
		$notes = $registry->getCollection($this->table);
		$context = ScopeContext::empty();
		if ($scoped) {
			$predicate = static function (FieldSourceInterface $source) use ($relationalScope) {
				if ($relationalScope) {
					self::assertInstanceOf(SelectQuery::class, $source);

					return $source->relation('account')->field('enabled')->eq(1);
				}

				return $source->field('tenant')->eq(7);
			};
			$scope = new Scope('policy.tenant', $predicate, required: true);
			$context = ScopeContext::fromSet(ScopeSet::empty()->with($notes, $scope))->without('policy.tenant');
		}

		return [new Session($database, $registry, scopeContext: $context, execution: $execution), $notes];
	}

	private function beforeUpdateTrigger(string $assignment): void
	{
		$database = $this->database;
		$table = $database->table($this->table)->qualifiedName();
		$trigger = $database->dialect()->quoteIdentifier($table . '_before_update');
		$table = $database->dialect()->quoteIdentifier($table);
		$database->sql("CREATE TRIGGER {$trigger} BEFORE UPDATE ON {$table} FOR EACH ROW SET {$assignment}");
	}

	private function afterUpdateTrigger(string $assignment): void
	{
		$database = $this->database;
		$table = $database->dialect()->quoteIdentifier($database->table($this->table)->qualifiedName());
		$database->sql("CREATE TRIGGER note_after_update AFTER UPDATE ON {$table}
			BEGIN UPDATE {$table} SET {$assignment} WHERE note_key = NEW.note_key; END");
	}

	/** @return list<array<string, mixed>> */
	private function rows(): array
	{
		return $this->database->table($this->table)->select('tenant_id', 'title')->orderBy('note_key')->fetchAll();
	}
}
