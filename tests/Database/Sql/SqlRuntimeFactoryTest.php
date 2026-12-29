<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Sql;

use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapper\MapperInterface;
use ON\Data\Mapper\MappingBranch;
use ON\Data\Mapper\MappingOptions;
use ON\Database\ConnectionConfig;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\CustomFieldType;

#[RequiresPhpExtension('pdo_sqlite')]
final class SqlRuntimeFactoryTest extends TestCase
{
	public function testConnectAppliesPrefixToReadsAndWritesWithReturningDisabled(): void
	{
		$runtime = (new SqlRuntimeFactory())->connect(new ConnectionConfig(
			'sqlite::memory:',
			options: [PDO::ATTR_TIMEOUT => 2],
			tablePrefix: 'app_',
			insertReturning: false,
		));
		$session = $runtime->session();
		$database = $session->getDatabase();
		$database->sql("CREATE TABLE app_users (id INTEGER PRIMARY KEY, name TEXT DEFAULT 'Ada')");
		$users = (new Definitions())->collection('users')->table('main.users')->primaryKey('id')
			->field('id', 'int')->generator(DatabaseGenerator::class)->end()
			->field('name', 'string')->generator(DatabaseGenerator::class)->end()
			->end()->build()->getCollection('users');

		$created = $session->create([], $users);
		self::assertTrue($session->flush());
		self::assertSame(1, $created->getKey()->getValue());
		self::assertSame('Ada', $session->recordStore->find($created->getKey())?->get('name'));
		self::assertSame(['id' => 1, 'name' => 'Ada'], $runtime->query($users)->fetchOne(1));
	}

	public function testCreateUsesTheSuppliedPdo(): void
	{
		$pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_CASE => PDO::CASE_UPPER]);
		$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$runtime = (new SqlRuntimeFactory())->create($pdo);
		$users = (new Definitions())->collection('users')
			->primaryKey('id')
			->field('id', 'int')->generator(DatabaseGenerator::class)->end()
			->field('name', 'string')->end()
			->end()->build()->getCollection('users');

		$session = $runtime->session();
		$created = $session->create(['name' => 'Ada'], $users);
		self::assertTrue($session->flush());
		self::assertSame(1, $created->getKey()->getValue());
		self::assertSame('Ada', $pdo->query('SELECT name FROM users')->fetchColumn());
		self::assertSame(['id' => 1, 'name' => 'Ada'], $runtime->query($users)->fetchOne());
	}

	public function testCustomGatewayConvertsWritesQueryLiteralsAndResults(): void
	{
		$database = Database::fromPdo(new PDO('sqlite::memory:'));
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$users = (new Definitions())->collection('users')->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'custom')->end()
			->end()->build()->getCollection('users');
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(CustomFieldType::class);
		$runtime = SqlRuntimeFactory::fromDatabase($database, $gateway);
		self::assertSame($database, $runtime->session()->getDatabase());

		$session = $runtime->session();
		$session->create(['id' => 1, 'name' => 'Ada'], $users);
		self::assertTrue($session->flush());
		$query = $runtime->query($users);

		self::assertSame(['name' => 'ada'], $database->fetchOne('SELECT name FROM users'));
		self::assertSame(['id' => 1, 'name' => 'ADA'], $query->where($query->name->eq('Ada'))->fetchOne());
	}

	public function testSessionMapsCompositeIdentityAndChangedFieldsToPhysicalColumns(): void
	{
		$database = Database::fromPdo(new PDO('sqlite::memory:'));
		$database->sql('CREATE TABLE stored_notes (
			tenant_id INTEGER, note_id INTEGER, stored_title TEXT, PRIMARY KEY (tenant_id, note_id)
		)');
		$notes = (new Definitions())->collection('notes')->table('stored_notes')->primaryKey('tenantId', 'id')
			->field('tenantId', 'int')->column('tenant_id')->end()
			->field('id', 'int')->column('note_id')->end()
			->field('title', 'string')->column('stored_title')->end()
			->end()->build()->getCollection('notes');
		$session = SqlRuntimeFactory::fromDatabase($database)->session();
		$first = ['tenantId' => 1, 'id' => 7];
		$second = ['tenantId' => 2, 'id' => 7];
		$created = $session->create($first + ['title' => 'Draft'], $notes);
		$session->create($second + ['title' => 'Other tenant'], $notes);
		self::assertTrue($session->flush());

		$session->update(['title' => 'Ready'], $notes)->identity($first);
		self::assertTrue($session->flush());
		self::assertSame(
			[
				['tenant_id' => 1, 'note_id' => 7, 'stored_title' => 'Ready'],
				['tenant_id' => 2, 'note_id' => 7, 'stored_title' => 'Other tenant'],
			],
			$database->fetchAll('SELECT * FROM stored_notes ORDER BY tenant_id'),
		);

		$session->delete($created);
		self::assertTrue($session->flush());
		self::assertSame(
			[['tenant_id' => 2, 'note_id' => 7, 'stored_title' => 'Other tenant']],
			$database->fetchAll('SELECT * FROM stored_notes ORDER BY tenant_id'),
		);
	}

	#[TestWith(['1.25'])]
	#[TestWith(['123456789012345.6789'])]
	public function testSqliteDecimalFieldRoundTripsExactValues(string $amount): void
	{
		$pdo = new PDO('sqlite::memory:');
		$runtime = (new SqlRuntimeFactory())->create($pdo);
		$payments = (new Definitions())->collection('payments')->primaryKey('id')
			->field('id', 'int')->end()
			->field('amount', 'decimal')->end()
			->end()->build()->getCollection('payments');
		$pdo->exec('CREATE TABLE payments (id INTEGER PRIMARY KEY, amount TEXT)');

		$session = $runtime->session();
		$session->create(['id' => 1, 'amount' => $amount], $payments);
		self::assertTrue($session->flush());

		self::assertSame(['id' => 1, 'amount' => $amount], $runtime->query($payments)->fetchOne(1));
	}

	public function testRuntimeUsesCustomResultMapperAcrossReadEntryPoints(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$pdo->exec("INSERT INTO users VALUES (1, 'Ada')");
		$users = (new Definitions())->collection('users')->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->end()->build()->getCollection('users');
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(RuntimeUserMapper::class);
		$runtime = (new SqlRuntimeFactory())->create($pdo, $gateway);

		$query = $runtime->query($users);
		$query->select($query->id, $query->name)->to(RuntimeMappedUser::class);
		$expected = new RuntimeMappedUser(1, 'ADA');
		self::assertEquals([$expected], $query->fetchAll());
		self::assertEquals($expected, $query->fetchOne(1));
		self::assertEquals([$expected], iterator_to_array($query->copy()->iterate(), false));
		$schema = $query->getRepresentationSchema();
		self::assertEquals($expected, $runtime->query($schema)->to(RuntimeMappedUser::class)->fetchOne());
		self::assertSame($gateway, $runtime->getGateway());
	}
}

final class RuntimeMappedUser
{
	public function __construct(public int $id, private string $name)
	{
	}
}

final class RuntimeUserMapper implements MapperInterface
{
	public static function canMap(mixed $source, MappingOptions $options): bool
	{
		return is_array($source) && isset($source['id'], $source['name']);
	}

	public function map(MappingBranch $context): mixed
	{
		/** @var array{id: int, name: string} $source */
		$source = $context->getSource();
		$context->write('id', $source['id']);
		$context->write('name', strtoupper($source['name']));

		return $context->getResult();
	}
}
