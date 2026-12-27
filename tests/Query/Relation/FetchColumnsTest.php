<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query\Relation;

use ON\Data\Definition\Definitions;
use ON\Data\Query\Exception\LoadRuntimeException;
use ON\Data\Query\Relation\FetchColumns;
use ON\Data\Query\Relation\FetchMapping;
use ON\Data\Query\Relation\RootLoadBranch;
use ON\Data\Query\SelectQuery;
use PHPUnit\Framework\TestCase;

final class FetchColumnsTest extends TestCase
{
	public function testRequiredFieldsRejectMissingAliasesEvenWhenTheLogicalNameIsPresent(): void
	{
		$columns = new FetchColumns();
		$columns->bindField('id', 'c1');
		self::assertSame([['id' => 1], []], $columns->extractRequired(['c1' => 1]));
		$columns->bindField('title', 'c2');
		self::assertSame([['id' => 1, 'title' => null], []], $columns->extractRequired(['c1' => 1, 'c2' => null]));
		$this->expectException(LoadRuntimeException::class);
		$this->expectExceptionMessage('"title"');
		$columns->extractRequired(['c1' => 1, 'title' => 'unplanned']);
	}

	public function testBranchFieldsAndRepeatedFlatProjectionsOccupyDistinctDestinations(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('c0', 'string')->column('label');
		$users->field('companyId', 'int')->column('company_id');
		$users->belongsTo('company', 'companies')->innerKey('companyId')->outerKey('id');
		$company = $definitions->collection('companies')->primaryKey('id');
		$company->field('id', 'int');
		$company->field('name', 'string');
		$query = new SelectQuery($definitions->build()->getCollection('users'));
		$query->select($query->company->name->as('company.name'), $query->company->name->as('employer'), 'c0', 'id');
		$branch = new RootLoadBranch($query);
		$mapping = new FetchMapping();
		$mapping->planBranch($branch, $query->projection(), includeIdentity: false);
		$columns = $mapping->columnsFor($branch);
		$alias = $columns->projectionAlias('company.name');
		self::assertSame('c0', $alias);
		self::assertSame($alias, $columns->projectionAlias('employer'));
		self::assertSame(['c0', 'id'], array_keys($branch->getColumns()));
		$row = [$branch->getColumns()['c0'] => 'Ada', $branch->getColumns()['id'] => 7, 'other' => 'ignored'];
		$fields = ['c0' => 'Ada', 'id' => 7];
		self::assertSame([$fields, []], $columns->extract($row));
		self::assertSame($fields, $branch->extractRow($row + [$alias => 'Acme']));
		self::assertSame([$fields, ['c0' => null]], $columns->extractRequired($row + [$alias => null]));
		self::assertSame([$fields, ['c0' => 'Acme']], $columns->extractRequired($row + [$alias => 'Acme']));
		$this->expectException(LoadRuntimeException::class);
		$this->expectExceptionMessage('"company.name"');
		$columns->extractRequired($row);
	}
}
