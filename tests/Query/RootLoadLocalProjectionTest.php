<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Query\SelectQuery;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Support\StubQueryRowProjector;

/**
 * Without relation loads, LoadRuntime still assembles when output names differ
 * from field names (renames / flat related fields). Stub executors return SQL
 * aliases as Cycle would after emission: root-owned columns use the output name.
 */
final class RootLoadLocalProjectionTest extends TestCase
{
	public function testRootRenamedOwnFieldUsesPlaceSelectionKey(): void
	{
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new RootLoadLocalExecutor([
				'id' => 1,
				'name' => 'Ada',
			]),
		);
		$query->select($query->id, $query->name->as('displayName'));

		self::assertSame([[
			'id' => 1,
			'displayName' => 'Ada',
		]], $query->fetchAll());
	}

	public function testRootFlatRelatedFieldUsesPlaceSelectionKey(): void
	{
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new RootLoadLocalExecutor([
				'id' => 1,
				'company.name' => 'Acme',
				'company.id' => 5,
			]),
		);
		$query->select($query->id, $query->company->name->as('companyName'));

		self::assertSame([[
			'id' => 1,
			'companyName' => 'Acme',
		]], $query->fetchAll());
	}

	public function testRootOnlyAssembledProjectionOmitsAbsentSqlAlias(): void
	{
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new RootLoadLocalExecutor([
				'id' => 1,
			]),
		);
		$query->select($query->id, $query->name->as('display'));

		$rows = $query->fetchAll();

		self::assertSame([['id' => 1]], $rows);
		self::assertArrayNotHasKey('display', $rows[0]);
		self::assertSame(['id' => 1], $query->fetchOne());
	}

	public function testRootOnlyAssembledProjectionPreservesPresentNullSqlAlias(): void
	{
		$query = new SelectQuery(
			$this->makeRegistry()->getCollection('users'),
			new RootLoadLocalExecutor([
				'id' => 1,
				'name' => null,
			]),
		);
		$query->select($query->id, $query->name->as('display'));

		$rows = $query->fetchAll();

		self::assertSame([['id' => 1, 'display' => null]], $rows);
		self::assertArrayHasKey('display', $rows[0]);
		self::assertSame(['id' => 1, 'display' => null], $query->fetchOne());
	}

	private function makeRegistry(): Registry
	{
		$definitions = new Definitions();

		$definitions->collection('companies')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('company_id', 'int')->end()
			->field('name', 'string')->end();

		$definitions->getCollection('users')
			->belongsTo('company', 'companies')
			->innerKey('company_id')
			->outerKey('id');
		$registry = $definitions->build();

		return $registry;
	}
}

final class RootLoadLocalExecutor implements QueryExecutorInterface
{
	/**
	 * @param array<string, mixed> $row
	 */
	public function __construct(
		private readonly array $row,
	) {
	}

	public function fetchAll(SelectQuery $query): array
	{
		return [StubQueryRowProjector::project($query, $this->row)];
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		return StubQueryRowProjector::project($query, $this->row);
	}

	public function iterate(SelectQuery $query): iterable
	{
		yield StubQueryRowProjector::project($query, $this->row);
	}
}
