<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation\Schema;

use ON\Data\Definition\Definitions;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;
use PHPUnit\Framework\TestCase;

final class RepresentationSourceTest extends TestCase
{
	public function testRootSourcePathKeyMatchesCanonicalRepresentationSourceKey(): void
	{
		self::assertSame(
			RepresentationFieldSchema::sourcePathKey([]),
			$this->source([])->getPathKey()
		);
	}

	public function testSingleLevelSourcePathKeyMatchesCanonicalRepresentationSourceKey(): void
	{
		self::assertSame(
			RepresentationFieldSchema::sourcePathKey(['company']),
			$this->source(['company'])->getPathKey()
		);
	}

	public function testNestedSourcePathKeyMatchesCanonicalRepresentationSourceKey(): void
	{
		self::assertSame(
			RepresentationFieldSchema::sourcePathKey(['posts', 'comments']),
			$this->source(['posts', 'comments'])->getPathKey()
		);
	}

	public function testFromRepresentationSchemaGroupsFieldsBySourcePath(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$companies = $definitions->collection('companies')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');

		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$schema->addField(new RepresentationFieldSchema('companyName', $companies, 'name', sourcePath: ['company']));
		$schema->addField(new RepresentationFieldSchema('companyId', $companies, 'id', sourcePath: ['company']));

		$sources = RepresentationSource::fromRepresentationSchema($schema);

		self::assertCount(2, $sources);
		self::assertSame([], $sources[0]->getPath());
		self::assertSame(['company'], $sources[1]->getPath());
		self::assertSame('companies', $sources[1]->getCollection()->getName());
		self::assertTrue($sources[1]->hasField('name'));
		self::assertFalse($sources[1]->hasField('companyName'));
		self::assertSame('companyName', $sources[1]->getFieldPath('name'));
		self::assertSame('companyId', $sources[1]->getFieldPath('id'));
		self::assertSame('companyName', $sources[1]->getBinding('name')?->getPath());
		self::assertSame($sources[1]->getFields()[0], $sources[1]->getBinding('name'));
	}

	public function testFirstPlacementIsTheBindingWhenTheSameFieldIsAliasedTwice(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$schema = new RepresentationSchema($users);
		$first = new RepresentationFieldSchema('name', $users, 'name');
		$second = new RepresentationFieldSchema('displayName', $users, 'name');
		$schema->addField($first);
		$schema->addField($second);

		$source = $schema->getSources()[0];
		self::assertSame([$first, $second], $source->getFields());
		self::assertSame($first, $source->getBinding('name'));
		self::assertSame('name', $source->getFieldPath('name'));
		self::assertSame($first, $schema->getFieldForSource([], 'name'));
	}

	public function testPrimaryKeyPlacePathsFollowFirstBindingInKeyOrder(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('userId', $users, 'id'));
		$schema->addField(new RepresentationFieldSchema('id', $users, 'id'));
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));

		$source = $schema->getSources()[0];
		self::assertSame(['userId'], $source->getPrimaryKeyPaths());
	}

	public function testPrimaryKeyPlacePathsKeepNullSlotsWhenAKeyIsUnbound(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));

		$source = $schema->getSources()[0];
		self::assertSame([null], $source->getPrimaryKeyPaths());
	}

	/**
	 * @param list<string> $path
	 */
	private function source(array $path): RepresentationSource
	{
		$collection = (new Definitions())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->end()->build()->getCollection('users');

		return new RepresentationSource($path, $collection, []);
	}
}
