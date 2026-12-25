<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\State;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\MorphToRelation;
use ON\Data\Schema\DeferredRelationNode;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;

final class RelationNodeTest extends TestCase
{
	public function testExposesStructuralRelationData(): void
	{
		$users = $this->users();
		$relatedSchema = $this->related();
		$schema = new RelationNode('posts', $users, 'posts', $relatedSchema, true);

		self::assertSame('posts', $schema->getPath());
		self::assertSame($users, $schema->getOwnerCollection());
		self::assertSame('users', $schema->getOwnerCollectionName());
		self::assertSame('posts', $schema->getRelationName());
		self::assertSame($relatedSchema, $schema->getRelatedSchema());
		self::assertTrue($schema->shouldSkipWhenMissing());
		self::assertFalse($schema->requiresQueryConstraints());
	}

	public function testRejectsEmptyPath(): void
	{
		$this->expectException(InvalidSchemaException::class);

		new RelationNode('', $this->users(), 'posts', $this->related());
	}

	public function testRejectsEmptyRelationName(): void
	{
		$this->expectException(InvalidSchemaException::class);

		new RelationNode('posts', $this->users(), '', $this->related());
	}

	public function testDerivesCardinalityFromRelationDefinition(): void
	{
		$users = $this->users();
		$posts = new RelationNode('posts', $users, 'posts', $this->related());
		$profile = new RelationNode('profile', $users, 'profile', $this->related());

		self::assertTrue($posts->isMany());
		self::assertFalse($posts->isSingle());
		self::assertTrue($profile->isSingle());
		self::assertFalse($profile->isMany());
	}

	public function testRelationNodeRejectsRowDependentTarget(): void
	{
		$comments = $this->comments();
		$this->expectException(InvalidSchemaException::class);

		new RelationNode('subject', $comments, 'subject', $this->related());
	}

	public function testDeferredRelationNodeAcceptsRowDependentTargetAndRejectsFixedDestination(): void
	{
		$comments = $this->comments();
		$deferred = new DeferredRelationNode('subject', $comments, 'subject', ['title', 'author.name']);

		self::assertSame('subject', $deferred->getPath());
		self::assertSame('subject', $deferred->getRelationName());
		self::assertSame(['title', 'author.name'], $deferred->getDeferredPaths());
		self::assertTrue($deferred->isSingle());

		$this->expectException(InvalidSchemaException::class);

		new DeferredRelationNode('posts', $this->users(), 'posts', ['title']);
	}

	public function testDeferredRelationNodeRejectsEmptyPath(): void
	{
		$this->expectException(InvalidSchemaException::class);

		new DeferredRelationNode('subject', $this->comments(), 'subject', ['']);
	}

	private function comments(): CollectionInterface
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$comments = $definitions->collection('comments')->primaryKey('id');
		$comments->field('id', 'int');
		$comments->field('kind', 'string');
		$comments->field('subjectId', 'int');
		$comments->relation('subject', MorphToRelation::class)
			->discriminator('kind')
			->innerKey('subjectId')
			->targets(['post' => 'posts']);

		return $definitions->build()->getCollection('comments');
	}

	private function users(): CollectionInterface
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end();
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end();
		$users = $definitions->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		return $users;
	}

	private function related(): RepresentationSchema
	{
		$definitions = new Definitions();
		$related = $definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$registry = $definitions->build();
		$related = $registry->getCollection('posts');

		return new RepresentationSchema($related);
	}
}
