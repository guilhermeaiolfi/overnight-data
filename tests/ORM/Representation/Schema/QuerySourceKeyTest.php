<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation\Schema;

use ON\Data\Definition\Definitions;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationFieldRole;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

final class QuerySourceKeyTest extends TestCase
{
	#[TestWith([true, ['id' => 1, 'name' => 'Acme', 'company.id' => 5], 5])]
	#[TestWith([true, ['id' => 1, 'name' => null], null])]
	#[TestWith([false, ['id' => 1, 'name' => null, 'company.id' => 5], null])]
	/** @param array<string, mixed> $row */
	public function testTrackingRequiresTheSourceQualifiedIdentityPath(bool $bindIdentity, array $row, ?int $companyId): void
	{
		$definitions = new Definitions();
		$definitions->collection('companies')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$schema = new RepresentationSchema($users);
		$schema->addField(new FieldNode('id', $users, 'id'));
		$schema->addField(new FieldNode('name', $companies, 'name', sourcePath: ['company']));
		if ($bindIdentity) {
			$schema->addField(new FieldNode(
				'company.id',
				$companies,
				'id',
				writable: false,
				sourcePath: ['company'],
				role: RepresentationFieldRole::Implicit,
			));
		}

		$session = SqliteMemoryHarness::create()->database->session($registry);
		$dto = (object) ['id' => 1, 'name' => $row['name']];
		$session->track(new SelectQuery($users), $schema, [FetchedRow::fromFlat($schema, $row)], [$dto]);
		$tracked = $session->representations->trackedOf($dto);
		self::assertNotNull($tracked);
		self::assertSame(
			$companyId === null ? null : ['id' => $companyId],
			$tracked->recordForSourceKey('company')?->primaryKeyMap(),
		);
	}
}
