<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Query;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Query\SelectQuery;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;
use Tests\ON\Data\Support\StubQueryRowProjector;

final class WritableFlatRelatedFieldExportTest extends TestCase
{
	public function testWritableFlatRelatedFieldEditFlushesUpdateToRelatedCollection(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, company_id INTEGER, name TEXT)');
		$db->exec('CREATE TABLE companies (id INTEGER PRIMARY KEY, name TEXT)');
		$db->exec("INSERT INTO users VALUES (1, 5, 'Ada')");
		$db->exec("INSERT INTO companies VALUES (5, 'Acme'), (6, 'Other')");
		$session = $db->database->session($registry);
		$query = $session->query($users);
		$query->select($query->id, $query->company->name->as('name'));

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();

		self::assertInstanceOf(stdClass::class, $user);
		self::assertSame(1, $user->id);
		self::assertSame('Acme', $user->name);
		self::assertFalse(property_exists($user, 'company'));
		$this->assertInternalSelectionsAreNotExported($query, $user);

		$user->name = 'Dell';
		self::assertTrue($session->flush());
		self::assertSame([['id' => 5, 'name' => 'Dell'], ['id' => 6, 'name' => 'Other']], $db->sql->fetchAll('SELECT id, name FROM companies ORDER BY id'));
		self::assertSame([['id' => 1, 'company_id' => 5, 'name' => 'Ada']], $db->sql->fetchAll('SELECT id, company_id, name FROM users'));
	}

	public function testMissingCompanyIdentityRejectsNonNullRelatedValue(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$session = SqliteMemoryHarness::create()->database->session();
		$query = new SelectQuery($users, new FlatCompanyUserQueryExecutorWithoutCompanyId());
		$query->select($query->id, $query->company->name->as('name'));

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('missing primary key identity');
		$query->to(stdClass::class)->writable($session)->fetchOne();
	}

	public function testWritableFlatProjectionCompilesInternalIdentitySelectionBeforeExecutorFetch(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$session = SqliteMemoryHarness::create()->database->session();
		$query = new SelectQuery($users, new AssertingInternalCompanyIdSelectionExecutor());
		$query->select($query->id, $query->company->name->as('name'));

		$user = $query->to(stdClass::class)->writable($session)->fetchOne();

		self::assertInstanceOf(stdClass::class, $user);
		self::assertNotNull($session->representations->getRepresentation($user));
		self::assertSame(1, $user->id);
		self::assertSame('Acme', $user->name);
		$this->assertInternalSelectionsAreNotExported($query, $user);
	}

	private function assertInternalSelectionsAreNotExported(SelectQuery $query, stdClass $user): void
	{
		self::assertSame(['id', 'name'], array_keys(get_object_vars($user)));
		self::assertCount(2, $query->getSelections()->getAll());
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();

		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('company_id', 'int')->end()
			->field('name', 'string')->end();

		$definitions->collection('companies')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$definitions->getCollection('users')
			->belongsTo('company', 'companies')
			->innerKey('company_id')
			->outerKey('id');
		$registry = $definitions->build();

		return $registry;
	}
}

final class FlatCompanyUserQueryExecutorWithoutCompanyId implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return [$this->fetchOne($query) ?? []];
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return StubQueryRowProjector::project($query, [
			'id' => 1,
			'company.name' => 'Acme',
		]);
	}

	public function iterate(SelectQuery $query): iterable
	{
		yield from $this->fetchAll($query);
	}
}

final class AssertingInternalCompanyIdSelectionExecutor implements QueryExecutorInterface
{
	public function fetchAll(SelectQuery $query): array
	{
		return [$this->fetchOne($query) ?? []];
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		$foundCompanyId = false;

		foreach ($query->getSelections()->getAll() as $selection) {
			$fieldRef = $selection->getFieldRef();

			if ($fieldRef !== null && $fieldRef->getPath() === ['company', 'id']) {
				$foundCompanyId = true;
			}
		}

		if (! $foundCompanyId) {
			throw new AssertionFailedError('Expected related-source identity selection before query execution.');
		}

		return StubQueryRowProjector::project($query, [
			'id' => 1,
			'company.name' => 'Acme',
			'company.id' => 5,
		]);
	}

	public function iterate(SelectQuery $query): iterable
	{
		yield from $this->fetchAll($query);
	}
}
