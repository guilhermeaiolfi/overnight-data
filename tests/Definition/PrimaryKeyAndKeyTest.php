<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\CompositeKeyException;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Exception\PrimaryKeyNotDefinedException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Registry;
use ON\Data\Key;
use PHPUnit\Framework\TestCase;

final class PrimaryKeyAndKeyTest extends TestCase
{
	public function testCollectionPrimaryKeyIsStoredAtCollectionLevelInCanonicalOrder(): void
	{
		$definitions = new Definitions();
		$collection = $definitions
			->collection('post_user')
			->primaryKey('post_id', 'user_id')
			->field('post_id', 'int')->column('post_id')->end()
			->field('user_id', 'int')->column('user_id')->end();

		self::assertTrue($collection->hasPrimaryKey());
		self::assertSame(['post_id', 'user_id'], $collection->getPrimaryKey());
		self::assertSame(['post_id', 'user_id'], $collection->getPrimaryKeyColumns());
		self::assertTrue($collection->isCompositePrimaryKey());
		self::assertSame(
			['post_id', 'user_id'],
			array_map(static fn ($field) => $field->getName(), $collection->getPrimaryKeyFields())
		);
		$exported = $definitions->toArray();
		self::assertArrayNotHasKey('pk', $exported['collections']['post_user']['fields']['post_id']['values'] ?? []);
	}

	public function testCollectionPrimaryKeyCanBeDeclaredBeforeFieldsAndReplaced(): void
	{
		$collection = (new Definitions())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('uuid', 'string')->end();

		self::assertTrue($collection->getFields()->get('id')->isPrimaryKey());
		self::assertFalse($collection->getFields()->get('uuid')->isPrimaryKey());

		$collection->primaryKey('uuid');

		self::assertSame(['uuid'], $collection->getPrimaryKey());
		self::assertFalse($collection->getFields()->get('id')->isPrimaryKey());
		self::assertTrue($collection->getFields()->get('uuid')->isPrimaryKey());
	}

	public function testPrimaryKeyValidationRejectsInvalidDefinitionsAndMissingKeys(): void
	{
		$collection = (new Definitions())->collection('users');

		$this->expectException(InvalidPrimaryKeyException::class);
		$collection->primaryKey();
	}

	public function testWhitespaceAndDuplicatePrimaryKeyDefinitionsAreRejected(): void
	{
		$collection = (new Definitions())->collection('users');

		try {
			$collection->primaryKey(' ');
			self::fail('Expected whitespace-only primary key field names to be rejected.');
		} catch (InvalidPrimaryKeyException) {
		}

		$this->expectException(InvalidPrimaryKeyException::class);
		$collection->primaryKey('id', 'id');
	}

	public function testBuildRejectsPrimaryKeyFieldsSharingAColumn(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('a', 'b');
		$items->field('a', 'int')->column('shared_id');
		$items->field('b', 'int')->column('shared_id');

		$this->expectException(InvalidPrimaryKeyException::class);
		$this->expectExceptionMessage("Collection 'items' primary key maps more than one field to column 'shared_id'.");
		$definitions->build();
	}

	public function testRegistryRestoreRejectsPrimaryKeyFieldsSharingAColumn(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('a', 'b');
		$items->field('a', 'int')->column('shared_id');
		$items->field('b', 'int')->column('other_id');
		$payload = $definitions->build()->toArray();
		$payload['collections']['items']['fields']['b']['values']['column'] = 'shared_id';

		$this->expectException(InvalidPrimaryKeyException::class);
		$this->expectExceptionMessage("Collection 'items' primary key maps more than one field to column 'shared_id'.");
		Registry::fromArray($payload);
	}

	public function testPrimaryKeyColumnCannotBeReusedByAnotherField(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int')->column('item_id');
		$items->field('item_id', 'int');

		$this->expectException(DefinitionNameConflictException::class);
		$this->expectExceptionMessage("Fields 'items.id' and 'items.item_id' both map to column 'item_id'.");
		$definitions->build();
	}

