<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use InvalidArgumentException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\M2MThrough;
use ON\Data\Mapper\StorageType;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Fixture\CustomCollection;
use Tests\ON\Data\Fixture\CustomField;
use Tests\ON\Data\Fixture\CustomRelation;

final class DefinitionBuildLifecycleTest extends TestCase
{
	public function testBuildReturnsIndependentSealedSnapshotsAndKeepsDefinitionsMutable(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();

		$first = $definitions->build();

		$users->field('email', 'string')->nullable(true)->end();
		$second = $definitions->build();

		self::assertFalse($first->getCollection('users')?->hasField('email'));
		self::assertTrue($second->getCollection('users')?->hasField('email'));
		self::assertNotSame($first->getCollection('users'), $second->getCollection('users'));
		self::assertFalse($definitions->getCollection('users')?->isBuilt());
		self::assertTrue($first->getCollection('users')?->isBuilt());
		self::assertTrue($second->getCollection('users')?->isBuilt());
	}

	public function testFailedBuildsLeaveSourceDefinitionsIntactAndRebuildable(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('author', 'missing_users')
				->innerKey('author_id')
				->outerKey('id')
				->end();

		try {
			$definitions->build();
			self::fail('Expected unknown target collection to fail build().');
		} catch (RelationException) {
		}

		// Fix unknown target, then test FK type mismatch.
		$definitions->collection('missing_users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$definitions->collection('posts')->field('author_id', 'string')->end();

		try {
			$definitions->build();
			self::fail('Expected FK type mismatch to fail build().');
		} catch (InvalidArgumentException) {
		}

		$definitions->collection('posts')->field('author_id')->type('int')->end();
		$definitions->collection('posts')->primaryKey('id', 'missing_pk');

		try {
			$definitions->build();
			self::fail('Expected missing primary key field to fail build().');
		} catch (InvalidPrimaryKeyException) {
		}

		// Fix primary key and confirm the original Definitions instance builds cleanly.
		$definitions->collection('posts')->primaryKey('id');
		$registry = $definitions->build();

		self::assertTrue($registry->hasCollection('posts'));
		self::assertSame('int', $registry->getCollection('posts')?->getField('author_id')?->getType());
	}

	public function testFailedHookLeavesSourceDefinitionsUntouched(): void
	{
		$definitions = new LifecycleCustomDefinitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$definitions->failInAfterGenerate = true;

		try {
			$definitions->build();
			self::fail('Expected afterGenerate() failure to abort build().');
		} catch (RuntimeException $exception) {
			self::assertSame('Simulated hook failure', $exception->getMessage());
		}

		self::assertFalse($definitions->getCollection('users')?->hasField('added_before'));

		$definitions->failInAfterGenerate = false;
		$registry = $definitions->build();

		self::assertFalse($definitions->getCollection('users')?->hasField('added_before'));
		self::assertTrue($registry->getCollection('users')?->hasField('added_before'));
	}

	public function testOutOfOrderBelongsToGeneratesForeignKeysWithoutCallingEnd(): void
	{
		$definitions = new Definitions();

		// Intentionally omit ->end() and declare child before referenced target.
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('author', 'users')
				->innerKey('author_id')
				->outerKey('id')
				->nullable(false);

		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'string')
				->unsigned(true)
				->maxLength(36)
				->dataType(StorageType::uuid());

		self::assertFalse($definitions->collection('posts')->hasField('author_id'));

		$registry = $definitions->build();
		$authorId = $registry->getCollection('posts')?->getField('author_id');

		self::assertFalse($definitions->collection('posts')->hasField('author_id'));
		self::assertNotNull($authorId);
		self::assertSame('string', $authorId->getType());
		self::assertFalse($authorId->isNullable());
		self::assertTrue($authorId->isUnsigned());
		self::assertSame(36, $authorId->getMaxLength());
		self::assertEquals(StorageType::uuid(), $authorId->getDataType());
		self::assertSame('author', $authorId->getGeneratedFromRelation());
	}

	public function testChainedForeignKeyGenerationConvergesAcrossThreeCollections(): void
	{
		$definitions = new Definitions();

		// Order a -> b -> c so generation requires multiple passes.
		$definitions->collection('a')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('b', 'b')
				->innerKey('b_ref_id')
				->outerKey('c_ref_id')
				->nullable(false)
				->end();

		$definitions->collection('b')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('c', 'c')
				->innerKey('c_ref_id')
				->outerKey('id')
				->nullable(false)
				->end();

		$definitions->collection('c')
			->primaryKey('id')
			->field('id', 'string')
				->maxLength(36)
				->end();

		$registry = $definitions->build();

		self::assertSame('string', $registry->getCollection('b')?->getField('c_ref_id')?->getType());
		self::assertSame('string', $registry->getCollection('a')?->getField('b_ref_id')?->getType());
		self::assertSame(36, $registry->getCollection('a')?->getField('b_ref_id')?->getMaxLength());
	}

