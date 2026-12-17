<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use InvalidArgumentException;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\DataRuntime;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Collection\MutableCollection;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\DisplayInterface;
use ON\Data\Definition\Display\MutableRawDisplay;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Exception\UnbuiltDefinitionException;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Interface\InterfaceInterface;
use ON\Data\Definition\Interface\MutableTextareaInterface;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Key;
use ON\Data\ORM\Persistence\CommandExecutorInterface;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use function ON\Data\Query\query;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tests\ON\Data\Fixture\CustomMutableCollection;

final class DefinitionBuildLifecycleTest extends TestCase
{
	public function testMutableCollectionImplementsCollectionInterfaceAndIsRejectedByRuntimeApis(): void
	{
		$definitions = new Definitions();
		$draft = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$customDraft = $definitions->collection('accounts', CustomMutableCollection::class)
			->primaryKey('id')
			->field('id', 'int')->end();

		self::assertInstanceOf(MutableCollection::class, $draft);
		self::assertInstanceOf(Collection::class, $draft);
		self::assertInstanceOf(CollectionInterface::class, $draft);
		self::assertInstanceOf(DefinitionInterface::class, $draft);
		self::assertInstanceOf(CollectionInterface::class, $customDraft);
		self::assertInstanceOf(DefinitionInterface::class, $customDraft);

		$this->assertThrowsUnbuilt(static function () use ($draft): void {
			query($draft);
		});

		$this->assertThrowsUnbuilt(static function () use ($draft): void {
			new SelectQuery($draft);
		});

		$commandExecutor = new class () implements CommandExecutorInterface {
			public function execute(CommandInterface $command): CommandResult
			{
				return new CommandResult(0);
			}
		};

		$runtime = new DataRuntime(
			new class () implements QueryExecutorInterface {
				public function fetchAll(SelectQuery $query): array
				{
					return [];
				}

				public function fetchOne(SelectQuery $query): ?array
				{
					return null;
				}

				public function iterate(SelectQuery $query): iterable
				{
					return [];
				}
			},
			$commandExecutor,
		);
		$this->assertThrowsUnbuilt(static function () use ($runtime, $draft): void {
			$runtime->query($draft);
		});

		$this->assertThrowsUnbuilt(static function () use ($draft): void {
			new Key($draft, ['id' => 1]);
		});

		$this->assertThrowsUnbuilt(static function () use ($draft): void {
			new RepresentationSchema($draft);
		});

		$this->assertThrowsUnbuilt(static function () use ($draft): void {
			RepresentationSchema::forPrimaryKey($draft);
		});
	}

	public function testRegistryHasNoPublicConstructorOrLegacyAuthoringMethods(): void
	{
		$reflection = new ReflectionClass(Registry::class);
		$constructor = $reflection->getConstructor();

		self::assertNotNull($constructor);
		self::assertFalse($constructor->isPublic());
		self::assertFalse($reflection->isCloneable());
		self::assertFalse((new ReflectionClass(Definitions::class))->isCloneable());
		self::assertFalse($reflection->hasMethod('fromBuilt'));
		self::assertFalse($reflection->hasMethod('all'));
		self::assertFalse($reflection->hasMethod('collection'));
	}

