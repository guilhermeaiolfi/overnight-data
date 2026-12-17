<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\MutableRawDisplay;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Interface\MutableTextareaInterface;
use ON\Data\Definition\Interface\TextareaInterface;
use ON\Data\Definition\Plugin\CycleCollectionPlugin;
use ON\Data\Definition\Plugin\MutableCycleCollectionPlugin;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\MutableM2MRelation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\PlainDataAsserts;

final class DefinitionFormatAndWarmRestoreTest extends TestCase
{
	use PlainDataAsserts;

	public function testDefinitionsAndRegistryUseDistinctVersionedEnvelopesAndRejectCrossLoading(): void
	{
		$definitions = new Definitions();
		$definitions->metadata('source', 'authoring');
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$definitionsArray = $definitions->toArray();
		$registryArray = $definitions->build()->toArray();

		self::assertPlainData($definitionsArray);
		self::assertPlainData($registryArray);
		self::assertSame(Definitions::FORMAT_KIND, $definitionsArray['kind']);
		self::assertSame(Definitions::FORMAT_VERSION, $definitionsArray['version']);
		self::assertSame(Registry::FORMAT_KIND, $registryArray['kind']);
		self::assertSame(Registry::FORMAT_VERSION, $registryArray['version']);
		self::assertNotSame($definitionsArray['kind'], $registryArray['kind']);

		// Cross-loading Definitions payload into Registry::fromArray() fails
		try {
			Registry::fromArray($definitionsArray);
			self::fail('Expected Registry::fromArray() to reject definitions payload.');
		} catch (InvalidDefinitionDataException $exception) {
			self::assertStringContainsString('expects kind "registry", got "definitions"', $exception->getMessage());
		}

		// Cross-loading Registry payload into Definitions::fromArray() fails
		try {
			Definitions::fromArray($registryArray);
			self::fail('Expected Definitions::fromArray() to reject registry payload.');
		} catch (InvalidDefinitionDataException $exception) {
			self::assertStringContainsString('expects kind "definitions", got "registry"', $exception->getMessage());
		}
	}

	/**
	 * @return array<string, array{0: array<array-key, mixed>, 1: string}>
	 */
	public static function invalidEnvelopeProvider(): array
	{
		return [
			'empty array' => [[], 'non-empty string "kind"'],
			'legacy unversioned generic array bag' => [['collections' => []], 'non-empty string "kind"'],
			'empty kind' => [['kind' => '', 'version' => 1, 'collections' => []], 'non-empty string "kind"'],
			'non-string kind' => [['kind' => 123, 'version' => 1, 'collections' => []], 'non-empty string "kind"'],
			'unknown kind' => [['kind' => 'schema', 'version' => 1, 'collections' => []], 'expects kind'],
			'missing version' => [['kind' => 'registry', 'collections' => []], 'integer "version"'],
			'string version' => [['kind' => 'registry', 'version' => '1', 'collections' => []], 'integer "version"'],
			'float version' => [['kind' => 'registry', 'version' => 1.0, 'collections' => []], 'integer "version"'],
			'future version' => [['kind' => 'registry', 'version' => 2, 'collections' => []], 'expects version 1, got 2'],
			'zero version' => [['kind' => 'registry', 'version' => 0, 'collections' => []], 'expects version 1, got 0'],
			'missing collections' => [['kind' => 'registry', 'version' => 1], '"collections" to be an array'],
			'non-array collections' => [['kind' => 'registry', 'version' => 1, 'collections' => 'users'], '"collections" to be an array'],
			'non-array collection entry' => [['kind' => 'registry', 'version' => 1, 'collections' => ['users' => 'bad']], 'must be an array'],
			'empty collection name' => [['kind' => 'registry', 'version' => 1, 'collections' => ['' => []]], 'collection names must be non-empty strings'],
			'whitespace collection name' => [['kind' => 'registry', 'version' => 1, 'collections' => ['   ' => []]], 'collection names must be non-empty strings'],
			'integer collection name' => [['kind' => 'registry', 'version' => 1, 'collections' => [0 => []]], 'collection names must be non-empty strings'],
			'non-array root metadata' => [['kind' => 'registry', 'version' => 1, 'collections' => [], 'metadata' => 'invalid'], '"metadata" to be an array'],
			'object in root metadata' => [['kind' => 'registry', 'version' => 1, 'collections' => [], 'metadata' => ['obj' => new stdClass()]], 'cannot contain object data'],
		];
	}

