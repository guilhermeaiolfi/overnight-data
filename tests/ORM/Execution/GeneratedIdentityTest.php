<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Database\ConnectionInterface;
use ON\Database\Database;
use ON\Database\DatabaseFamily;
use ON\Database\Exception\UniqueConstraintViolation;
use ON\Database\Exception\UnsupportedOperationException;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class GeneratedIdentityTest extends TestCase
{
	private function planLink(Session $session, CollectionInterface $links, string $field): void
	{
		$session->forCollection($links)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $plan) use ($field): void {
			$values = $change->values->getAll();
			$plan->replacePrimaryCommand($change, Command::link($change->getRecord(), [$field => $values[$field]], $values));
		});
	}

	public function testPostgresUsesThePhysicalPrimaryKeyFromReturning(): void
	{
		$connection = $this->connection(DatabaseFamily::PostgreSQL);
		$connection->expects(self::never())->method('execute');
		$connection->expects(self::never())->method('lastInsertId');
		$connection->expects(self::exactly(3))->method('fetchAll')->willReturnCallback(static function (string $sql, array $params): array {
			if (str_contains($sql, 'pg_catalog.pg_constraint')) {
				return [['attname' => 'note_key']];
			}
			if (str_starts_with($sql, 'INSERT')) {
				self::assertSame('INSERT INTO "notes" ("title") VALUES (?) RETURNING "note_key"', $sql);
				self::assertSame(['draft'], $params);
			} else {
				self::assertStringContainsString('WHERE "notes"."note_key" = ?', $sql);
				self::assertSame('42', $params[0]);
			}

			return [['note_key' => '42']];
		});

		[$session, $notes] = $this->fixture(new Database($connection), declaredIdentity: false);
		$outcome = null;
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$outcome): void {
			$outcome = $outcomes[0];
		});
		$intent = $session->create(['title' => 'draft'], $notes);

		self::assertTrue($session->flush());
		self::assertSame(42, $intent->getInternalRecord()->get('noteId'));
		self::assertInstanceOf(Outcome::class, $outcome);
		self::assertEquals($notes->getKey(42), $outcome->generatedKey);
		self::assertSame(['title' => 'draft', 'noteId' => 42], $outcome->getRows()[0]);
	}

	public function testDatabaseOwnsIdentityRecoveryEvenWhenTheFieldNamesASequence(): void
	{
		$connection = $this->connection(DatabaseFamily::MySQL);
		$connection->expects(self::once())->method('execute')->willReturn(1);
		$connection->expects(self::once())->method('lastInsertId')->with(null)->willReturn('7');
		$connection->expects(self::exactly(2))->method('fetchAll')->willReturn(
			[['key_name' => 'note_key', 'engine' => 'InnoDB', 'extra' => 'auto_increment']],
			[['note_key' => 7]],
		);
		[$session, $notes] = $this->fixture(new Database($connection), sequence: 'notes_id_seq');
		$intent = $session->create(['title' => 'draft'], $notes);

		self::assertTrue($session->flush());
		self::assertSame(7, $intent->getKey()->getValue());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testZeroGeneratedKeyCanReadBackDefaultsAndIdentifyTheSameRecord(): void
	{
		$database = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: false);
		$database->sql('CREATE TABLE notes (note_key INTEGER PRIMARY KEY, title TEXT, db_stamp INTEGER DEFAULT 17)');
		$database->sql("INSERT INTO notes (note_key, title) VALUES (-1, 'previous')");
		[$session, $notes] = $this->fixture($database, generatedStamp: true);
		$intent = $session->create(['title' => 'draft'], $notes);

		self::assertTrue($session->flush());
		self::assertSame(0, $intent->getKey()->getValue());
		self::assertSame(17, $intent->getInternalRecord()->get('stamp'));
		self::assertSame($intent->getInternalRecord(), $session->recordStore->find($notes->getKey(0)));
	}

	public function testMySqlReadsGeneratedFieldsByTheGeneratedPrimaryKey(): void
	{
		$connection = $this->connection(DatabaseFamily::MySQL);
		$connection->expects(self::once())->method('execute')->with(
			'INSERT INTO `notes` (`title`) VALUES (?)',
			['draft'],
		)->willReturn(1);
		$connection->expects(self::once())->method('lastInsertId')->willReturn('42');
		$connection->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(static function (string $sql, array $params): array {
			if (str_contains($sql, 'information_schema')) {
				return [['key_name' => 'note_key', 'engine' => 'InnoDB', 'extra' => 'auto_increment']];
			}
			self::assertStringContainsString('`note_key`', $sql);
			self::assertStringContainsString('`db_stamp`', $sql);
			self::assertStringContainsString('WHERE', $sql);
			self::assertSame(42, $params[0]);

			return [['note_key' => 42, 'db_stamp' => '17']];
		});

		[$session, $notes] = $this->fixture(new Database($connection), generatedStamp: true);
		$intent = $session->create(['title' => 'draft'], $notes);

		self::assertTrue($session->flush());
		self::assertSame(42, $intent->getInternalRecord()->get('noteId'));
		self::assertSame(17, $intent->getInternalRecord()->get('stamp'));
	}

	public function testMySqlWithAnExplicitKeyAndNoReturnNeedsOnlyTheInsert(): void
	{
		$connection = $this->connection(DatabaseFamily::MySQL);
		$connection->expects(self::once())->method('execute')->with(
			'INSERT INTO `notes` (`note_key`, `title`) VALUES (?, ?)',
			[42, 'draft'],
		)->willReturn(1);
		$connection->expects(self::never())->method('lastInsertId');
		$connection->expects(self::never())->method('fetchAll');
		[$session, $notes] = $this->fixture(new Database($connection));
		$intent = $session->create(['noteId' => 42, 'title' => 'draft'], $notes);

		self::assertTrue($session->flush());
		self::assertSame(42, $intent->getInternalRecord()->get('noteId'));
	}

	public function testMySqlReturnsExplicitFieldsByTheSuppliedPrimaryKey(): void
	{
		$connection = $this->connection(DatabaseFamily::MySQL);
		$connection->expects(self::once())->method('execute')->with(
			'INSERT INTO `notes` (`note_key`, `title`) VALUES (?, ?)',
			[42, 'DRAFT'],
		)->willReturn(1);
		$connection->expects(self::never())->method('lastInsertId');
		$connection->expects(self::exactly(2))->method('fetchAll')->willReturnCallback(static function (string $sql, array $params): array {
			if (str_contains($sql, 'information_schema')) {
				return [['key_name' => 'note_key', 'engine' => 'InnoDB', 'extra' => 'auto_increment']];
			}
			self::assertStringContainsString('FROM `notes`', $sql);
			self::assertStringContainsString('WHERE', $sql);
			self::assertSame(42, $params[0]);

			return [['title' => 'draft']];
		});
		[$session, $notes] = $this->fixture(new Database($connection));
		$session->on(CommandHook::Enrich, static function (Command $command): void {
			$command->returning->add('title');
		});
		$intent = $session->create(['noteId' => 42, 'title' => 'DRAFT'], $notes);

		self::assertTrue($session->flush());
		self::assertSame('draft', $intent->getInternalRecord()->get('title'));
	}

	public function testMySqlRejectsReturningWithoutAStableKeyBeforeWriting(): void
	{
		$connection = $this->connection(DatabaseFamily::MySQL);
		$connection->expects(self::never())->method('execute');
		$connection->expects(self::never())->method('lastInsertId');
		$connection->expects(self::exactly(2))->method('fetchAll')->willReturn(
			[['key_name' => 'note_key', 'engine' => 'InnoDB', 'extra' => '']],
			[],
		);
		[$session, $notes] = $this->fixture(new Database($connection), generatedStamp: true, keyType: 'string');
		$session->on(CommandHook::Enrich, static function (Command $command): void {
			$command->returning->add('stamp');
		});
		$session->create(['title' => 'draft'], $notes);

		$this->expectException(UnsupportedOperationException::class);
		$session->flush();
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	#[TestWith(['title'])]
	#[TestWith(['*'])]
	public function testSqliteReturnsRequestedValuesAfterAnInsertTrigger(string $returning): void
	{
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE notes (note_key INTEGER PRIMARY KEY, title TEXT)');
		$database->sql('CREATE TRIGGER normalize_note AFTER INSERT ON notes
			BEGIN UPDATE notes SET title = lower(NEW.title) WHERE note_key = NEW.note_key; END');
		[$session, $notes] = $this->fixture($database);
		$session->on(CommandHook::Enrich, static function (Command $command) use ($returning): void {
			$command->returning->add($returning);
		});
		$outcome = null;
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$outcome): void {
			$outcome = $outcomes[0];
		});

		$intent = $session->create(['title' => 'DRAFT'], $notes);
		self::assertTrue($session->flush());
		self::assertSame('draft', $intent->getInternalRecord()->get('title'));
		self::assertSame(1, $intent->getInternalRecord()->get('noteId'));
		self::assertSame(['title' => 'draft', 'noteId' => 1], $outcome?->getFirstRow());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testExistingLinkResolvesTheExistingIdentityByADeclaredUniqueKey(): void
	{
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE notes (note_key INTEGER PRIMARY KEY, title TEXT UNIQUE, db_stamp INTEGER)');
		$database->sql("INSERT INTO notes VALUES (42, 'draft', 17)");
		[$session, $notes] = $this->fixture($database, generatedStamp: true, uniqueTitle: true);
		$this->planLink($session, $notes, 'title');
		$outcome = null;
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$outcome): void {
			$outcome = $outcomes[0];
		});

		$intent = $session->create(['title' => 'draft'], $notes);
		self::assertTrue($session->flush());
		self::assertSame(42, $intent->getInternalRecord()->get('noteId'));
		self::assertSame(17, $intent->getInternalRecord()->get('stamp'));
		self::assertSame(0, $outcome?->affectedRows);
		self::assertSame(1, $outcome?->matchedRows);
		self::assertNull($outcome?->generatedKey);
		self::assertSame([['note_key' => 42]], $database->fetchAll('SELECT note_key FROM notes'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSqliteReturningPublishesTheNamedKeyAndKeepsTriggerReadback(): void
	{
		$pdo = new class ('sqlite::memory:') extends PDO {
			public function lastInsertId(?string $name = null): string|false
			{
				throw new RuntimeException('The INSERT already returned the identity.');
			}
		};
		$database = Database::fromPdo($pdo);
		$database->sql('CREATE TABLE notes (note_key INTEGER PRIMARY KEY, title TEXT, db_stamp INTEGER DEFAULT 0)');
		$database->sql('CREATE TRIGGER stamp_note AFTER INSERT ON notes
			BEGIN UPDATE notes SET db_stamp = 17 WHERE note_key = NEW.note_key; END');
		[$session, $notes] = $this->fixture($database, generatedStamp: true);
		$intent = $session->create(['title' => 'draft'], $notes);

		self::assertTrue($session->flush());
		self::assertSame(1, $intent->getInternalRecord()->get('noteId'));
		self::assertSame(17, $intent->getInternalRecord()->get('stamp'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testDatabaseDiscoversAnAlternateKeyWithoutAnOrmIndex(): void
	{
		$pdo = new class ('sqlite::memory:') extends PDO {
			public function lastInsertId(?string $name = null): string|false
			{
				throw new RuntimeException('The SQLite rowid does not identify the text primary key.');
			}
		};
		$database = Database::fromPdo($pdo, insertReturning: false);
		$database->sql("CREATE TABLE notes (
			note_key TEXT PRIMARY KEY DEFAULT '0042',
			title TEXT UNIQUE, db_stamp INTEGER DEFAULT 17
		)");
		[$session, $notes] = $this->fixture($database, generatedStamp: true, keyType: 'string');
		$intent = $session->create(['title' => 'draft'], $notes);

		self::assertTrue($session->flush());
		self::assertSame('0042', $intent->getInternalRecord()->get('noteId'));
		self::assertSame(17, $intent->getInternalRecord()->get('stamp'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSqliteWithoutReturningRollsBackWhenAStableKeyIsUnavailable(): void
	{
		$database = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: false);
		$database->sql("CREATE TABLE notes (note_key TEXT PRIMARY KEY DEFAULT '0042', title TEXT, db_stamp INTEGER DEFAULT 17)");
		[$session, $notes] = $this->fixture($database, generatedStamp: true, keyType: 'string');
		$intent = $session->create(['title' => 'draft'], $notes);

		try {
			$session->flush();
			self::fail('Expected the generated values to require a stable key.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString('stable unique key', $failure->getMessage());
		}

		self::assertFalse($intent->hasKey());
		self::assertSame([], $database->fetchAll('SELECT * FROM notes'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testAnOrmOnlyUniqueIndexCannotProveDatabaseUniqueness(): void
	{
		$database = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: false);
		$database->sql("CREATE TABLE notes (note_key TEXT PRIMARY KEY DEFAULT '0042', title TEXT, db_stamp INTEGER DEFAULT 17)");
		$database->sql("INSERT INTO notes (note_key, title) VALUES ('other', 'draft')");
		[$session, $notes] = $this->fixture($database, generatedStamp: true, keyType: 'string', uniqueTitle: true);
		$intent = $session->create(['title' => 'draft'], $notes);

		try {
			$session->flush();
			self::fail('The physical table has no unique title index.');
		} catch (UnsupportedOperationException $failure) {
			self::assertStringContainsString('stable unique key', $failure->getMessage());
		}

		self::assertFalse($intent->hasKey());
		self::assertSame([['note_key' => 'other']], $database->fetchAll('SELECT note_key FROM notes'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSqliteReadbackDoesNotBypassWriteScopes(): void
	{
		$database = Database::fromPdo(new PDO('sqlite::memory:'), insertReturning: false);
		$database->sql('CREATE TABLE notes (note_key INTEGER PRIMARY KEY, title TEXT, db_stamp INTEGER DEFAULT 17)');
		$scope = new Scope('drafts', static fn (FieldSourceInterface $source) => $source->field('stamp')->eq(99), required: true);
		[$session, $notes] = $this->fixture($database, generatedStamp: true, scope: $scope);
		$intent = $session->create(['title' => 'draft'], $notes);

		try {
			$session->flush();
			self::fail('Expected the write scope to reject the inserted row.');
		} catch (AccessDeniedException) {
			self::assertFalse($intent->hasKey());
			self::assertSame([], $database->fetchAll('SELECT * FROM notes'));
		}
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	#[TestWith([true, true])]
	#[TestWith([true, false])]
	#[TestWith([false, true])]
	public function testDependentWritesUseTheActualCompositeKeyAfterRollbackAndRetry(bool $recover, bool $submitLabel): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE parents (tenant INTEGER, row_no INTEGER DEFAULT 17, code TEXT UNIQUE, label TEXT, PRIMARY KEY (tenant, row_no))');
		$db->sql('CREATE TABLE copies (id INTEGER PRIMARY KEY, tenant INTEGER, parent INTEGER, label TEXT)');
		$definitions = new Definitions();
		$parent = $definitions->collection('parents')->primaryKey('tenant', 'number');
		$parent->field('tenant', 'int');
		$parent->field('number', 'int')->column('row_no');
		$parent->field('code', 'string');
		$parent->index('code', unique: true);
		$parent->field('label', 'string');
		$copy = $definitions->collection('copies')->primaryKey('id');
		$copy->field('id', 'int');
		$copy->field('tenant', 'int');
		$copy->field('parent', 'int');
		$copy->field('label', 'string');
		$registry = $definitions->build();
		$parents = $registry->getCollection('parents');
		$session = new Session($db, $registry);
		$this->planLink($session, $parents, 'code');
		$committed = [];
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$committed): void {
			$committed = $outcomes;
		});
		$input = ['tenant' => 1, 'code' => 'abc'];
		if ($submitLabel) {
			$input['label'] = 'new';
		}
		if ($recover) {
			$db->sql("INSERT INTO parents VALUES (2, 42, 'abc', 'stored')");
			$input['number'] = 99;
		}
		$intent = $session->create($input, $parents);
		$pending = $intent->getInternalRecord();
		$session->create([
			'id' => 1,
			'tenant' => $intent->ref('tenant'),
			'parent' => $intent->ref('number'),
			'label' => $intent->ref('label'),
		], $registry->getCollection('copies'));

		self::assertNull($intent->getKey());
		self::assertFalse($session->flush(forceRollback: true));
		self::assertNull($intent->getKey());
		self::assertSame([], $db->fetchAll('SELECT * FROM copies'));
		self::assertSame([], $session->recordStore->query($parents)->getAll());
		self::assertTrue($session->flush());
		$key = $recover ? ['tenant' => 2, 'number' => 42] : ['tenant' => 1, 'number' => 17];
		self::assertSame($recover, $committed[0]->wasRecovered());
		self::assertSame(! $recover, $committed[0]->wasInserted());
		self::assertSame($key, $committed[0]->getKey()->getValues());
		self::assertSame($key, $intent->getKey()->getValues());
		self::assertNull($pending->getKey());
		self::assertSame($intent->getInternalRecord(), $session->recordStore->find($parents->getKey($key)));
		self::assertSame([['tenant' => $key['tenant'], 'parent' => $key['number'], 'label' => $recover ? 'stored' : 'new']], $db->fetchAll('SELECT tenant, parent, label FROM copies'));
		self::assertTrue($session->flush());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testMatchPublishesTheStoredIdentityEvenWhenTheProposedIdBelongsToAnotherRow(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (note_key INTEGER PRIMARY KEY, title TEXT UNIQUE)');
		$db->sql("INSERT INTO notes VALUES (1, 'first'), (2, 'second')");
		[$session, $notes] = $this->fixture($db, uniqueTitle: true);
		$this->planLink($session, $notes, 'title');
		$intent = $session->create(['noteId' => 1, 'title' => 'second'], $notes);

		self::assertTrue($session->flush());
		self::assertSame(2, $intent->getKey()->getValue());
		self::assertSame($intent->getInternalRecord(), $session->recordStore->find($notes->getKey(2)));
		self::assertNull($session->recordStore->find($notes->getKey(1)));
		self::assertTrue($session->flush());
		self::assertSame([
			['note_key' => 1, 'title' => 'first'],
			['note_key' => 2, 'title' => 'second'],
		], $db->fetchAll('SELECT * FROM notes ORDER BY note_key'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testUnrelatedConflictNeverPublishesAResult(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (note_key INTEGER PRIMARY KEY, title TEXT UNIQUE)');
		$db->sql("INSERT INTO notes VALUES (1, 'first'), (2, 'second')");
		[$session, $notes] = $this->fixture($db, uniqueTitle: true);
		$this->planLink($session, $notes, 'title');
		$intent = $session->create(['noteId' => 1, 'title' => 'other'], $notes);

		try {
			$session->flush();
			self::fail('The conflict must fail.');
		} catch (UniqueConstraintViolation $error) {
			self::assertStringContainsString('UNIQUE constraint failed', $error->getMessage());
		}
		self::assertNull($intent->getKey());
		self::assertTrue($session->recordStore->query($notes)->isEmpty());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testRecoveryChecksTheStoredRowAgainstTheWriteScope(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (note_key INTEGER PRIMARY KEY, title TEXT UNIQUE, db_stamp INTEGER)');
		$db->sql("INSERT INTO notes VALUES (42, 'draft', 17)");
		$scope = new Scope('drafts', static fn (FieldSourceInterface $source) => $source->field('stamp')->eq(99), required: true);
		[$session, $notes] = $this->fixture($db, generatedStamp: true, uniqueTitle: true, scope: $scope);
		$this->planLink($session, $notes, 'title');
		$intent = $session->create(['noteId' => 7, 'title' => 'draft'], $notes);

		try {
			$session->flush();
			self::fail('The existing row is outside the write scope.');
		} catch (AccessDeniedException) {
			self::assertNull($intent->getKey());
			self::assertTrue($session->recordStore->query($notes)->isEmpty());
		}
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	#[TestWith([AllowAllPolicy::class, null])]
	#[TestWith([AllowAllPolicy::class, '*'])]
	#[TestWith([LimitedNotes::class, null])]
	#[TestWith([LimitedNotes::class, 'note'])]
	public function testRecoveryReadsOnlyTheRequiredProjection(string $policy, ?string $returning): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (note_id INTEGER PRIMARY KEY, title TEXT UNIQUE, internal_note TEXT, secret TEXT)');
		$db->sql("INSERT INTO notes VALUES (42, 'draft', 'stored', 'hidden')");
		$definitions = new Definitions();
		$notes = $definitions->collection('notes')->primaryKey('id')->policy($policy);
		$notes->field('id', 'int')->column('note_id')->autoIncrement(true);
		$notes->field('title', 'string');
		$notes->field('note', 'string')->column('internal_note');
		$notes->field('secret', 'string')->hidden(true);
		$notes->index('title', unique: true);
		$registry = $definitions->build();
		$notes = $registry->getCollection('notes');
		$session = DataRuntime::fromDatabase($db)->forUser(7)->session($registry);
		$this->planLink($session, $notes, 'title');
		$session->on(CommandHook::Enrich, static function (Command $command) use ($returning): void {
			if ($returning !== null) {
				$command->returning->add($returning);
			}
		});
		$outcome = null;
		$session->on(ReportHook::Committed, static function (array $results) use (&$outcome): void {
			$outcome = $results[0];
		});
		$intent = $session->create(['title' => 'draft'], $notes);
		if ($returning === 'note') {
			$this->expectException(AccessDeniedException::class);
		}
		self::assertTrue($session->flush());
		$expected = ['title' => 'draft', 'id' => 42];
		if ($returning === '*') {
			$expected['note'] = 'stored';
		}
		self::assertSame($expected, $outcome->getFirstRow());
		self::assertSame($expected, $intent->getInternalRecord()->getFields());
		self::assertSame($expected, $session->recordStore->find($notes->getKey(42))->getFields());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	#[TestWith([42])]
	#[TestWith([7])]
	public function testCreatePermissionAloneCannotRecoverAnExistingRow(int $proposedId): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE notes (id INTEGER PRIMARY KEY, title TEXT UNIQUE)');
		$db->sql("INSERT INTO notes VALUES (42, 'draft')");
		$definitions = new Definitions();
		$notes = $definitions->collection('notes')->primaryKey('id')->policy(CreateOnlyNotes::class);
		$notes->field('id', 'int')->autoIncrement(true);
		$notes->field('title', 'string');
		$notes->index('title', unique: true);
		$registry = $definitions->build();
		$notes = $registry->getCollection('notes');
		$session = DataRuntime::fromDatabase($db)->forUser(7)->session($registry);
		$this->planLink($session, $notes, 'title');
		$session->on(CommandHook::Enrich, static function (Command $command) use ($proposedId): void {
			if ($command->values->has('id')) {
				$command->requireSame('id', $proposedId);
			}
		});
		$session->create(['title' => 'new'], $notes);
		self::assertTrue($session->flush());
		$intent = $session->create(['id' => $proposedId, 'title' => 'draft'], $notes);

		try {
			$session->flush();
			self::fail('Recovery must require access to the existing row.');
		} catch (AccessDeniedException) {
			self::assertNull($intent->getKey());
			self::assertNull($session->recordStore->find($notes->getKey(42)));
		}
	}

	private function connection(DatabaseFamily $family): ConnectionInterface&MockObject
	{
		$connection = $this->createMock(ConnectionInterface::class);
		$connection->method('family')->willReturn($family);
		$transactionDepth = 0;
		$connection->method('isInTransaction')->willReturnCallback(static function () use (&$transactionDepth): bool {
			return $transactionDepth > 0;
		});
		$connection->method('transaction')->willReturnCallback(static function (callable $write) use (&$transactionDepth): mixed {
			++$transactionDepth;

			try {
				return $write();
			} finally {
				--$transactionDepth;
			}
		});

		return $connection;
	}

	/** @return array{Session, CollectionInterface} */
	private function fixture(
		Database $database,
		bool $generatedStamp = false,
		string $keyType = 'int',
		bool $uniqueTitle = false,
		?Scope $scope = null,
		bool $declaredIdentity = true,
		?string $sequence = null,
	): array {
		$definitions = new Definitions();
		$notes = $definitions->collection('notes')->primaryKey('noteId');
		$key = $notes->field('noteId', $keyType)->column('note_key');
		if ($declaredIdentity) {
			$key->generator(DatabaseGenerator::class, $sequence);
		}
		$notes->field('title', 'string');
		if ($uniqueTitle) {
			$notes->index('title', unique: true);
		}
		if ($generatedStamp) {
			$notes->field('stamp', 'int')->column('db_stamp')->generator(DatabaseGenerator::class);
		}
		$registry = $definitions->build();
		$notes = $registry->getCollection('notes');
		$scopeContext = $scope === null ? null : ScopeContext::fromSet(ScopeSet::empty()->with($notes, $scope));

		return [new Session($database, $registry, scopeContext: $scopeContext), $notes];
	}
}

final class CreateOnlyNotes extends AbstractPolicy
{
	public function create(OperationContext $context): bool
	{
		return true;
	}
}

final class LimitedNotes extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		return true;
	}

	public function readableFields(OperationContext $context): array
	{
		return ['id', 'title'];
	}
}
