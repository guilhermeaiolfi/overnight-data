<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\BelongsToRelation;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\Definition\Relation\HasOneRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\M2MThrough;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\ORM\Relation\Planning\HasManyPlanner;
use ON\Data\Query\Relation\Loader\HasManyLoader;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\CustomRelation;

final class RelationDefinitionTest extends TestCase
{
	public function testBelongsToAndHasOneAreSiblingRelations(): void
	{
		self::assertFalse(is_a(BelongsToRelation::class, HasOneRelation::class, true));
		self::assertSame(AbstractRelation::class, get_parent_class(BelongsToRelation::class));
		self::assertSame(AbstractRelation::class, get_parent_class(HasOneRelation::class));
	}

	public function testEndingHasOneKeepsTheOwnerKeyDefinition(): void
	{
		$definitions = new Definitions();
		$definitions->collection('profile')->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'integer')->end();
		$users = $definitions->collection('user')->primaryKey('id')->field('id', 'int')->end();
		$users->hasOne('profile', 'profile')->innerKey('id')->outerKey('user_id')->end();

		$builtUsers = $definitions->build()->getCollection('user');
		self::assertNotNull($builtUsers);
		self::assertSame('int', $builtUsers->getField('id')->getType());
		self::assertNull($builtUsers->getField('id')->getGeneratedFromRelation());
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
			->belongsTo('author', 'user')->innerKey('user_id')->outerKey('id')->end();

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

	public function testBelongsToGeneratesMissingFieldDuringBuildAndRestoresIt(): void
	{
		$definitions = new Definitions();
		$definitions->collection('user')->primaryKey('id')->field('id', 'int');
		$posts = $definitions->collection('post');
		$posts->belongsTo('author', 'user')->innerKey('author_id')->outerKey('id')->end();

		// Navigation end() does not materialize FKs before build().
		self::assertFalse($posts->hasField('author_id'));

		$posts->belongsTo('editor', 'user')->nullable(false)->innerKey('editor_id')->outerKey('id')->end();

		$registry = $definitions->build();
		$restored = Registry::fromArray($registry->toArray());
		$authorField = $restored->getCollection('post')?->getField('author_id');
		self::assertNotNull($authorField);
		self::assertSame('int', $authorField->getType());
		self::assertSame('author', $authorField->getGeneratedFromRelation());
		self::assertTrue($authorField->isNullable());

		$editorField = $restored->getCollection('post')?->getField('editor_id');
		self::assertNotNull($editorField);
		self::assertFalse($editorField->isNullable());
	}

	public function testBelongsToReportsMismatchedFieldDuringBuildWithoutMutatingDefinitions(): void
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

	public function testInvalidCompositeRelationDefinitionIsRejectedAtBuildTime(): void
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
				->outerKey(['tenant_id', 'slug']);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('key count mismatch');

