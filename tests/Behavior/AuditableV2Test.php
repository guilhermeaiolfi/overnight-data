<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use ON\Data\Behavior\Auditable;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[RequiresPhpExtension('pdo_sqlite')]
final class AuditableV2Test extends TestCase
{
	public function testAuditsGeneratedAndCompositeIdentitiesAcrossWritesWithPhysicalAliases(): void
	{
		[$database, $runtime] = $this->setupRuntime();
		$definitions = new Definitions();
		$definitions->collection('items')->table('entries')->use(Auditable::class, ['failSilently' => false])
			->primaryKey('id')
			->field('id', 'int')->column('entry_id')->autoIncrement(true)->end()
			->field('title', 'string')->end();
		$definitions->collection('pairs')->use(Auditable::class, ['failSilently' => false])
			->primaryKey('tenant', 'code')
			->field('tenant', 'int')->column('tenant_id')->end()
			->field('code', 'string')->column('pair_code')->end()
			->field('title', 'string')->end();
		$registry = $definitions->build(BuiltinBehaviors::resolver());
		$items = $registry->getCollection('items');
		$pairs = $registry->getCollection('pairs');
		$session = $runtime->session(registry: $registry);

		$session->create(['title' => 'First'], $items);
		$session->create(['tenant' => 7, 'code' => 'a', 'title' => 'First'], $pairs);
		self::assertTrue($session->flush());
		$session->update(['title' => 'Second'], $items)->identity(1);
		$session->update(['title' => 'Second'], $pairs)->identity(['tenant' => 7, 'code' => 'a']);
		self::assertTrue($session->flush());
		$session->delete($session->identify($items, 1));
		$session->delete($session->identify($pairs, ['tenant' => 7, 'code' => 'a']));
		self::assertTrue($session->flush());

		$pairId = '{"tenant":7,"code":"a"}';
		self::assertSame([
			['collection' => 'items', 'record_id' => '1', 'action' => 'insert', 'actor_id' => '42'],
			['collection' => 'pairs', 'record_id' => $pairId, 'action' => 'insert', 'actor_id' => '42'],
			['collection' => 'items', 'record_id' => '1', 'action' => 'update', 'actor_id' => '42'],
			['collection' => 'pairs', 'record_id' => $pairId, 'action' => 'update', 'actor_id' => '42'],
			['collection' => 'items', 'record_id' => '1', 'action' => 'delete', 'actor_id' => '42'],
			['collection' => 'pairs', 'record_id' => $pairId, 'action' => 'delete', 'actor_id' => '42'],
		], $database->fetchAll('SELECT collection, record_id, action, actor_id FROM app_audit_logs ORDER BY id'));
	}

	public function testCollectiveWritesHaveNoFabricatedIdentityAndSkipZeroEffect(): void
	{
		[$database, $runtime] = $this->setupRuntime();
		$items = $this->items(true);
		$session = $runtime->session();
		$session->create(['title' => 'First'], $items);
		$session->create(['title' => 'Second'], $items);
		self::assertTrue($session->flush());
		$session->bulk($items)->all()->update(['title' => 'Updated']);
		$missing = $session->bulk($items);
		$missing->where($missing->field('title')->eq('Missing'))->delete();
		self::assertTrue($session->flush());

		self::assertSame([
			['record_id' => '1', 'action' => 'insert'],
			['record_id' => '2', 'action' => 'insert'],
			['record_id' => null, 'action' => 'update'],
		], $database->fetchAll('SELECT record_id, action FROM app_audit_logs ORDER BY id'));
	}

	public function testIgnoredAuditInsertRollsBackStrictWrite(): void
	{
		[$database, $runtime] = $this->setupRuntime();
		$database->sql('CREATE TRIGGER ignore_audit BEFORE INSERT ON app_audit_logs BEGIN SELECT RAISE(IGNORE); END');
		$session = $runtime->session();
		$session->create(['title' => 'Strict'], $this->items(false));

		try {
			$session->flush();
			self::fail('Expected an ignored audit insert to abort strict auditing.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('audit_logs', $error->getMessage());
		}
		self::assertSame([], $database->fetchAll('SELECT * FROM app_entries'));
	}

	public function testSoftDeleteAndExplicitPermissionsPreserveTheirAuditActions(): void
	{
		[$database, $runtime] = $this->setupRuntime();
		$database->sql('ALTER TABLE app_entries ADD COLUMN deleted_at TEXT');
		$definitions = new Definitions();
		$definitions->collection('items')->table('entries')
			->use(Auditable::class, ['failSilently' => false])
			->use(SoftDeletes::class)
			->primaryKey('id')
			->field('id', 'int')->column('entry_id')->autoIncrement(true)->end()
			->field('title', 'string')->end();
		$items = $definitions->build(BuiltinBehaviors::resolver())->getCollection('items');
		$session = $runtime->session();
		$session->create(['title' => 'First'], $items);
		self::assertTrue($session->flush());
		$session->delete($session->identify($items, 1));
		self::assertTrue($session->flush());
		self::assertTrue(SoftDeletes::restore($runtime, $items, 1));
		$session->delete($session->identify($items, 1));
		self::assertTrue($session->flush());
		self::assertTrue(SoftDeletes::forceDelete($runtime, $items, 1));

		self::assertSame(
			['insert', 'delete', 'Restore', 'delete', 'ForceDelete'],
			array_column($database->fetchAll('SELECT action FROM app_audit_logs ORDER BY id'), 'action'),
		);
	}

	public function testOptionalAuditFailurePreservesCommittedWrite(): void
	{
		[$database, $runtime] = $this->setupRuntime();
		$database->sql('DROP TABLE app_audit_logs');
		$session = $runtime->session();
		$session->create(['title' => 'Optional'], $this->items(true));
		self::assertTrue($session->flush());
		self::assertSame([['title' => 'Optional']], $database->fetchAll('SELECT title FROM app_entries'));
	}

	/** @return array{Database, DataRuntime} */
	private function setupRuntime(): array
	{
		$database = Database::sqliteMemory('app_');
		$database->sql('CREATE TABLE app_entries (entry_id INTEGER PRIMARY KEY AUTOINCREMENT, title TEXT NOT NULL)');
		$database->sql('CREATE TABLE app_pairs (tenant_id INTEGER, pair_code TEXT, title TEXT NOT NULL, PRIMARY KEY (tenant_id, pair_code))');
		$database->sql('CREATE TABLE app_audit_logs (id INTEGER PRIMARY KEY, collection TEXT NOT NULL, record_id TEXT, action TEXT NOT NULL, actor_id TEXT, created_at TEXT NOT NULL)');
		$runtime = DataRuntime::fromDatabase($database, behaviors: new BehaviorResolver(BuiltinBehaviors::resolver()))
			->forUser(42)->withoutAuthorization();

		return [$database, $runtime];
	}

	private function items(bool $optional): CollectionInterface
	{
		$definitions = new Definitions();
		$definitions->collection('items')->table('entries')->use(Auditable::class, ['failSilently' => $optional])
			->primaryKey('id')
			->field('id', 'int')->column('entry_id')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		return $definitions->build(BuiltinBehaviors::resolver())->getCollection('items');
	}
}
