<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\MutableBelongsToRelation;
use ON\Data\Definition\Relation\MutableFirstOfManyRelation;
use ON\Data\Definition\Relation\MutableHasManyRelation;
use ON\Data\Definition\Relation\MutableHasOneRelation;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ON\Data\Definition\Relation\MutableM2MThrough;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\ORM\Relation\Persistence\BelongsToPersistencePlanner;
use ON\Data\ORM\Relation\Persistence\HasManyPersistencePlanner;
use ON\Data\ORM\Relation\Persistence\HasOnePersistencePlanner;
use ON\Data\ORM\Relation\Persistence\ManyToManyPersistencePlanner;
use ON\Data\Query\Relation\Loader\BelongsToLoader;
use ON\Data\Query\Relation\Loader\FirstOfManyLoader;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use ON\Data\Query\Relation\Loader\HasOneLoader;
use ON\Data\Query\Relation\Loader\M2MLoader;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\CustomMutableRelation;
use Tests\ON\Data\Fixture\CustomRelation;
use Tests\ON\Data\Support\Relation\NotAPlanner;
use Tests\ON\Data\Support\Relation\RecordingRelationPersistencePlanner;

final class RelationDefinitionTest extends TestCase
{
	public function testBelongsToAndHasOneAreSiblingRelations(): void
	{
		self::assertFalse(is_a(BelongsToRelation::class, HasOneRelation::class, true));
		self::assertSame(AbstractRelation::class, get_parent_class(BelongsToRelation::class));
		self::assertSame(AbstractRelation::class, get_parent_class(HasOneRelation::class));
	}

	public function testHasOneKeepsTheOwnerKeyDefinition(): void
	{
		$definitions = new Definitions();
		$definitions->collection('profile')->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'string')->end();
		$definitions->collection('user')->primaryKey('id')
			->field('id', 'int')->end()
			->hasOne('profile', 'profile')->innerKey('id')->outerKey('user_id')->end();

