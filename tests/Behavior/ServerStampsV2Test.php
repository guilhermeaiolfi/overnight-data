<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use DateTimeImmutable;
use ON\Data\Behavior\ActorId;
use ON\Data\Behavior\Blameable;
use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\Clock;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Behavior\Timestamps;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Definitions;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServerStampsV2Test extends TestCase
{
	public function testClockAndActorStampsOverrideInputAndAreUsedForSoftDeletes(): void
	{
		$clock = new class () extends Clock {
			public DateTimeImmutable $time;

			public function now(): DateTimeImmutable
			{
				return $this->time;
			}
		};
		$clock->time = new DateTimeImmutable('2026-12-24 12:00:00-03:00');
		$actors = new class () extends ActorId {
			public function resolve(mixed $user): int|string|null
			{
				return $user === null ? null : 'actor-' . (string) $user;
			}
		};
		$services = BuiltinBehaviors::resolver(clock: $clock, actors: $actors);
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE items (
			id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL,
			created_at TEXT NOT NULL, updated_at TEXT NOT NULL, deleted_at TEXT,
			created_by TEXT, updated_by TEXT
		)');
		$defs = new Definitions();
		$defs->collection('items')
			->policy(AllowAllPolicy::class)
			->use(Timestamps::class)
			->use(Blameable::class, ['type' => 'string'])
			->use(SoftDeletes::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();
		$items = $defs->build($services)->getCollection('items');
		self::assertNotNull($items);
		$runtime = (new SqlRuntimeFactory())->create($pdo)->withServices($services);
		$insert = $runtime->forUser(13)->session();
		$insert->create([
			'name' => 'initial',
			'created_at' => new DateTimeImmutable('2000-01-01 00:00:00'),
			'updated_at' => new DateTimeImmutable('2000-01-01 00:00:00'),
			'created_by' => 'forged',
			'updated_by' => 'forged',
		], $items);
		self::assertTrue($insert->flush());
		$row = $runtime->query($items)->fetchOne(1);
		self::assertIsArray($row);
		self::assertInstanceOf(DateTimeImmutable::class, $row['created_at']);
		self::assertSame('2026-12-24 12:00:00', $row['created_at']->format('Y-m-d H:i:s'));
		self::assertEquals($row['created_at'], $row['updated_at']);
		self::assertSame('actor-13', $row['created_by']);
		self::assertSame('actor-13', $row['updated_by']);

		$clock->time = new DateTimeImmutable('2026-12-24 15:00:00+02:00');
		$update = $runtime->session();
		$update->update(['name' => 'edited', 'updated_by' => 'forged'], $items)->identity(1);
		self::assertTrue($update->flush());
		$updated = $pdo->query('SELECT created_at, created_by, updated_at, updated_by FROM items')->fetch(PDO::FETCH_ASSOC);
		self::assertSame([
			'created_at' => '2026-12-24 12:00:00',
			'created_by' => 'actor-13',
			'updated_at' => '2026-12-24 15:00:00',
			'updated_by' => null,
		], $updated);

		$clock->time = new DateTimeImmutable('2026-12-24 22:00:00+00:00');
		$delete = $runtime->forUser(24)->session();
		$delete->delete($delete->identify($items, 1));
		self::assertTrue($delete->flush());
		self::assertSame(
			['2026-12-24 22:00:00', '2026-12-24 22:00:00', 'actor-24'],
			$pdo->query('SELECT deleted_at, updated_at, updated_by FROM items')->fetch(PDO::FETCH_NUM)
		);
	}

	/** @return iterable<array{string, mixed}> */
	public static function creationStamps(): iterable
	{
		yield ['created_at', new DateTimeImmutable('2026-12-24 00:00:00')];
		yield ['created_by', null];
	}

	#[DataProvider('creationStamps')]
	public function testCreationStampsRejectUpdates(string $field, mixed $value): void
	{
		$services = BuiltinBehaviors::resolver();
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, created_at TEXT, updated_at TEXT, created_by INTEGER, updated_by INTEGER)');
		$pdo->exec('INSERT INTO items (id) VALUES (1)');
		$defs = new Definitions();
		$defs->collection('items')
			->use(Timestamps::class)
			->use(Blameable::class)
			->primaryKey('id')
			->field('id', 'int')->end();
		$items = $defs->build($services)->getCollection('items');
		self::assertNotNull($items);
		$session = (new SqlRuntimeFactory())->create($pdo)->withServices($services)->session();
		$session->update([$field => $value], $items)->identity(1);

		$this->expectException(AccessDeniedException::class);
		$session->flush();
	}
}
