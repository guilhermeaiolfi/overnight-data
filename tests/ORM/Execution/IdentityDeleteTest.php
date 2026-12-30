<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use ON\Data\Definition\Definitions;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Database\ConnectionConfig;
use ON\Database\Database;
use ON\Database\Schema\Builder\TableBlueprint;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class IdentityDeleteTest extends TestCase
{
	#[TestWith([false, 1])]
	#[TestWith([false, 2])]
	#[TestWith([false, 3])]
	#[TestWith([true, 1])]
	#[TestWith([true, 2])]
	#[TestWith([true, 3])]
	public function testDeleteReturnsOnlyTheScopedRowWhenTheTaggedFilterMatches(bool $mysql, int $identity): void
	{
		$database = $this->database($mysql);
		$table = 'notes_' . bin2hex(random_bytes(4));
		$database->schema()->table($table)->create(static function (TableBlueprint $table) use ($mysql): void {
			$table->column('note_key')->int()->primary()->add();
			$table->column('tenant_id')->int()->add();
			$table->column('title')->string(100)->add();
			$table->column('db_stamp')->string(10)->add();
			if ($mysql) {
				$table->engine('InnoDB');
			}
		});

		try {
			$seed = [
				['note_key' => 1, 'tenant_id' => 7, 'title' => 'remove', 'db_stamp' => '17'],
				['note_key' => 2, 'tenant_id' => 8, 'title' => 'remove', 'db_stamp' => '18'],
				['note_key' => 3, 'tenant_id' => 7, 'title' => 'keep', 'db_stamp' => '19'],
			];
			foreach ($seed as $row) {
				$database->table($table)->insert($row)->execute();
			}

			$definitions = new Definitions();
			$notes = $definitions->collection($table)->primaryKey('noteId');
			$notes->field('noteId', 'int')->column('note_key');
			$notes->field('tenant', 'int')->column('tenant_id');
			$notes->field('title', 'string');
			$notes->field('stamp', 'int')->column('db_stamp');
			$registry = $definitions->build();
			$notes = $registry->getCollection($table);
			$tenant = new Scope('policy.tenant', static fn (FieldSourceInterface $source) => $source->field('tenant')->eq(7), required: true);
			$session = new Session($database, $registry, scopeContext: ScopeContext::fromSet(ScopeSet::empty()->with($notes, $tenant)));
			$session->on(CommandHook::Enrich, static function (Command $command): void {
				$command->where($command->field('title')->eq('remove'), 'filter.title');
				$command->returning->add('stamp');
			});
			$outcome = null;
			$session->on(ReportHook::Committed, static function (array $outcomes) use (&$outcome): void {
				$outcome = $outcomes[0];
			});
			$session->delete($session->identify($notes, $identity));

			if ($identity === 1) {
				self::assertTrue($session->flush());
				self::assertInstanceOf(Outcome::class, $outcome);
				self::assertSame(1, $outcome->affectedRows);
				self::assertSame(1, $outcome->matchedRows);
				self::assertSame([['stamp' => 17]], $outcome->getRows());
				self::assertNull($session->recordStore->find($notes->getKey(['noteId' => 1])));
				$expected = [2, 3];
			} else {
				try {
					$session->flush();
					self::fail('Expected the DELETE to match no row.');
				} catch (UnexpectedValueException $failure) {
					self::assertStringContainsString('got 0', $failure->getMessage());
				}
				self::assertNull($outcome);
				$expected = [1, 2, 3];
			}
			self::assertSame($expected, array_column($database->table($table)->select('note_key')->orderBy('note_key')->fetchAll(), 'note_key'));
		} finally {
			$database->schema()->table($table)->drop(ifExists: true);
		}
	}

	private function database(bool $mysql): Database
	{
		if (! $mysql) {
			return Database::sqliteMemory('delete_key_');
		}
		$dsn = getenv('ON_DATABASE_TEST_MYSQL_DSN');
		if (! is_string($dsn) || $dsn === '') {
			self::markTestSkipped('Set ON_DATABASE_TEST_MYSQL_DSN to run on MySQL.');
		}
		$user = getenv('ON_DATABASE_TEST_MYSQL_USER');
		$password = getenv('ON_DATABASE_TEST_MYSQL_PASSWORD');

		return Database::connect(new ConnectionConfig(
			$dsn,
			is_string($user) ? $user : null,
			is_string($password) ? $password : null,
			tablePrefix: 'delete_key_',
		));
	}
}