		$definitions->build();
	}

	public function testCompositeManyToManyThroughKeysAreNormalized(): void
	{
		$relation = $this->makeM2MRelation();

		self::assertSame(['tenant_id', 'slug'], $relation->getInnerKeys());
		self::assertSame(['tenant_id', 'slug'], $relation->getOuterKeys());
		self::assertSame(['article_tenant_id', 'article_slug'], $relation->getThrough()->getInnerKeys());
		self::assertSame(['tag_tenant_id', 'tag_slug'], $relation->getThrough()->getOuterKeys());
		self::assertSame(RelationCardinality::MANY, $relation->getCardinality());
		self::assertTrue($relation->isJunction());

		$first = $relation->resolveSchema();
		$second = $relation->getThrough()->resolveSchema();
		self::assertSame($relation->getKeyPairing(), $first->keys);
		self::assertSame($relation->getThrough()->getKeyPairing(), $second->keys);
		self::assertSame($second, $relation->getThrough()->resolveSchema());
		[$owner, $target] = $relation->getForeignKeySpecs();
		self::assertSame(['article_tenant_id', 'article_slug'], $owner->owningFields);
		self::assertSame(['tag_tenant_id', 'tag_slug'], $target->owningFields);
		self::assertSame('article', $owner->referencedCollection);
		self::assertSame('tag', $target->referencedCollection);
		self::assertSame('article.tags', $target->sourceLabel);
	}

	public function testAbstractRelationKeyPairingTracksMutationsWhenAuthoringAndMemoizesWhenBuilt(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('tenantId', 'int')->end()->end();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('userId', 'int')->end()->field('accountId', 'int')->end()->end();

		$relation = $definitions->collection('users')
			->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('userId');

		$first = $relation->getKeyPairing();
		self::assertSame(['id'], $first->getLeftFields());
		self::assertSame(['userId'], $first->getRightFields());

		$relation->innerKey('tenantId');
		$afterInnerChange = $relation->getKeyPairing();
		self::assertSame(['tenantId'], $afterInnerChange->getLeftFields());
		self::assertSame(['userId'], $afterInnerChange->getRightFields());

		$relation->outerKey('accountId');
		$afterOuterChange = $relation->getKeyPairing();
		self::assertSame(['tenantId'], $afterOuterChange->getLeftFields());
		self::assertSame(['accountId'], $afterOuterChange->getRightFields());

		$builtRelation = $definitions->build()->getCollection('users')?->getRelation('posts');
		self::assertNotNull($builtRelation);
		$builtPairing = $builtRelation->getKeyPairing();
		self::assertSame($builtPairing, $builtRelation->getKeyPairing());
		self::assertSame(['tenantId'], $builtPairing->getLeftFields());
		self::assertSame(['accountId'], $builtPairing->getRightFields());
	}

	public function testExposedMembershipKeyCannotBeWritable(): void
	{
		$definitions = $this->makeM2MDefinitions();
		$items = $definitions->collection('article_tag')->primaryKey('article_tenant_id', 'article_slug', 'tag_tenant_id', 'tag_slug');
		$items->field('tag_slug')->column('tag_code');
		$relation = $definitions->collection('article')->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $relation);
		$relation->getThrough()->expose('tag_slug', writable: true);

		$this->expectException(RelationException::class);
		$this->expectExceptionMessage("Cannot expose membership key 'tag_slug' for writes.");
		$definitions->build();
	}

	public function testM2MThroughKeyPairingTracksMutationsWhenAuthoringAndMemoizesWhenBuilt(): void
	{
		$definitions = $this->makeM2MDefinitions();
		$relation = $definitions->getCollection('article')?->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $relation);
		$through = $relation->getThrough();

		$first = $through->getKeyPairing();
		self::assertSame(['tag_tenant_id', 'tag_slug'], $first->getLeftFields());
		self::assertSame(['tenant_id', 'slug'], $first->getRightFields());

		$through->outerKey(['tag_tenant_fk', 'tag_slug_fk']);
		$afterThroughOuterChange = $through->getKeyPairing();
		self::assertSame(['tag_tenant_fk', 'tag_slug_fk'], $afterThroughOuterChange->getLeftFields());

		$relation->outerKey(['tenant_key', 'slug_key']);
		$afterRelationOuterChange = $through->getKeyPairing();
		self::assertSame(['tenant_key', 'slug_key'], $afterRelationOuterChange->getRightFields());

		$builtRelation = $definitions->build()->getCollection('article')?->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $builtRelation);
		$builtThrough = $builtRelation->getThrough();
		self::assertSame($builtThrough->getKeyPairing(), $builtThrough->getKeyPairing());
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
		$custom = $collection->relation('custom', CustomRelation::class)->metadata('query.loader', HasManyLoader::class);

		self::assertInstanceOf(HasManyRelation::class, $hasMany);
		self::assertInstanceOf(HasOneRelation::class, $hasOne);
		self::assertInstanceOf(BelongsToRelation::class, $belongsTo);
		self::assertInstanceOf(CustomRelation::class, $custom);
		self::assertSame('profile', $hasMany->getCollectionName());

		$map = $collection->getRelations();
		self::assertTrue($map->has('profiles'));
		self::assertSame($hasMany, $map->get('profiles'));
		self::assertSame(['profiles', 'main_profile', 'owner', 'custom'], array_keys(iterator_to_array($map)));
		self::assertSame($custom, $collection->relation('custom', CustomRelation::class));
	}

	public function testFirstOfManyRelationKeepsSingleCardinalityWithoutJunction(): void
	{
		$relation = (new Definitions())->collection('user')->relation('featured', FirstOfManyRelation::class);

		self::assertSame(RelationCardinality::SINGLE, $relation->getCardinality());
		self::assertFalse($relation->isJunction());
	}

	public function testRelationStoresPlannerMetadataFluently(): void
	{
		$relation = (new Definitions())->collection('users')->relation('posts', CustomRelation::class);

		$result = $relation->metadata('orm.planner', HasManyPlanner::class);

		self::assertSame($relation, $result);
		self::assertSame(HasManyPlanner::class, $relation->getMetadata('orm.planner'));
	}

	public function testLoaderAndPlannerMetadataRoundTripIndependently(): void
	{
		$definitions = new Definitions();
		$relation = $definitions->collection('users')->relation('posts', CustomRelation::class);
		$relation->metadata('query.loader', HasManyLoader::class);
		$relation->metadata('orm.planner', HasManyPlanner::class);

		$restored = Registry::fromArray(Definitions::fromArray($definitions->toArray())->build()->toArray());
		$restoredRelation = $restored->getCollection('users')?->getRelation('posts');

		self::assertInstanceOf(CustomRelation::class, $restoredRelation);
		self::assertSame(HasManyLoader::class, $restoredRelation->getMetadata('query.loader'));
		self::assertSame(HasManyPlanner::class, $restoredRelation->getMetadata('orm.planner'));
	}

	private function makeM2MDefinitions(): Definitions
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

		$definitions->collection('article')
			->relation('tags', M2MRelation::class)
			->collection('tag')
			->innerKey(['tenant_id', 'slug'])
			->outerKey(['tenant_id', 'slug'])
			->through('article_tag')
				->innerKey(['article_tenant_id', 'article_slug'])
				->outerKey(['tag_tenant_id', 'tag_slug'])
				->end();

		return $definitions;
	}

	private function makeM2MRelation(): M2MRelation
	{
		$relation = $this->makeM2MDefinitions()->build()->getCollection('article')?->getRelation('tags');
		self::assertInstanceOf(M2MRelation::class, $relation);
		self::assertInstanceOf(M2MThrough::class, $relation->getThrough());

		return $relation;
	}
}
