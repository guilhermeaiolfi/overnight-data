<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use ON\Data\Database\Sql\SqlCommandExecutor;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Persistence\CommandExecutor;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Session;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class PersistenceSmokeTest extends TestCase
{
	public function testDocumentedNewRecordFlushMergesGeneratedIdAndPersistsRow(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE app_users (user_id INTEGER PRIMARY KEY AUTOINCREMENT, full_name TEXT)');

		$definitions = new Definitions();
		$users = $definitions
			->collection('users')
			->table('app_users')
			->primaryKey('id')
			->field('id', 'int')->column('user_id')->autoIncrement(true)->end()
			->field('name', 'string')->column('full_name')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$session = new Session(new CommandExecutor(new SqlCommandExecutor($harness->connection)));

		/** @var RecordState $record */
		$record = RecordState::new($users, [
			'name' => 'Ada Lovelace',
		]);
		$session->getRecords()->add($record);

		$session->flush();

		$generatedId = $record->getValue('id');
		self::assertIsInt($generatedId);
		self::assertGreaterThan(0, $generatedId);
		self::assertTrue($record->isClean());
		self::assertSame($generatedId, $record->getValue('id'));

		$row = $harness->fetchRow('SELECT full_name FROM app_users WHERE user_id = ?', [$generatedId]);
		self::assertSame(['full_name' => 'Ada Lovelace'], $row);
	}
}