	public function testRegistryRejectsDuplicateColumnsEvenWithoutAPrimaryKey(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items');
		$items->field('title', 'string')->column('caption');
		$items->field('subtitle', 'string');
		$payload = $definitions->build()->toArray();
		$payload['collections']['items']['fields']['subtitle']['values']['column'] = 'caption';

		$this->expectException(DefinitionNameConflictException::class);
		$this->expectExceptionMessage("Fields 'items.title' and 'items.subtitle' both map to column 'caption'.");
		Registry::fromArray($payload);
	}

	public function testCustomFieldColumnIsCheckedAgainstBuiltInFields(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items');
		$items->field('title', 'string', CaptionField::class);
		$items->field('caption', 'string');

		$this->expectException(DefinitionNameConflictException::class);
		$this->expectExceptionMessage("Fields 'items.title' and 'items.caption' both map to column 'caption'.");
		$definitions->build();
	}

	public function testMissingPrimaryKeyOperationsThrowFocusedException(): void
	{
		$collection = (new Definitions())->collection('users')->field('id', 'int')->end();

		self::assertFalse($collection->hasPrimaryKey());

		$this->expectException(PrimaryKeyNotDefinedException::class);
		$collection->getPrimaryKey();
	}

	public function testKeySupportsScalarAssociativeAndPositionalInputs(): void
	{
		$definitions = new Definitions();
		$definitions
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->column('user_id')->end();
		$users = $definitions->build()->getCollection('users');
		self::assertNotNull($users);

		self::assertSame(['id' => 10], $users->getKey(10)->getValues());
		self::assertSame(['id' => 11], $users->getKey(['id' => 11])->getValues());
		self::assertSame(['id' => 13], $users->getKey([13])->getValues());
		$this->expectException(InvalidPrimaryKeyException::class);
		$users->getKey(['user_id' => 12]);
	}

	public function testCompositeKeyCanonicalizesInputAndAccessors(): void
	{
		$definitions = new Definitions();
		$definitions
			->collection('post_user')
			->primaryKey('post_id', 'user_id')
			->field('post_id', 'int')->column('post_ref')->end()
			->field('user_id', 'int')->column('user_ref')->end();
		$postUser = $definitions->build()->getCollection('post_user');
		self::assertNotNull($postUser);

		$key = $postUser->getKey(['user_id' => 4, 'post_id' => 10]);

		self::assertInstanceOf(Key::class, $key);
		self::assertSame(['post_id' => 10, 'user_id' => 4], $key->getValues());
		self::assertSame(10, $key->getFieldValue('post_id'));
		self::assertTrue($key->isComposite());
		self::assertSame('post_user#post_id=10,user_id=4', $key->getDebugString());
		self::assertSame($key->getHash(), (string) $key);
		self::assertStringStartsWith('k1:', $key->getHash());
		self::assertSame(
			[
				'collection' => 'post_user',
				'values' => ['post_id' => 10, 'user_id' => 4],
			],
			$key->jsonSerialize(),
		);
	}

	public function testSimpleAndCompositeKeyValueAccessBehavior(): void
	{
		$definitions = new Definitions();
		$definitions
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$definitions
			->collection('post_user')
			->primaryKey('post_id', 'user_id')
			->field('post_id', 'int')->end()
			->field('user_id', 'int')->end();

		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$postUser = $registry->getCollection('post_user');
		self::assertNotNull($users);
		self::assertNotNull($postUser);

		self::assertSame(10, $users->getKey(10)->getValue());

		$this->expectException(CompositeKeyException::class);
		$postUser->getKey([10, 4])->getValue();
	}

