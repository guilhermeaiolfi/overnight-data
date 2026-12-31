<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use InvalidArgumentException;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Operation\Execution;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Support\SimpleContainer;
use ON\Database\Database;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\CustomFieldType;

final class DatabaseRuntimeTest extends TestCase
{
	public function testStandaloneRuntimeSharesItsContainerAcrossDerivedSessions(): void
	{
		$runtime = DataRuntime::fromDatabase(Database::sqliteMemory());
		$default = $runtime->session()->container;
		self::assertInstanceOf(SimpleContainer::class, $default);
		self::assertSame($default, $runtime->forUser(null)->session()->container);

		$custom = new SimpleContainer();
		self::assertSame($custom, $runtime->withContainer($custom)->session()->container);
		self::assertSame($default, $runtime->session()->container);
	}

	public function testSessionRejectsConflictingContainers(): void
	{
		$this->expectException(InvalidArgumentException::class);
		new Session(Database::sqliteMemory(), container: new SimpleContainer(), execution: new Execution());
	}

	public function testDirectCompositionSharesTheDatabaseAndConversionAcrossReadsAndWrites(): void
	{
		$database = Database::sqliteMemory('app_');
		$database->sql('CREATE TABLE app_users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$registry = (new Definitions())->collection('users')->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'custom')->end()
			->end()->build();
		$users = $registry->getCollection('users');
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(CustomFieldType::class);
		$container = new SimpleContainer();
		$runtime = DataRuntime::fromDatabase($database, gateway: $gateway, container: $container);

		self::assertNull($runtime->session()->getRegistry());
		$session = $runtime->session(registry: $registry);
		self::assertInstanceOf(Session::class, $session);
		self::assertSame($registry, $session->getRegistry());
		self::assertSame($database, $session->getDatabase());
		self::assertSame($container, $session->container);

		$expected = ['id' => 1, 'name' => 'ADA'];
		$session->on(ReportHook::BeforeCommit, static function () use ($database, $runtime, $users, $expected): void {
			self::assertTrue($database->connection()->isInTransaction());
			self::assertSame($expected, $runtime->query($users)->fetchOne(1));
		});
		$session->create(['id' => 1, 'name' => 'Ada'], $users);
		self::assertTrue($session->flush());
		self::assertSame(['name' => 'ada'], $database->fetchOne('SELECT name FROM app_users'));
		self::assertSame($expected, $session->query($users)->fetchOne(1));
	}

	public function testFactoryPreservesTheScopeContextForRuntimeAndSessionQueries(): void
	{
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY)');
		$database->sql('INSERT INTO users VALUES (1), (2)');
		$users = (new Definitions())->collection('users')->primaryKey('id')
			->field('id', 'int')->end()
			->end()->build()->getCollection('users');
		$scopes = new ScopeContext(ScopeSet::empty()->with(
			$users,
			new Scope('visible', static fn ($source) => $source->field('id')->eq(1)),
		));
		$gateway = ConversionGateway::createDefault();
		$runtime = SqlRuntimeFactory::fromDatabase($database, gateway: $gateway, scopes: $scopes);

		self::assertSame($database, $runtime->session()->getDatabase());
		self::assertSame($gateway, $runtime->getGateway());
		self::assertSame($scopes, $runtime->getScopeContext());
		self::assertSame([['id' => 1]], $runtime->query($users)->fetchAll());
		self::assertSame([['id' => 1]], $runtime->session()->query($users)->fetchAll());
	}
}
