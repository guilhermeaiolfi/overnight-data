<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Definitions;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowTarget;
use ON\Data\ORM\Record\RecordSnapshot;
use PHPUnit\Framework\TestCase;

final class RowTargetTest extends TestCase
{
	public function testUniqueMergesMultipleFieldMapsAndCapturesOverlappingValueAgreements(): void
	{
		$definitions = new Definitions();
		$through = $definitions->collection('user_tag')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$registry = $definitions->build();
		$through = $registry->getCollection('user_tag');

		$target = RowTarget::unique(
			$through,
			['tenant_id' => 7, 'user_id' => 10],
			['tenant_id' => 8, 'tag_id' => 3],
		);

		self::assertTrue($target->isUnique());
		self::assertFalse($target->isRecord());
		self::assertSame(['tenant_id' => 7, 'user_id' => 10, 'tag_id' => 3], $target->getFields());
		self::assertSame([['field' => 'tenant_id', 'value' => 8]], $target->getValueAgreements());
	}

	public function testUniqueRejectsEmptyFieldsEmptyFieldNamesAndNullValues(): void
	{
		$definitions = new Definitions();
		$through = $definitions->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$registry = $definitions->build();
		$through = $registry->getCollection('user_tag');

		try {
			RowTarget::unique($through, []);
			self::fail('Expected empty unique row target fields to throw.');
		} catch (InvalidCommandException $exception) {
			self::assertStringContainsString('Unique row target fields cannot be empty.', $exception->getMessage());
		}

		try {
			RowTarget::unique($through, ['' => 1]);
			self::fail('Expected empty field name to throw.');
		} catch (InvalidCommandException $exception) {
			self::assertStringContainsString('Unique row target field names must be non-empty strings.', $exception->getMessage());
		}

		try {
			RowTarget::unique($through, ['user_id' => null], ['tag_id' => 3]);
			self::fail('Expected null value in first field map to throw.');
		} catch (InvalidCommandException $exception) {
			self::assertStringContainsString("Unique row target field 'user_id' for collection 'user_tag' cannot be null.", $exception->getMessage());
		}

		$this->expectException(InvalidCommandException::class);
		$this->expectExceptionMessage("Unique row target field 'tag_id' for collection 'user_tag' cannot be null.");

		RowTarget::unique($through, ['user_id' => 10], ['tag_id' => null]);
	}

	public function testInsertAndDeleteInheritTargetAgreementsWithoutDuplicationAcrossFluentModifiers(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$tags = $definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$through = $definitions->collection('user_tag')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$tags = $registry->getCollection('tags');
		$through = $registry->getCollection('user_tag');

		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$tag = RecordSnapshot::clean($tags->getKey(3), ['id' => 3]);
		$unique = RowTarget::unique(
			$through,
			['tenant_id' => 7, 'user_id' => 10],
			['tenant_id' => 8, 'tag_id' => 3],
		);

		$insert = RowEffect::insert($unique)
			->after($owner, $tag)
			->expect(ExpectedAffectedRows::exactly(1));
		self::assertSame(['tenant_id' => 7, 'user_id' => 10, 'tag_id' => 3], $insert->getValues());
		self::assertSame([['field' => 'tenant_id', 'value' => 8]], $insert->getValueAgreements());

		$withExtraAgreement = $insert->requireSameValue('user_id', 10);
		self::assertSame(
			[
				['field' => 'tenant_id', 'value' => 8],
				['field' => 'user_id', 'value' => 10],
			],
			$withExtraAgreement->getValueAgreements(),
		);

		$explicitInsert = RowEffect::insert($unique, ['tenant_id' => 7, 'user_id' => 10, 'tag_id' => 9]);
		self::assertSame(['tenant_id' => 7, 'user_id' => 10, 'tag_id' => 9], $explicitInsert->getValues());
		self::assertSame([['field' => 'tenant_id', 'value' => 8]], $explicitInsert->getValueAgreements());

		$delete = RowEffect::delete($unique)
			->expect(ExpectedAffectedRows::zeroOrOne())
			->before($owner, $tag);
		self::assertSame([['field' => 'tenant_id', 'value' => 8]], $delete->getValueAgreements());
	}

	public function testCollectionTargetMarksAnonymousAndNonUnique(): void
	{
		$users = (new Definitions())->collection('users')->field('name', 'string')->end()
			->end()->build()->getCollection('users');

		$target = RowTarget::collection($users);

		self::assertTrue($target->isAnonymous());
		self::assertFalse($target->isUnique());
		self::assertFalse($target->isRecord());
		self::assertNull($target->getRecord());
		self::assertSame([], $target->getFields());
	}
}