	public function testGetWhereConditionsBuildsLogicalAndTranslatedConditions(): void
	{
		$definitions = new Definitions();
		$definitions
			->collection('post_user')
			->primaryKey('post_id', 'user_id')
			->field('post_id', 'int')->column('post_ref')->end()
			->field('user_id', 'int')->column('user_ref')->end();
		$definitions
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->column('user_id')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$postUser = $registry->getCollection('post_user');
		self::assertNotNull($users);
		self::assertNotNull($postUser);

		$single = $users->getKey(10)->getWhereConditions();
		self::assertCount(1, $single);
		self::assertTrue($single->hasTag('identity'));
		$singleItem = $single->getItems()[0];
		self::assertSame('id', $singleItem->getCondition()->left->name);
		self::assertSame(10, $singleItem->getCondition()->right->value);

		$composite = $postUser->getKey([10, 4])->getWhereConditions(
			tag: 'pk',
			translate: static fn ($collection, array $values): array => [
				'post_ref' => (string) $values['post_id'],
				'user_ref' => (string) $values['user_id'],
			],
		);
		self::assertCount(2, $composite);
		self::assertTrue($composite->hasTag('pk'));
		self::assertSame('post_ref', $composite->getItems()[0]->getCondition()->left->name);
		self::assertSame('10', $composite->getItems()[0]->getCondition()->right->value);
		self::assertSame('user_ref', $composite->getItems()[1]->getCondition()->left->name);
		self::assertSame('4', $composite->getItems()[1]->getCondition()->right->value);
	}

	public function testInvalidKeyInputsAreRejected(): void
	{
		$definitions = new Definitions();
		$definitions
			->collection('post_user')
			->primaryKey('post_id', 'user_id')
			->field('post_id', 'int')->column('post_ref')->end()
			->field('user_id', 'int')->column('user_ref')->end();
		$postUser = $definitions->build()->getCollection('post_user');
		self::assertNotNull($postUser);

		$assertions = 0;
		foreach (
			[
				fn () => $postUser->getKey(10),
				fn () => $postUser->getKey(['post_id' => 10]),
				fn () => $postUser->getKey(['post_id' => 10, 'user_id' => 4, 'extra' => true]),
				fn () => $postUser->getKey(['post_id' => 10, 'post_ref' => 10, 'user_id' => 4]),
				fn () => $postUser->getKey(['post_id' => 10, 'user_id' => null]),
			] as $scenario
		) {
			try {
				$scenario();
				self::fail('Expected invalid primary key input to be rejected.');
			} catch (InvalidPrimaryKeyException) {
				++$assertions;
			}
		}

		self::assertSame(5, $assertions);
	}

	public function testGetKeyFromRecordPrefersFieldNamesAndIgnoresExtraFields(): void
	{
		$definitions = new Definitions();
		$definitions
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->column('user_id')->end()
			->field('name', 'string')->end();
		$collection = $definitions->build()->getCollection('users');
		self::assertNotNull($collection);

		self::assertSame(
			['id' => 10],
			$collection->getKeyFromRecord(['id' => 10, 'user_id' => 10, 'name' => 'Alice'])->getValues()
		);
		$this->expectException(InvalidPrimaryKeyException::class);
		$collection->getKeyFromRecord(['user_id' => 10, 'name' => 'Alice']);
	}

	public function testEquivalentKeysCompareEqualAcrossRegistryRoundTripAndRebind(): void
	{
		$definitions = new Definitions();
		$definitions
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();

		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		self::assertNotNull($users);
		$first = $users->getKey(10);

		$restored = Registry::fromArray($registry->toArray());
		$restoredUsers = $restored->getCollection('users');
		self::assertNotNull($restoredUsers);
		$second = $restoredUsers->getKey(['id' => 10]);
		$rebound = $restoredUsers->getKey($first);

		self::assertTrue($first->equals($second));
		self::assertSame($first->getHash(), $second->getHash());
		self::assertNotSame($first->getCollection(), $second->getCollection());
		self::assertSame($restoredUsers, $rebound->getCollection());
		self::assertTrue($rebound->equals($first));
	}

	public function testLegacyFieldLevelPrimaryKeyFlagsAreNotMigrated(): void
	{
		$registry = Registry::fromArray([
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => [
				'users' => [
					'class' => Collection::class,
					'fields' => [
						'id' => [
							'class' => Field::class,
							'values' => ['type' => 'int', 'pk' => true],
						],
					],
				],
			],
		]);

		$exported = $registry->toArray();
		self::assertArrayNotHasKey('primaryKey', $exported['collections']['users']['values'] ?? []);
		self::assertTrue($exported['collections']['users']['fields']['id']['values']['pk']);
	}
}

final class CaptionField extends Field
{
	public function getColumn(): string
	{
		return 'caption';
	}
}
