<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use InvalidArgumentException;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\RawDisplay;
use ON\Data\Definition\Exception\FieldException;
use ON\Data\Definition\Exception\InvalidDefinitionClassException;
use ON\Data\Definition\Exception\InvalidDefinitionDataException;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Exception\SealedDefinitionException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Interface\DropdownInterface;
use ON\Data\Definition\Plugin\UiDefinitionPlugin;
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

		$firstUsers = $first->getCollection('users');
		$secondUsers = $second->getCollection('users');
		self::assertNotNull($firstUsers);
		self::assertNotNull($secondUsers);
		self::assertFalse($firstUsers->hasField('email'));
		self::assertTrue($secondUsers->hasField('email'));
		self::assertNotSame($firstUsers, $secondUsers);
		self::assertFalse($definitions->getCollection('users')?->isBuilt());
		self::assertTrue($firstUsers->isBuilt());
		self::assertTrue($secondUsers->isBuilt());
	}

	public function testBuildRejectsUntypedFieldAndLeavesSourceRebuildable(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('email')->end();

		try {
			$definitions->build();
			self::fail('Expected untyped field to fail build().');
		} catch (FieldException) {
		}

		$definitions->collection('users')->field('email')->type('string')->end();
		$registry = $definitions->build();

		self::assertSame('string', $registry->getCollection('users')?->getField('email')?->getType());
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

		$definitions->collection('missing_users')->primaryKey('id')->field('id', 'int')->end();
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
			->field('id', 'string')->maxLength(36)->end();

		$registry = $definitions->build();

		$builtB = $registry->getCollection('b');
		$builtA = $registry->getCollection('a');
		self::assertNotNull($builtB);
		self::assertNotNull($builtA);
		$bRef = $builtA->getField('b_ref_id');
		self::assertNotNull($bRef);
		self::assertSame('string', $builtB->getField('c_ref_id')?->getType());
		self::assertSame('string', $bRef->getType());
		self::assertSame(36, $bRef->getMaxLength());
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
		$this->expectExceptionMessage('Relation field generation did not converge. Check custom BuildableRelationInterface::generate() implementations.');
		$definitions->build();
	}

	public function testCustomDefinitionsHooksAuthoringStateAndReadOnlyAfterBuild(): void
	{
		$definitions = new LifecycleCustomDefinitions();
		$definitions->setAuthorTag('v2-schema');
		self::assertTrue($definitions->hasAuthorTag());
		self::assertSame('v2-schema', $definitions->getAuthorTag());

		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();

		$reloaded = LifecycleCustomDefinitions::fromArray($definitions->toArray());
		self::assertSame('v2-schema', $reloaded->getAuthorTag());

		$registry = $reloaded->build();

		$reloadedUsers = $registry->getCollection('users');
		self::assertInstanceOf(LifecycleCustomRegistry::class, $registry);
		self::assertInstanceOf(CustomCollection::class, $reloadedUsers);
		self::assertSame('v2-schema', $reloadedUsers->getMetadata('author_tag'));
		self::assertTrue($reloadedUsers->hasField('added_before'));
		self::assertTrue($reloadedUsers->hasField('added_after'));
		self::assertArrayNotHasKey('values', $registry->toArray());
		self::assertTrue($reloaded->hookTracker->sawSealedExceptionInAfterBuild ?? false);
		self::assertSame('done', $reloaded->hookTracker->afterBuildObservedTag ?? null);

		$reloaded->clearAuthorTag();
		self::assertFalse($reloaded->hasAuthorTag());
	}

	public function testManyToManyValidationCatchesMissingAndMismatchedConfiguration(): void
	{
		$cases = [
			'missing through()' => [
				static fn (Definitions $d) => $d->collection('posts')->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id'),
				'must define through()',
			],
			'unknown through collection' => [
				static fn (Definitions $d) => $d->collection('posts')->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
					->through('missing_pivot')->innerKey('post_id')->outerKey('tag_id'),
				"unknown through collection 'missing_pivot'",
			],
			'missing through innerKey()' => [
				static fn (Definitions $d) => $d->collection('posts')->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
					->through('post_tags')->outerKey('tag_id'),
				'must define through innerKey()',
			],
			'missing through outerKey()' => [
				static fn (Definitions $d) => $d->collection('posts')->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
					->through('post_tags')->innerKey('post_id'),
				'must define through outerKey()',
			],
			'missing through field' => [
				static fn (Definitions $d) => $d->collection('posts')->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
					->through('post_tags')->innerKey('post_id')->outerKey('missing_tag_id'),
				"missing through outer field 'post_tags.missing_tag_id'",
			],
		];

		foreach ($cases as $label => [$configure, $expectedMessage]) {
			$definitions = $this->makeM2MDefinitions();
			$configure($definitions);

			try {
				$definitions->build();
				self::fail(sprintf('Expected M2M validation failure for %s.', $label));
			} catch (RelationException $exception) {
				self::assertStringContainsString($expectedMessage, $exception->getMessage());
			}
		}

		// Asymmetric composite legs (1-key inner leg + 2-key outer leg) are valid.
		$asymmetric = $this->makeM2MDefinitions();
		$asymmetric->collection('tags')
			->primaryKey('tenant_id', 'id')
			->field('tenant_id', 'int')->end();
		$asymmetric->collection('post_tags')->field('tag_tenant_id', 'int')->end();
		$asymmetric->collection('posts')->manyToMany('tags', 'tags')
			->innerKey('id')
			->outerKey(['tenant_id', 'id'])
			->through('post_tags')
			->innerKey('post_id')
			->outerKey(['tag_tenant_id', 'tag_id']);

		$m2m = $asymmetric->build()->getCollection('posts')?->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $m2m);
		self::assertSame(['id'], $m2m->getInnerKeys());
		self::assertSame(['tenant_id', 'id'], $m2m->getOuterKeys());

		// Corrupted non-array through.values.inner_keys must raise InvalidDefinitionDataException, not be swallowed.
		$corrupted = Definitions::fromArray([
			'kind' => Definitions::FORMAT_KIND,
			'version' => Definitions::FORMAT_VERSION,
			'collections' => [
				'posts' => [
					'class' => Collection::class,
					'fields' => ['id' => ['class' => Field::class, 'values' => ['type' => 'int']]],
					'relations' => [
						'tags' => [
							'class' => M2MRelation::class,
							'values' => ['collectionName' => 'tags', 'inner_keys' => ['id'], 'outer_keys' => ['id']],
							'children' => [
								'through' => [
									'class' => M2MThrough::class,
									'values' => ['collectionName' => 'post_tags', 'inner_keys' => 'corrupted', 'outer_keys' => ['tag_id']],
								],
							],
						],
					],
				],
				'tags' => ['class' => Collection::class, 'fields' => ['id' => ['class' => Field::class, 'values' => ['type' => 'int']]]],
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

	public function testResumptionChecksAndFluentNestedChains(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users', CustomCollection::class);
		self::assertSame($users, $definitions->collection('users'));
		$users->primaryKey('id')->field('id', 'int')->end();

		$field = $users->field('name', 'string', CustomField::class);
		self::assertSame($field, $users->field('name'));
		self::assertSame($field, $users->field('name', 'string'));

		$relation = $users->relation('logs', CustomRelation::class);
		self::assertSame($relation, $users->relation('logs'));

		// Documented nested UiDefinitionPlugin fluent chain returns cleanly through Collection and Definitions.
		$returnedDefinitions = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('status', 'string')
				->extend(UiDefinitionPlugin::class)
					->interface(DropdownInterface::class)
						->choices(['draft' => 'Draft'])
						->end()
					->display(RawDisplay::class)
						->type('badge')
						->end()
					->end()
				->end()
			->belongsTo('author', 'users')
				->innerKey('user_id')
				->outerKey('id')
				->end()
			->end();
		self::assertSame($definitions, $returnedDefinitions);

		// Reopening relations without repeating targetCollection preserves type and fluent setters.
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end();
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$definitions->collection('user_tags')->field('user_id', 'int')->end()->field('tag_id', 'int')->end();

		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end();
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->end();
		$users->belongsTo('primary_post', 'posts')->innerKey('primary_post_id')->outerKey('id')->end();
		$users->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')->through('user_tags')->innerKey('user_id')->outerKey('tag_id')->end();

		$users->hasMany('posts')->where(['status' => 'published'])->end();
		$users->hasOne('profile')->exclusive(true)->end();
		$users->belongsTo('primary_post')->nullable(true)->end();
		$users->manyToMany('tags')->orderBy(['id' => 'ASC'])->end();
		$users->relation('posts')->where(['status' => 'live'])->end();

		$built = $definitions->build();
		$builtUsers = $built->getCollection('users');
		self::assertNotNull($builtUsers);
		self::assertSame(['status' => 'live'], $builtUsers->getRelation('posts')?->getWhere());
		self::assertTrue($builtUsers->getRelation('profile')?->isExclusive());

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

	private function makeM2MDefinitions(): Definitions
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end();
		$definitions->collection('post_tags')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end();

		return $definitions;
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

	public function generate(DefinitionBuildContext $context): void
	{
		$parent = $this->requireCollectionParent(static::class);
		$parent->field('gen_' . count($parent->getFields()), 'string')->end();
	}
}