	/**
	 * @param array<array-key, mixed> $payload
	 */
	#[DataProvider('invalidEnvelopeProvider')]
	public function testRegistryFromArrayRejectsInvalidEnvelopes(array $payload, string $expectedMessage): void
	{
		$this->expectException(InvalidDefinitionDataException::class);
		$this->expectExceptionMessage($expectedMessage);

		Registry::fromArray($payload);
	}

	/**
	 * @param array<array-key, mixed> $payload
	 */
	#[DataProvider('invalidEnvelopeProvider')]
	public function testDefinitionsFromArrayRejectsInvalidEnvelopes(array $payload, string $expectedMessage): void
	{
		if (($payload['kind'] ?? null) === 'registry') {
			$payload['kind'] = Definitions::FORMAT_KIND;
		}

		$this->expectException(InvalidDefinitionDataException::class);
		$this->expectExceptionMessage($expectedMessage);

		Definitions::fromArray($payload);
	}

	public function testWarmRestoreIsLazyDoesNotRunGeneratorsAndPreservesStableIdentity(): void
	{
		// Payload with:
		// 1) 'users' (valid)
		// 2) 'posts' with a belongsTo relation whose FK field is intentionally absent (proves warm restore skips generators/rebuild)
		// 3) 'untouched_broken' with an invalid class (proves untouched collections are not hydrated on fromArray)
		$payload = [
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => [
				'users' => [
					'class' => Collection::class,
					'table' => 'users',
					'primaryKey' => ['id'],
					'fields' => [
						'id' => ['class' => Field::class, 'type' => 'int'],
						'untouched_bad_field' => ['class' => 'NonExistent\\FieldClass'],
					],
					'relations' => [],
				],
				'posts' => [
					'class' => Collection::class,
					'table' => 'posts',
					'primaryKey' => ['id'],
					'fields' => [
						'id' => ['class' => Field::class, 'type' => 'int'],
					],
					'relations' => [
						'author' => [
							'class' => BelongsToRelation::class,
							'collection' => 'users',
							'innerKey' => 'user_id',
							'outerKey' => 'id',
						],
					],
				],
				'untouched_broken' => [
					'class' => 'NonExistent\\CollectionClass',
					'table' => 'broken',
				],
			],
		];

		$first = Registry::fromArray($payload);
		$second = Registry::fromArray($payload);

		// Warm restore succeeded without hydrating 'untouched_broken' or 'untouched_bad_field'
		self::assertTrue($first->hasCollection('untouched_broken'));
		self::assertTrue($first->hasCollection('users'));

		// Accessing 'users' and 'id' works without hydrating 'untouched_bad_field'
		$users = $first->getCollection('users');
		self::assertNotNull($users);
		self::assertTrue($users->hasField('untouched_bad_field'));
		self::assertSame('int', $users->getField('id')?->getType());

		// Stable object identity within a single registry, distinct across separate Registry::fromArray() calls
		self::assertSame($users, $first->getCollection('users'));
		self::assertSame($users->getField('id'), $first->getCollection('users')?->getField('id'));
		self::assertNotSame($users, $second->getCollection('users'));

		// Warm restore did NOT run BelongsTo FK generation on 'posts'
		$posts = $first->getCollection('posts');
		self::assertNotNull($posts);
		self::assertFalse($posts->hasField('user_id'));
		self::assertInstanceOf(BelongsToRelation::class, $posts->getRelation('author'));
		self::assertSame($posts->getRelation('author'), $first->getCollection('posts')?->getRelation('author'));

		// Touching the invalid collection only fails on explicit access
		$this->expectException(InvalidDefinitionClassException::class);
		$first->getCollection('untouched_broken');
	}