		$users = $definitions->build()->getCollection('user');
		self::assertNotNull($users);
		self::assertSame('int', $users->getField('id')?->getType());
		self::assertNull($users->getField('id')?->getGeneratedFromRelation());
	}

	public function testSingleKeyRelationPreservesLegacyFieldAccess(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')
			->primaryKey('id')
			->field('id', 'int')->end()
			->end();

		$definitions->collection('post')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end()
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->end()
			->end();

		$relation = $definitions->build()->getCollection('post')?->getRelations()->get('author');
		self::assertNotNull($relation);

		self::assertSame(['user_id'], $relation->getInnerKeys());
		self::assertSame(['id'], $relation->getOuterKeys());
		self::assertSame('user_id', $relation->getInnerField()->getName());
		self::assertNull($relation->getInnerField()->getGeneratedFromRelation());
		self::assertSame('id', $relation->getOuterField()->getName());
		self::assertSame(RelationCardinality::SINGLE, $relation->getCardinality());
		self::assertFalse($relation->isJunction());
	}

	public function testBelongsToGeneratesMissingFieldDuringBuildWithoutMutatingSource(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')->primaryKey('id')->field('id', 'int');
		$posts = $definitions->collection('post');
		$posts->belongsTo('author', 'user')->innerKey('author_id')->outerKey('id')->end();
		$posts->belongsTo('editor', 'user')->nullable(false)->innerKey('editor_id')->outerKey('id')->end();

		// Source draft must remain clean — generated fields belong only to built registries.
		self::assertFalse($posts->hasField('author_id'));
		self::assertFalse($posts->hasField('editor_id'));

		$registry = $definitions->build();
		$restored = Registry::fromArray($registry->toArray());

		$field = $restored->getCollection('post')?->getField('author_id');
		self::assertNotNull($field);
		self::assertSame('int', $field->getType());
		self::assertSame('author', $field->getGeneratedFromRelation());
		self::assertTrue($field->isNullable());

		$editorField = $restored->getCollection('post')?->getField('editor_id');
		self::assertNotNull($editorField);
		self::assertFalse($editorField->isNullable());
		self::assertSame('editor', $editorField->getGeneratedFromRelation());

		// Source still untouched after build.
		self::assertFalse($posts->hasField('author_id'));
		self::assertFalse($posts->hasField('editor_id'));
	}

	public function testBelongsToReportsMismatchedFieldOnBuildWithoutMutatingSource(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')->primaryKey('id')->field('id', 'int');
		$posts = $definitions->collection('post');
		$field = $posts->field('author_id', 'string')->column('writer');
		$posts->belongsTo('author', 'user')->innerKey('author_id')->outerKey('id')->end();

		try {
			$definitions->build();
			self::fail('Expected a field type mismatch.');
		} catch (InvalidArgumentException $exception) {
			self::assertSame('Relation post.author expects post.author_id (string) to match user.id (int).', $exception->getMessage());
		}

		self::assertSame('string', $field->getType());
		self::assertSame('writer', $field->getColumn());
		self::assertNull($field->getGeneratedFromRelation());
	}

	public function testCompositeRelationLegacyFieldAccessThrows(): void
	{
		$definitions = new Definitions();
		$definitions->collection('page')
			->primaryKey('tenant_id', 'slug')
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->end();

		$definitions->collection('article')
			->field('tenant_id', 'int')->end()
			->field('page_slug', 'string')->end()
			->belongsTo('page', 'page')
				->innerKey(['tenant_id', 'page_slug'])
				->outerKey(['tenant_id', 'slug'])
			->end();

		$relation = $definitions->build()->getCollection('article')?->getRelations()->get('page');
		self::assertNotNull($relation);

		self::assertSame(['tenant_id', 'page_slug'], $relation->getInnerKeys());
		self::assertSame(['tenant_id', 'slug'], $relation->getOuterKeys());

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('getInnerField() is only available for single-key relations');
		$relation->getInnerField();
	}

	public function testInvalidCompositeRelationDefinitionIsRejectedOnBuild(): void
	{
		$definitions = new Definitions();
		$definitions->collection('page')
			->primaryKey('tenant_id', 'slug')
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->end();

		$definitions->collection('article')
			->field('tenant_id', 'int')->end()
			->field('page_slug', 'string')->end()
			->belongsTo('page', 'page')
				->innerKey(['tenant_id'])
				->outerKey(['tenant_id', 'slug'])
			->end();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('key count mismatch');

		$definitions->build();
	}

	public function testCompositeManyToManyThroughKeysAreNormalized(): void
	{
		$definitions = new Definitions();
		$definitions->collection('article')
			->primaryKey('tenant_id', 'slug')
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->end();
		$definitions->collection('tag')
			->primaryKey('tenant_id', 'slug')
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->end();
		$definitions->collection('article_tag')
			->field('article_tenant_id', 'int')->end()
			->field('article_slug', 'string')->end()
			->field('tag_tenant_id', 'int')->end()
			->field('tag_slug', 'string')->end()
			->end();

		$definitions->getCollection('article')
			?->relation('tags', MutableM2MRelation::class)
			->collection('tag')
			->innerKey(['tenant_id', 'slug'])
			->outerKey(['tenant_id', 'slug'])
			->through('article_tag')
				->innerKey(['article_tenant_id', 'article_slug'])
				->outerKey(['tag_tenant_id', 'tag_slug'])
				->end();

		$relation = $definitions->build()->getCollection('article')?->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $relation);
		self::assertSame(['tenant_id', 'slug'], $relation->getInnerKeys());
		self::assertSame(['tenant_id', 'slug'], $relation->getOuterKeys());
		self::assertSame(['article_tenant_id', 'article_slug'], $relation->getThrough()->getInnerKeys());
		self::assertSame(['tag_tenant_id', 'tag_slug'], $relation->getThrough()->getOuterKeys());
		self::assertSame(RelationCardinality::MANY, $relation->getCardinality());
		self::assertTrue($relation->isJunction());
	}

	public function testAbstractRelationKeyPairingIsCachedAndInvalidatedByKeyChanges(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('tenantId', 'int')->end()->end();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('userId', 'int')->end()->field('accountId', 'int')->end()->end();

		$relation = $definitions->getCollection('users')
			?->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('userId');

		self::assertNotNull($relation);

		$first = $relation->getKeyPairing();
		self::assertSame($first, $relation->getKeyPairing());
		self::assertSame(['id'], $first->getLeftFields());
		self::assertSame(['userId'], $first->getRightFields());

		$relation->innerKey('tenantId');
		$afterInnerChange = $relation->getKeyPairing();
		self::assertNotSame($first, $afterInnerChange);
		self::assertSame(['tenantId'], $afterInnerChange->getLeftFields());
		self::assertSame(['userId'], $afterInnerChange->getRightFields());

		$relation->outerKey('accountId');
		$afterOuterChange = $relation->getKeyPairing();
		self::assertNotSame($afterInnerChange, $afterOuterChange);
		self::assertSame(['tenantId'], $afterOuterChange->getLeftFields());
		self::assertSame(['accountId'], $afterOuterChange->getRightFields());
	}

	public function testM2MRelationKeyPairingUsesRelationInnerToThroughInnerAndInvalidatesWhenThroughInnerChanges(): void
	{
		$relation = $this->makeM2MRelation();
		$through = $relation->getThrough();

		$first = $relation->getKeyPairing();
		self::assertSame(['tenant_id', 'slug'], $first->getLeftFields());
		self::assertSame(['article_tenant_id', 'article_slug'], $first->getRightFields());
		self::assertSame($first, $relation->getKeyPairing());

		$through->innerKey(['article_tenant_fk', 'article_slug_fk']);
		$afterChange = $relation->getKeyPairing();
		self::assertNotSame($first, $afterChange);
		self::assertSame(['article_tenant_fk', 'article_slug_fk'], $afterChange->getRightFields());
	}

	public function testM2MThroughKeyPairingUsesThroughOuterToRelationOuterAndInvalidatesOnOuterChanges(): void
	{
		$relation = $this->makeM2MRelation();
		$through = $relation->getThrough();

		$first = $through->getKeyPairing();
		self::assertSame(['tag_tenant_id', 'tag_slug'], $first->getLeftFields());
		self::assertSame(['tenant_id', 'slug'], $first->getRightFields());
		self::assertSame($first, $through->getKeyPairing());

		$through->outerKey(['tag_tenant_fk', 'tag_slug_fk']);
		$afterThroughOuterChange = $through->getKeyPairing();
		self::assertNotSame($first, $afterThroughOuterChange);
		self::assertSame(['tag_tenant_fk', 'tag_slug_fk'], $afterThroughOuterChange->getLeftFields());

		$relation->outerKey(['tenant_key', 'slug_key']);
		$afterRelationOuterChange = $through->getKeyPairing();
		self::assertNotSame($afterThroughOuterChange, $afterRelationOuterChange);
		self::assertSame(['tenant_key', 'slug_key'], $afterRelationOuterChange->getRightFields());
	}

	public function testConvenienceRelationsAndMapsWorkWithCustomSubclass(): void
	{
		$definitions = new Definitions();
		$definitions->collection('profile')->primaryKey('id')->field('id', 'int')->end()->end();
		$collection = $definitions->collection('user');
		$collection->primaryKey('id');
		$collection->field('id', 'int')->end();
		$collection->field('profile_id', 'int')->end();

		$hasMany = $collection->hasMany('profiles', 'profile');
		$hasOne = $collection->hasOne('main_profile', 'profile');
		$belongsTo = $collection->belongsTo('owner', 'profile');
		$custom = $collection->relation('custom', CustomMutableRelation::class);

		self::assertInstanceOf(HasManyRelation::class, $hasMany);
		self::assertInstanceOf(HasOneRelation::class, $hasOne);
		self::assertInstanceOf(BelongsToRelation::class, $belongsTo);
		self::assertInstanceOf(CustomRelation::class, $custom);
		self::assertSame('profile', $hasMany->getCollectionName());

		$map = $collection->getRelations();
		self::assertTrue($map->has('profiles'));
		self::assertSame($hasMany, $map->get('profiles'));
		self::assertSame(['profiles', 'main_profile', 'owner', 'custom'], array_keys(iterator_to_array($map)));
		self::assertSame($custom, $collection->relation('custom', CustomMutableRelation::class));
	}

	public function testFirstOfManyRelationKeepsManyCardinalityWithoutJunction(): void
	{
		$relation = (new Definitions())->collection('user')->relation('featured', MutableFirstOfManyRelation::class);

		self::assertSame(RelationCardinality::SINGLE, $relation->getCardinality());
		self::assertFalse($relation->isJunction());
	}

	public function testFirstOfManyRelationHasNoPersistencePlannerByDefault(): void
	{
		$relation = (new Definitions())->collection('user')->relation('featured', MutableFirstOfManyRelation::class);

		self::assertNull($relation->getPersistencePlanner());
	}

	public function testBuiltInRelationsDeclareOnDataLoaderDefaults(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->end();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('userId', 'int')->end()->end();
		$definitions->collection('article_tag')->field('article_id', 'int')->end()->field('tag_id', 'int')->end()->end();
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end()->end();

		self::assertSame(
			HasOneLoader::class,
			$definitions->getCollection('users')?->relation('profile', MutableHasOneRelation::class)->collection('posts')->getLoader(),
		);
		self::assertSame(
			BelongsToLoader::class,
			$definitions->getCollection('posts')?->relation('author', MutableBelongsToRelation::class)->collection('users')->getLoader(),
		);
		self::assertSame(
			HasManyLoader::class,
			$definitions->getCollection('users')?->relation('posts', MutableHasManyRelation::class)->collection('posts')->getLoader(),
		);
		self::assertSame(
			FirstOfManyLoader::class,
			$definitions->getCollection('users')?->relation('latestPost', MutableFirstOfManyRelation::class)->collection('posts')->getLoader(),
		);
		self::assertSame(
			M2MLoader::class,
			$definitions->getCollection('users')?->relation('tags', MutableM2MRelation::class)->collection('tags')->getLoader(),
		);
	}

	public function testInvalidLoaderIsRejected(): void
	{
		$relation = (new Definitions())->collection('users')->relation('posts', CustomMutableRelation::class);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('loader must implement');

		$relation->loader(stdClass::class);
	}

	public function testPersistencePlannerStoresValidPlannerClass(): void
	{
		$relation = (new Definitions())->collection('users')->relation('posts', CustomMutableRelation::class);

		$result = $relation->persistencePlanner(RecordingRelationPersistencePlanner::class);

		self::assertSame($relation, $result);
		self::assertSame(RecordingRelationPersistencePlanner::class, $relation->getPersistencePlanner());
	}

	public function testPersistencePlannerReturnsNullByDefault(): void
	{
		$relation = (new Definitions())->collection('users')->relation('posts', CustomMutableRelation::class);

		self::assertNull($relation->getPersistencePlanner());
	}

	public function testM2MRelationUsesManyToManyPersistencePlannerByDefault(): void
	{
		$relation = $this->makeM2MRelation();

		self::assertSame(ManyToManyPersistencePlanner::class, $relation->getPersistencePlanner());
	}

	public function testHasManyRelationUsesHasManyPersistencePlannerByDefault(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->end();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();

		self::assertSame(HasManyPersistencePlanner::class, $users->hasMany('posts', 'posts')->getPersistencePlanner());
	}

	public function testBelongsToRelationUsesBelongsToPersistencePlannerByDefault(): void
	{
		$definitions = new Definitions();
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->end();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('profile_id', 'int')->end();

		self::assertSame(BelongsToPersistencePlanner::class, $users->belongsTo('profile', 'profiles')->getPersistencePlanner());
	}

	public function testHasOneRelationUsesHasOnePersistencePlannerByDefault(): void
	{
		$definitions = new Definitions();
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->end();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('profile_id', 'int')->end()->end();
		$users = $definitions->getCollection('users');
		self::assertNotNull($users);

		self::assertSame(HasOnePersistencePlanner::class, $users->hasOne('mainProfile', 'profiles')->getPersistencePlanner());
	}

	public function testCustomRelationsStillDefaultToNullPersistencePlanner(): void
	{
		$definitions = new Definitions();
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->end();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('profile_id', 'int')->end()->end();
		$users = $definitions->getCollection('users');
		self::assertNotNull($users);

		self::assertNull($users->relation('custom', CustomMutableRelation::class)->getPersistencePlanner());
	}

	public function testExplicitPersistencePlannerOverridesM2MDefault(): void
	{
		$relation = $this->makeM2MRelation();

		$relation->persistencePlanner(RecordingRelationPersistencePlanner::class);

		self::assertSame(RecordingRelationPersistencePlanner::class, $relation->getPersistencePlanner());
	}

	public function testExplicitPersistencePlannerOverridesHasManyDefault(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->end();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$relation = $users->hasMany('posts', 'posts');

		$relation->persistencePlanner(RecordingRelationPersistencePlanner::class);

		self::assertSame(RecordingRelationPersistencePlanner::class, $relation->getPersistencePlanner());
	}

	public function testExplicitPersistencePlannerOverridesBelongsToDefault(): void
	{
		$definitions = new Definitions();
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->end();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('profile_id', 'int')->end();
		$relation = $users->belongsTo('profile', 'profiles');

		$relation->persistencePlanner(RecordingRelationPersistencePlanner::class);

		self::assertSame(RecordingRelationPersistencePlanner::class, $relation->getPersistencePlanner());
	}

	public function testExplicitPersistencePlannerOverridesHasOneDefault(): void
	{
		$definitions = new Definitions();
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->end();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$relation = $users->hasOne('profile', 'profiles');

		$relation->persistencePlanner(RecordingRelationPersistencePlanner::class);

		self::assertSame(RecordingRelationPersistencePlanner::class, $relation->getPersistencePlanner());
	}

	public function testInvalidPersistencePlannerIsRejected(): void
	{
		$relation = (new Definitions())->collection('users')->relation('posts', CustomMutableRelation::class);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('persistence planner must implement');

		$relation->persistencePlanner(NotAPlanner::class);
	}

	public function testLoaderConfigurationRemainsIndependentFromPersistencePlannerConfiguration(): void
	{
		$relation = (new Definitions())->collection('users')->relation('posts', CustomMutableRelation::class);

		$relation->loader(HasManyLoader::class);
		$relation->persistencePlanner(RecordingRelationPersistencePlanner::class);

		self::assertSame(HasManyLoader::class, $relation->getLoader());
		self::assertSame(RecordingRelationPersistencePlanner::class, $relation->getPersistencePlanner());
	}

	private function makeM2MRelation(): MutableM2MRelation
	{
		$definitions = new Definitions();
		$definitions->collection('article')
			->primaryKey('tenant_id', 'slug')
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->end();
		$definitions->collection('tag')
			->primaryKey('tenant_id', 'slug')
			->field('tenant_id', 'int')->end()
			->field('slug', 'string')->end()
			->field('tenant_key', 'int')->end()
			->field('slug_key', 'string')->end()
			->end();
		$definitions->collection('article_tag')
			->field('article_tenant_id', 'int')->end()
			->field('article_slug', 'string')->end()
			->field('article_tenant_fk', 'int')->end()
			->field('article_slug_fk', 'string')->end()
			->field('tag_tenant_id', 'int')->end()
			->field('tag_slug', 'string')->end()
			->field('tag_tenant_fk', 'int')->end()
			->field('tag_slug_fk', 'string')->end()
			->end();

		$relation = $definitions->getCollection('article')
			?->relation('tags', MutableM2MRelation::class)
			->collection('tag')
			->innerKey(['tenant_id', 'slug'])
			->outerKey(['tenant_id', 'slug'])
			->through('article_tag')
				->innerKey(['article_tenant_id', 'article_slug'])
				->outerKey(['tag_tenant_id', 'tag_slug'])
				->end();

		self::assertInstanceOf(MutableM2MRelation::class, $relation);
		self::assertInstanceOf(MutableM2MThrough::class, $relation->getThrough());

		return $relation;
	}
}