	public function testRuntimeInterfacesExposeReadOnlyGettersOnly(): void
	{
		$interfaces = [
			DefinitionInterface::class,
			CollectionInterface::class,
			FieldInterface::class,
			RelationInterface::class,
			DisplayInterface::class,
			InterfaceInterface::class,
		];

		$allowedNonGetPrefixes = ['get', 'has', 'is', 'cast', 'map', 'metadata'];

		foreach ($interfaces as $interface) {
			$reflection = new ReflectionClass($interface);
			foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
				$name = $method->getName();
				$allowed = false;
				foreach ($allowedNonGetPrefixes as $prefix) {
					if ($name === $prefix || str_starts_with($name, $prefix)) {
						$allowed = true;

						break;
					}
				}

				self::assertTrue(
					$allowed,
					sprintf('Runtime interface %s should not expose mutator method %s().', $interface, $name),
				);

				if ($name === 'metadata') {
					self::assertSame(
						1,
						$method->getNumberOfParameters(),
						sprintf('%s::metadata() must be read-only (1 parameter).', $interface),
					);
				}
			}
		}
	}

	public function testChunkedAuthoringAndRepeatedBuildAfterEditsProduceIndependentRegistries(): void
	{
		$definitions = new Definitions();

		// Provider 1: core users table
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		// Provider 2: augments users with email and adds posts
		$definitions->collection('users')
			->field('email', 'string')->end()
			->metadata('provider.auth', true);

		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->end();

		$first = $definitions->build();

		// Edit source after first build
		$definitions->collection('users')
			->field('bio', 'string')->nullable(true)->end()
			->metadata('provider.profile', true);
		$definitions->collection('comments')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('body', 'string')->end()
			->belongsTo('post', 'posts')->innerKey('post_id')->outerKey('id')->end();

		$second = $definitions->build();

		self::assertNotSame($first, $second);
		self::assertInstanceOf(Collection::class, $first->getCollection('users'));
		self::assertNotSame($first->getCollection('users'), $second->getCollection('users'));

		// First registry remains completely isolated from post-build edits
		self::assertFalse($first->getCollection('users')?->hasField('bio'));
		self::assertNull($first->getCollection('users')?->metadata('provider.profile'));
		self::assertFalse($first->hasCollection('comments'));
		self::assertTrue($first->getCollection('users')?->hasField('email'));
		self::assertTrue($first->getCollection('posts')?->hasField('user_id'));

		// Second registry sees all new edits
		self::assertTrue($second->getCollection('users')?->hasField('bio'));
		self::assertTrue($second->getCollection('users')?->metadata('provider.profile'));
		self::assertTrue($second->hasCollection('comments'));
		self::assertTrue($second->getCollection('comments')?->hasField('post_id'));
	}

	public function testFailedRebuildLeavesSourceAndPreviouslyBuiltRegistryIntact(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->end();

		$goodBefore = $definitions->build();
		$goodSnapshotBefore = $goodBefore->toArray();

		// Introduce an invalid relation referencing a missing collection
		$definitions->collection('posts')
			->belongsTo('reviewer', 'nonexistent_reviewers')->innerKey('reviewer_id')->outerKey('id');

		$sourceSnapshotBeforeFailure = $definitions->toArray();

		try {
			$definitions->build();
			self::fail('Expected build() to fail for missing target collection.');
		} catch (RelationException $exception) {
			self::assertStringContainsString('nonexistent_reviewers', $exception->getMessage());
		}

		// Source must remain unchanged (no generated user_id or reviewer_id leaked into source)
		self::assertSame($sourceSnapshotBeforeFailure, $definitions->toArray());
		self::assertFalse($definitions->getCollection('posts')?->hasField('user_id'));
		self::assertFalse($definitions->getCollection('posts')?->hasField('reviewer_id'));

		// Previously built registry must remain intact
		self::assertSame($goodSnapshotBefore, $goodBefore->toArray());

		// Fix source by adding the missing target collection and rebuild
		$definitions->collection('nonexistent_reviewers')
			->primaryKey('id')
			->field('id', 'int')->end();

		$recovered = $definitions->build();
		self::assertTrue($recovered->getCollection('posts')?->hasField('user_id'));
		self::assertTrue($recovered->getCollection('posts')?->hasField('reviewer_id'));
		self::assertFalse($definitions->getCollection('posts')?->hasField('reviewer_id'));
	}

	public function testHooksRunOnTheWorkingCopyEvenWhenTheyUseThisDirectly(): void
	{
		$definitions = new class () extends Definitions {
			protected function beforeGenerate(DefinitionBuildContext $context): void
			{
				$this->collection('people')->field('id', 'int');
			}

			protected function afterGenerate(DefinitionBuildContext $context): void
			{
				$this->metadata('generated', $context->hasCollection('people'));
			}
		};

		$source = $definitions->toArray();
		$registry = $definitions->build();
		self::assertSame($source, $definitions->toArray());
		self::assertTrue($registry->metadata('generated'));
		self::assertTrue($registry->getCollection('people')?->hasField('id'));
	}

	public function testGeneratedKeysCanDependOnSeveralEarlierKeysInOneCollection(): void
	{
		$definitions = new Definitions();
		$nodes = $definitions->collection('nodes');
		$nodes->field('id', 'int');
		$nodes->belongsTo('great_grandparent', 'nodes')->innerKey('great_grandparent_id')->outerKey('grandparent_id');
		$nodes->belongsTo('grandparent', 'nodes')->innerKey('grandparent_id')->outerKey('parent_id');
		$nodes->belongsTo('parent', 'nodes')->innerKey('parent_id')->outerKey('id');

		$built = $definitions->build()->getCollection('nodes');
		self::assertSame('int', $built?->getField('great_grandparent_id')?->getType());
		self::assertFalse($nodes->hasField('parent_id'));
	}

	public function testOutOfOrderDeclarationsIncludingInverseThroughAndChainedGeneratedForeignKeys(): void
	{
		$definitions = new Definitions();

		// Declare hasMany and hasOne BEFORE child collection and BEFORE belongsTo that generates the FK
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end()
			->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->end();

		// Declare M2M BEFORE target ('tags') and through ('post_tags'), and call through() BEFORE keys
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end();
		$posts->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->through('post_tags')
				->innerKey('post_id')
				->outerKey('tag_id')
				->end()
			->innerKey('id')
			->outerKey('id');

		// Chained generated FK: comments -> posts.user_id (which itself is generated by posts -> users.id!)
		$definitions->collection('comments')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('author_via_post', 'posts')->innerKey('post_author_id')->outerKey('user_id')->end();

		// Now declare the belongsTo relations that generate the FKs
		$posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->end();

		$definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->belongsTo('user', 'users')->innerKey('user_id')->outerKey('id')->end();

		$definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end();

		$definitions->collection('post_tags')
			->primaryKey('post_id', 'tag_id')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end();

		$registry = $definitions->build();

		// Generated FKs exist in built registry with expected types and provenance
		$builtPosts = $registry->getCollection('posts');
		$builtProfiles = $registry->getCollection('profiles');
		$builtComments = $registry->getCollection('comments');

		self::assertNotNull($builtPosts);
		self::assertNotNull($builtProfiles);
		self::assertNotNull($builtComments);

		self::assertTrue($builtPosts->hasField('user_id'));
		self::assertSame('int', $builtPosts->getField('user_id')?->getType());
		self::assertSame('author', $builtPosts->getField('user_id')?->getGeneratedFromRelation());

		self::assertTrue($builtProfiles->hasField('user_id'));
		self::assertSame('user', $builtProfiles->getField('user_id')?->getGeneratedFromRelation());

		self::assertTrue($builtComments->hasField('post_author_id'));
		self::assertSame('int', $builtComments->getField('post_author_id')?->getType());
		self::assertSame('author_via_post', $builtComments->getField('post_author_id')?->getGeneratedFromRelation());

		// Inverse relations and M2M resolve cleanly against generated and late-declared fields
		self::assertSame($builtPosts->getField('user_id'), $registry->getCollection('users')?->getRelation('posts')?->getOuterField());
		self::assertSame($builtProfiles->getField('user_id'), $registry->getCollection('users')?->getRelation('profile')?->getOuterField());
		self::assertSame($registry->getCollection('tags'), $builtPosts->getRelation('tags')?->getCollection());
	}

	public function testGeneratedFieldsLiveOnlyInBuiltRegistryNeverInSource(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'uuid')->end();
		$postsDraft = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end();
		$postsDraft->belongsTo('author', 'users')
			->innerKey('author_id')
			->outerKey('id')
			->nullable(true)
			->end();

		// Before build: end() did not generate author_id
		self::assertFalse($postsDraft->hasField('author_id'));
		self::assertArrayNotHasKey('author_id', $definitions->toArray()['collections']['posts']['fields']);

		$first = $definitions->build();
		$second = $definitions->build();

		// Still absent from source after repeated builds
		self::assertFalse($postsDraft->hasField('author_id'));
		self::assertArrayNotHasKey('author_id', $definitions->toArray()['collections']['posts']['fields']);

		// Present in both built registries with identical schema
		foreach ([$first, $second] as $registry) {
			$fk = $registry->getCollection('posts')?->getField('author_id');
			self::assertNotNull($fk);
			self::assertSame('uuid', $fk->getType());
			self::assertTrue($fk->isNullable());
			self::assertSame('author', $fk->getGeneratedFromRelation());
		}
	}

	public function testEndIsNavigationOnlyAcrossFluentGraph(): void
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts');

		$field = $posts->field('title', 'string');
		$ui = $field->extend(MutableUiDefinitionPlugin::class);
		$display = $ui->display(MutableRawDisplay::class);
		$interface = $ui->interface(MutableTextareaInterface::class);

		self::assertSame($ui, $display->end());
		self::assertSame($ui, $interface->end());
		self::assertSame($field, $ui->end());
		self::assertSame($posts, $field->end());

		// Incomplete belongsTo referencing missing target does not throw on end()
		$belongsTo = $posts->belongsTo('author', 'not_defined_yet')->innerKey('user_id')->outerKey('id');
		self::assertSame($posts, $belongsTo->end());
		self::assertFalse($posts->hasField('user_id'));

		// M2M through end() returns the MutableM2MRelation, relation end() returns MutableCollection
		$m2m = $posts->relation('tags', MutableM2MRelation::class)->collection('missing_tags');
		$through = $m2m->through('missing_pivot');
		self::assertSame($m2m, $through->end());
		self::assertSame($posts, $m2m->end());

		// MutableCollection end() returns Definitions
		self::assertSame($definitions, $posts->end());
	}

	public function testManualForeignKeyFieldIsPreservedAndTypeMismatchIsRejectedAtBuild(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')
				->column('owner_user_id')
				->description('Custom manual FK')
				->end()
			->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->end();

		$registry = $definitions->build();
		$fk = $registry->getCollection('posts')?->getField('user_id');

		self::assertNotNull($fk);
		self::assertSame('owner_user_id', $fk->getColumn());
		self::assertSame('Custom manual FK', $fk->getDescription());
		self::assertNull($fk->getGeneratedFromRelation());

		// Type mismatch fails during build
		$mismatch = new Definitions();
		$mismatch->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$mismatch->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'string')->end()
			->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->end();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Relation posts.author expects posts.user_id (string) to match users.id (int).');
		$mismatch->build();
	}

	public function testCollectionsWithoutPrimaryKeyAreAllowedAndInvalidPkOrIndexFieldsFailAtBuild(): void
	{
		$definitions = new Definitions();
		$definitions->collection('audit_events')
			->field('event_name', 'string')->end()
			->field('created_at', 'datetime')->end()
			->index(['event_name', 'created_at']);

		$registry = $definitions->build();
		$audit = $registry->getCollection('audit_events');
		self::assertNotNull($audit);
		self::assertFalse($audit->hasPrimaryKey());
		self::assertCount(1, $audit->getIndexes());

		// Invalid PK field fails at build
		$badPk = new Definitions();
		$badPk->collection('broken_pk')
			->primaryKey('missing_id')
			->field('name', 'string')->end();

		try {
			$badPk->build();
			self::fail('Expected InvalidPrimaryKeyException for undefined PK field.');
		} catch (InvalidPrimaryKeyException $exception) {
			self::assertStringContainsString('missing_id', $exception->getMessage());
		}

		// Invalid index field fails at build
		$badIndex = new Definitions();
		$badIndex->collection('broken_index')
			->field('name', 'string')->end()
			->index('missing_col');

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Collection 'broken_index' index references undefined field 'missing_col'.");
		$badIndex->build();
	}

	private function assertThrowsUnbuilt(callable $callback): void
	{
		try {
			$callback();
			self::fail('Expected UnbuiltDefinitionException to be thrown.');
		} catch (UnbuiltDefinitionException $exception) {
			self::assertStringContainsString('build()', $exception->getMessage());
		}
	}
}