	public function testFullRoundTripParityBetweenColdBuildAndWarmRestore(): void
	{
		$definitions = new Definitions();
		$definitions->metadata('tenant.region', 'sa-east-1');

		$definitions->collection('users')
			->table('app_users')
			->primaryKey('id')
			->index(['email'], 'idx_users_email', true)
			->metadata('audit.enabled', true)
			->extend(MutableCycleCollectionPlugin::class)
				->entity(stdClass::class)
				->end()
			->field('id', 'int')->autoIncrement(true)->end()
			->field('email', 'string')
				->required(true)
				->maxLength(191)
				->metadata('pii', true)
				->extend(MutableUiDefinitionPlugin::class)
					->display(MutableRawDisplay::class)->end()
					->interface(MutableTextareaInterface::class)->placeholder('user@example.com')->end()
					->end()
				->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end();

		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->nullable(true)->end()
			->relation('tags', MutableM2MRelation::class)
				->collection('tags')
				->innerKey('id')
				->outerKey('id')
				->through('post_tags')
					->innerKey('post_id')
					->outerKey('tag_id')
					->end()
				->end();

		$definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$definitions->collection('post_tags')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end();

		// Definitions round-trip parity
		$sourceArray = $definitions->toArray();
		self::assertPlainData($sourceArray);
		$restoredDefinitions = Definitions::fromArray($sourceArray);
		self::assertSame($sourceArray, $restoredDefinitions->toArray());

		// Cold build vs warm restore parity
		$builtFromOriginal = $definitions->build();
		$builtFromRestoredSource = $restoredDefinitions->build();
		$cachePayload = $builtFromOriginal->toArray();
		self::assertPlainData($cachePayload);
		self::assertSame($cachePayload, $builtFromRestoredSource->toArray());

		$warm = Registry::fromArray($cachePayload);
		self::assertSame($cachePayload, $warm->toArray());

		// Verify deep runtime parity on restored graph
		self::assertSame('sa-east-1', $warm->metadata('tenant.region'));

		$warmUsers = $warm->getCollection('users');
		self::assertNotNull($warmUsers);
		self::assertSame('app_users', $warmUsers->getTable());
		self::assertSame(['id'], $warmUsers->getPrimaryKey());
		self::assertSame($builtFromOriginal->getCollection('users')?->getIndexes(), $warmUsers->getIndexes());
		self::assertTrue($warmUsers->metadata('audit.enabled'));
		self::assertSame(stdClass::class, $warmUsers->getPlugin(CycleCollectionPlugin::class)?->getEntity());

		$warmEmail = $warmUsers->getField('email');
		self::assertNotNull($warmEmail);
		self::assertTrue($warmEmail->isRequired());
		self::assertSame(191, $warmEmail->getMaxLength());
		self::assertTrue($warmEmail->metadata('pii'));
		self::assertInstanceOf(RawDisplay::class, $warmEmail->getPlugin(UiDefinitionPlugin::class)?->getDisplay());
		$warmInterface = $warmEmail->getPlugin(UiDefinitionPlugin::class)?->getInterface();
		self::assertInstanceOf(TextareaInterface::class, $warmInterface);
		self::assertSame('user@example.com', $warmInterface->getPlaceholder());

		$warmPosts = $warm->getCollection('posts');
		self::assertNotNull($warmPosts);
		$warmFk = $warmPosts->getField('user_id');
		self::assertNotNull($warmFk);
		self::assertSame('int', $warmFk->getType());
		self::assertTrue($warmFk->isNullable());
		self::assertSame('author', $warmFk->getGeneratedFromRelation());

		$warmTags = $warmPosts->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $warmTags);
		self::assertSame('post_tags', $warmTags->getThrough()?->getCollectionName());
		self::assertSame($warm->getCollection('tags'), $warmTags->getCollection());

		// Detached export: mutating exported arrays does not affect Registry or Definitions
		$mutatedCache = $warm->toArray();
		$mutatedCache['collections']['users']['table'] = 'hacked';
		self::assertSame('app_users', $warm->getCollection('users')?->getTable());
		self::assertSame('app_users', $warm->toArray()['collections']['users']['table']);
	}

	public function testStrictMetadataRejectsNonArrayMetadataOnCollectionFieldAndRelationRestore(): void
	{
		$badCollectionMeta = [
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => [
				'users' => [
					'class' => Collection::class,
					'table' => 'users',
					'metadata' => 'not-an-array',
				],
			],
		];

		$registry = Registry::fromArray($badCollectionMeta);

		try {
			$registry->getCollection('users');
			self::fail('Expected InvalidDefinitionDataException for non-array collection metadata.');
		} catch (InvalidDefinitionDataException $exception) {
			self::assertStringContainsString('Stored metadata must be an array.', $exception->getMessage());
		}

		$badFieldMeta = [
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => [
				'users' => [
					'class' => Collection::class,
					'table' => 'users',
					'fields' => [
						'id' => [
							'class' => Field::class,
							'type' => 'int',
							'metadata' => 42,
						],
					],
				],
			],
		];

		$registry2 = Registry::fromArray($badFieldMeta);
		$this->expectException(InvalidDefinitionDataException::class);
		$this->expectExceptionMessage('Stored metadata must be an array.');
		$registry2->getCollection('users')?->getField('id');
	}
}