	public function testNonConvergingRelationGenerationThrowsRelationException(): void
	{
		$definitions = new Definitions();
		$definitions->collection('items')
			->primaryKey('id')
			->field('id', 'int')->end()
			->relation('loop', LifecycleNonConvergingRelation::class)
			->collection('items')
			->innerKey('id')
			->outerKey('id');

		$this->expectException(RelationException::class);
		$this->expectExceptionMessage('Relation field generation did not converge.');
		$definitions->build();
	}

	public function testCustomDefinitionsHooksAuthoringStateAndReadOnlyAfterBuild(): void
	{
		$definitions = new LifecycleCustomDefinitions();
		$definitions->setAuthorTag('v2-schema');
		self::assertTrue($definitions->hasAuthorTag());
		self::assertSame('v2-schema', $definitions->getAuthorTag());

		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();

		// Authoring-only state survives Definitions round-trips without entering Registry.
		$reloaded = LifecycleCustomDefinitions::fromArray($definitions->toArray());
		self::assertSame('v2-schema', $reloaded->getAuthorTag());

		$registry = $reloaded->build();

		self::assertInstanceOf(LifecycleCustomRegistry::class, $registry);
		self::assertInstanceOf(CustomCollection::class, $registry->getCollection('users'));
		self::assertSame('v2-schema', $registry->getCollection('users')?->getMetadata('author_tag'));
		self::assertTrue($registry->getCollection('users')?->hasField('added_before'));
		self::assertTrue($registry->getCollection('users')?->hasField('added_after'));
		self::assertArrayNotHasKey('values', $registry->toArray());
		self::assertTrue($reloaded->hookTracker->sawSealedExceptionInAfterBuild ?? false);
		self::assertSame('done', $reloaded->hookTracker->afterBuildObservedTag ?? null);

		$reloaded->clearAuthorTag();
		self::assertFalse($reloaded->hasAuthorTag());
	}

	public function testManyToManyValidationCatchesMissingAndMismatchedConfiguration(): void
	{
		// Missing through().
		$missingThrough = new Definitions();
		$missingThrough->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$missingThrough->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$missingThrough->collection('posts')->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id');

		try {
			$missingThrough->build();
			self::fail('Expected missing through() to fail.');
		} catch (RelationException $exception) {
			self::assertStringContainsString('must define through()', $exception->getMessage());
		}

		// Unknown through collection.
		$unknownThrough = new Definitions();
		$unknownThrough->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$unknownThrough->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$unknownThrough->collection('posts')->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('missing_pivot')->innerKey('post_id')->outerKey('tag_id');

		try {
			$unknownThrough->build();
			self::fail('Expected unknown through collection to fail.');
		} catch (RelationException $exception) {
			self::assertStringContainsString("unknown through collection 'missing_pivot'", $exception->getMessage());
		}

		// Missing through innerKey().
		$missingThroughInner = new Definitions();
		$missingThroughInner->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$missingThroughInner->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$missingThroughInner->collection('post_tags')->field('post_id', 'int')->end()->field('tag_id', 'int')->end();
		$missingThroughInner->collection('posts')->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->outerKey('tag_id');

		try {
			$missingThroughInner->build();
			self::fail('Expected missing through innerKey() to fail.');
		} catch (RelationException $exception) {
			self::assertStringContainsString('must define through innerKey()', $exception->getMessage());
		}

		// Missing through outerKey().
		$missingThroughOuter = new Definitions();
		$missingThroughOuter->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$missingThroughOuter->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$missingThroughOuter->collection('post_tags')->field('post_id', 'int')->end()->field('tag_id', 'int')->end();
		$missingThroughOuter->collection('posts')->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('post_id');

		try {
			$missingThroughOuter->build();
			self::fail('Expected missing through outerKey() to fail.');
		} catch (RelationException $exception) {
			self::assertStringContainsString('must define through outerKey()', $exception->getMessage());
		}

		// Asymmetric composite legs (valid when inner leg matches and outer leg matches independently).
		$asymmetric = new Definitions();
		$asymmetric->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$asymmetric->collection('tags')->primaryKey('tenant_id', 'id')
			->field('tenant_id', 'int')->end()
			->field('id', 'int')->end();
		$asymmetric->collection('post_tags')
			->field('post_id', 'int')->end()
			->field('tag_tenant_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$asymmetric->collection('posts')->manyToMany('tags', 'tags')
			->innerKey('id')
			->outerKey(['tenant_id', 'id'])
			->through('post_tags')
			->innerKey('post_id')
			->outerKey(['tag_tenant_id', 'tag_id']);

		$registry = $asymmetric->build();
		$m2m = $registry->getCollection('posts')?->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $m2m);
		self::assertSame(['id'], $m2m->getInnerKeys());
		self::assertSame(['tenant_id', 'id'], $m2m->getOuterKeys());

		// Missing field on through collection.
		$missingThroughField = new Definitions();
		$missingThroughField->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$missingThroughField->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$missingThroughField->collection('post_tags')->field('post_id', 'int')->end();
		$missingThroughField->collection('posts')->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('post_id')->outerKey('missing_tag_id');

		try {
			$missingThroughField->build();
			self::fail('Expected missing through outer field to fail.');
		} catch (RelationException $exception) {
			self::assertStringContainsString("missing through outer field 'post_tags.missing_tag_id'", $exception->getMessage());
		}

		// Corrupted non-array through.values.inner_keys must raise InvalidDefinitionDataException, not be swallowed.
		$corrupted = Definitions::fromArray([
			'kind' => Definitions::FORMAT_KIND,
			'version' => Definitions::FORMAT_VERSION,
			'collections' => [
				'posts' => [
					'class' => Collection::class,
					'fields' => [
						'id' => ['class' => Field::class, 'values' => ['type' => 'int']],
					],
					'relations' => [
						'tags' => [
							'class' => M2MRelation::class,
							'values' => [
								'collectionName' => 'tags',
								'inner_keys' => ['id'],
								'outer_keys' => ['id'],
							],
							'children' => [
								'through' => [
									'class' => M2MThrough::class,
									'values' => [
										'collectionName' => 'post_tags',
										'inner_keys' => 'corrupted',
										'outer_keys' => ['tag_id'],
									],
								],
							],
						],
					],
				],
				'tags' => [
					'class' => Collection::class,
					'fields' => [
						'id' => ['class' => Field::class, 'values' => ['type' => 'int']],
					],
				],
				'post_tags' => [
					'class' => Collection::class,
					'fields' => [
						'post_id' => ['class' => Field::class, 'values' => ['type' => 'int']],
						'tag_id' => ['class' => Field::class, 'values' => ['type' => 'int']],
					],
				],
			],
		]);

		$this->expectException(InvalidDefinitionDataException::class);
		$corrupted->build();
	}

