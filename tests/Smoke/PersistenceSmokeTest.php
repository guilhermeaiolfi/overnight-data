<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use ON\Data\Definition\Definitions;
use ON\Data\ORM\Hook\FinishHook;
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

		$session = $harness->database->session($registry);
		$dto = (object) ['name' => 'Ada Lovelace', 'id' => null];
		$query = $session->query($users);
		$session->create($dto, $query->select($query->id, $query->name)->getRepresentationSchema());

		$session->flush();

		$generatedId = $dto->id;
		self::assertIsInt($generatedId);
		self::assertGreaterThan(0, $generatedId);
		$record = $session->recordStore->find($users->getKey($generatedId));
		self::assertSame($generatedId, $record?->get('id'));
		$commitStates = [];
		$session->on(FinishHook::Finished, static function (bool $committed) use (&$commitStates): void {
			$commitStates[] = $committed;
		});
		self::assertTrue($session->flush());
		self::assertSame([false], $commitStates);
		self::assertSame($generatedId, $dto->id);

		$row = $harness->fetchRow('SELECT full_name FROM app_users WHERE user_id = ?', [$generatedId]);
		self::assertSame(['full_name' => 'Ada Lovelace'], $row);
	}
}
