<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use LogicException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationKeyPairing;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Definition\Relation\ResolvesRelationSchema;
use PHPUnit\Framework\TestCase;

final class RelationSchemaTest extends TestCase
{
	public function testStructuralLinksSurviveRestoreWithoutExportingCachedObjects(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()
			->field('region', 'int')->column('region_id')->end()
			->field('code', 'int')->column('user_code')->end()->unique(['region', 'code']);
		$posts = $definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()
			->field('area', 'int')->end()->field('author', 'int')->column('author_code')->end();
		$author = $posts->belongsTo('writer', 'users')->innerKey(['area', 'author'])->outerKey(['region', 'code']);
		$users->hasMany('posts', 'posts')->innerKey(['region', 'code'])->outerKey(['area', 'author']);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user');
		$definitions->collection('profiles')->primaryKey('user')->field('user', 'int');
		$users->relation('latest', FirstOfManyRelation::class)->collection('posts')
			->innerKey(['region', 'code'])->outerKey(['area', 'author']);
		$definitions->collection('links')->primaryKey('parent', 'child')
			->field('parent', 'int')->end()->field('child', 'int');
		$users->manyToMany('friends', 'users')->innerKey('id')->outerKey('id')
			->through('links')->innerKey('parent')->outerKey('child');

		$before = $author->resolveSchema();
		$author->innerKey(['author', 'area']);
		self::assertSame(['author', 'area'], $author->resolveSchema()->keys->getLeftFields());
		self::assertSame(['area', 'author'], $before->keys->getLeftFields());
		$author->innerKey(['area', 'author']);
		$built = $definitions->build();
		$payload = $built->toArray();
		foreach ([$built, Registry::fromArray($payload)] as $registry) {
			$user = $registry->getCollection('users');
			$post = $registry->getCollection('posts');
			self::assertNotNull($user);
			self::assertNotNull($post);
			$writer = $post->getRelation('writer');
			self::assertInstanceOf(RelationSchemaResolverInterface::class, $writer);
			$link = $writer->resolveSchema();
			self::assertFalse($writer->isDynamic());
			self::assertSame($link, $writer->resolveSchema());
			self::assertSame($post, $link->source);
			self::assertSame($user, $link->target);
			self::assertSame(['area', 'author'], $link->keys->getLeftFields());
			self::assertSame(['region', 'code'], $link->keys->getRightFields());
			self::assertSame(ReferenceSide::SOURCE, $link->referenceSide);
			self::assertSame(RelationCardinality::SINGLE, $link->cardinality);

			foreach (['profile', 'posts', 'latest'] as $name) {
				$relation = $user->getRelation($name);
				self::assertInstanceOf(RelationSchemaResolverInterface::class, $relation);
				$schema = $relation->resolveSchema();
				self::assertSame($schema, $relation->resolveSchema());
				self::assertSame($user, $schema->source);
				self::assertSame($name === 'profile' ? $registry->getCollection('profiles') : $post, $schema->target);
				self::assertSame(ReferenceSide::TARGET, $schema->referenceSide);
				self::assertSame($name === 'profile' ? RelationCardinality::SINGLE : RelationCardinality::MANY, $schema->cardinality);
			}
			self::assertSame(RelationCardinality::SINGLE, $user->getRelation('latest')->getCardinality());
			self::assertSame([], $user->getRelation('latest')->getForeignKeySpecs());

			$friends = $user->getRelation('friends');
			self::assertInstanceOf(M2MRelation::class, $friends);
			$first = $friends->resolveSchema();
			$second = $friends->getThrough()->resolveSchema();
			self::assertSame($user, $first->source);
			self::assertSame($registry->getCollection('links'), $first->target);
			self::assertSame($first->target, $second->source);
			self::assertSame($user, $second->target);
			self::assertSame(ReferenceSide::TARGET, $first->referenceSide);
			self::assertSame(ReferenceSide::SOURCE, $second->referenceSide);
			self::assertSame(RelationCardinality::MANY, $first->cardinality);
			self::assertSame(RelationCardinality::SINGLE, $second->cardinality);
			self::assertSame(['parent'], $first->keys->getRightFields());
			self::assertSame(['child'], $second->keys->getLeftFields());
			self::assertSame($payload, $registry->toArray());
		}
	}

	public function testDynamicExtensionResolvesEachSourceIndependently(): void
	{
		$definitions = new Definitions();
		foreach (['posts', 'videos'] as $name) {
			$definitions->collection($name)->primaryKey('id')->field('id', 'int');
		}
		$comments = $definitions->collection('comments')->field('subjectId', 'int')->end()->field('kind', 'string')->end();
		$comments->relation('subject', DynamicSubject::class);
		$registry = Registry::fromArray($definitions->build()->toArray());
		$subject = $registry->getCollection('comments')?->getRelation('subject');
		self::assertInstanceOf(DynamicSubject::class, $subject);
		self::assertTrue($subject->isDynamic());
		self::assertNotSame($subject->resolveSchema(['kind' => 'posts']), $subject->resolveSchema(['kind' => 'posts']));
		foreach (['posts', 'videos', 'posts'] as $kind) {
			self::assertSame($registry->getCollection($kind), $subject->resolveSchema(['kind' => $kind])->target);
		}
	}
}

final class DynamicSubject extends AbstractRelation implements RelationSchemaResolverInterface
{
	use ResolvesRelationSchema;

	public function isDynamic(): bool
	{
		return true;
	}

	protected function createSchema(array $sourceValues): RelationSchema
	{
		$target = $this->collectionLookup()->getCollection((string) $sourceValues['kind']);

		return new RelationSchema(
			$this->requireCollectionParent(static::class),
			$target ?? throw new LogicException(),
			RelationKeyPairing::from(['subjectId'], ['id']),
			RelationCardinality::SINGLE,
			ReferenceSide::SOURCE,
		);
	}
}