	public function testResumptionChecksAndManyToManyShortcut(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users', CustomCollection::class);
		self::assertSame($users, $definitions->collection('users'));

		$field = $users->field('name', 'string', CustomField::class);
		self::assertSame($field, $users->field('name'));
		self::assertSame($field, $users->field('name', 'string'));

		$relation = $users->relation('logs', CustomRelation::class);
		self::assertSame($relation, $users->relation('logs'));

		$tags = $users->manyToMany('tags', 'tags');
		self::assertInstanceOf(M2MRelation::class, $tags);
		self::assertSame($tags, $users->manyToMany('tags', 'tags'));

		try {
			$definitions->collection('users', Collection::class);
			self::fail('Expected collection class mismatch.');
		} catch (InvalidArgumentException) {
		}

		try {
			$users->field('name', null, Field::class);
			self::fail('Expected field class mismatch.');
		} catch (InvalidDefinitionClassException) {
		}

		try {
			$users->field('name', 'int');
			self::fail('Expected field type mismatch.');
		} catch (InvalidArgumentException $exception) {
			self::assertStringContainsString("Cannot redefine field 'users.name' with type 'int'", $exception->getMessage());
		}

		$this->expectException(InvalidDefinitionClassException::class);
		$users->relation('logs', BelongsToRelation::class);
	}
}

final class LifecycleCustomRegistry extends Registry
{
}

final class LifecycleCustomDefinitions extends Definitions
{
	public bool $failInAfterGenerate = false;

	public stdClass $hookTracker;

	public function __construct()
	{
		parent::__construct();
		$this->hookTracker = new stdClass();
	}

	public function setAuthorTag(string $tag): self
	{
		return $this->set('author_tag', $tag);
	}

	public function getAuthorTag(): ?string
	{
		$value = $this->get('author_tag');

		return is_string($value) ? $value : null;
	}

	public function hasAuthorTag(): bool
	{
		return $this->has('author_tag');
	}

	public function clearAuthorTag(): self
	{
		return $this->remove('author_tag');
	}

	protected function defaultCollectionClass(): string
	{
		return CustomCollection::class;
	}

	protected function defaultRegistryClass(): string
	{
		return LifecycleCustomRegistry::class;
	}

	protected function beforeGenerate(DefinitionBuildContext $context): void
	{
		$users = $context->getCollection('users');
		if ($users !== null) {
			$users->metadata('author_tag', $this->getAuthorTag());
			$users->field('added_before', 'string')->end();
		}
	}

	protected function afterGenerate(DefinitionBuildContext $context): void
	{
		if ($this->failInAfterGenerate) {
			throw new RuntimeException('Simulated hook failure');
		}

		$users = $context->getCollection('users');
		if ($users !== null) {
			$users->field('added_after', 'string')->end();
		}
	}

	protected function afterBuild(Registry $registry): void
	{
		$this->hookTracker->afterBuildObservedTag = 'done';
		$this->hookTracker->sawSealedExceptionInAfterBuild = false;
		$users = $registry->getCollection('users');
		if ($users instanceof Collection) {
			try {
				$users->table('mutated_after_build');
			} catch (SealedDefinitionException) {
				$this->hookTracker->sawSealedExceptionInAfterBuild = true;
			}
		}
	}
}

final class LifecycleNonConvergingRelation extends AbstractRelation
{
	protected static function defaultLoader(): ?string
	{
		return HasManyLoader::class;
	}

	public function prepareForBuild(DefinitionBuildContext $context): void
	{
		$parent = $this->requireCollectionParent(static::class);
		$parent->field('gen_' . count($parent->getFields()), 'string')->end();
	}
}
