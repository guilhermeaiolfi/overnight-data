<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\DefinitionNameConflictException;
use ON\Data\Definition\Field\Field;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\HasManyRelation;
use PHPUnit\Framework\TestCase;

final class DefinitionMemberNameConflictTest extends TestCase
{
	public function testRelationFollowedByFieldIsRejectedWithoutMutatingStorage(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$users->relation('posts', HasManyRelation::class);

		try {
			$users->field('posts');
			self::fail('Expected field/relation name conflict.');
		} catch (DefinitionNameConflictException $exception) {
			self::assertStringContainsString("Definition 'users' member name 'posts' is already used by a relation.", $exception->getMessage());
			self::assertStringContainsString('must be unique within a collection', $exception->getMessage());
		}

		self::assertTrue($users->hasRelation('posts'));
		self::assertFalse($users->hasField('posts'));
		self::assertArrayNotHasKey('posts', $definitions->toArray()['collections']['users']['fields'] ?? []);
	}

	public function testFieldFollowedByRelationIsRejectedWithoutMutatingStorage(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$users->field('posts', 'string');

		try {
			$users->relation('posts', HasManyRelation::class);
			self::fail('Expected field/relation name conflict.');
		} catch (DefinitionNameConflictException $exception) {
			self::assertStringContainsString("Definition 'users' member name 'posts' is already used by a field.", $exception->getMessage());
			self::assertStringContainsString('must be unique within a collection', $exception->getMessage());
		}

		self::assertTrue($users->hasField('posts'));
		self::assertFalse($users->hasRelation('posts'));
		self::assertArrayNotHasKey('posts', $definitions->toArray()['collections']['users']['relations'] ?? []);
	}

	public function testDirectFieldMapMutationPathHonorsRelationConflict(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$users->relation('posts', HasManyRelation::class);

		$this->expectException(DefinitionNameConflictException::class);
		$this->expectExceptionMessage("Definition 'users' member name 'posts' is already used by a relation.");
		$users->getFields()->createOrReturn('posts', Field::class);
	}

	public function testDirectRelationMapMutationPathHonorsFieldConflict(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$users->field('posts', 'string');

		$this->expectException(DefinitionNameConflictException::class);
		$this->expectExceptionMessage("Definition 'users' member name 'posts' is already used by a field.");
		$users->getRelations()->createOrReturn('posts', HasManyRelation::class);
	}

	public function testRepeatedValidFieldLookupPreservesWrapperIdentity(): void
	{
		$users = (new Definitions())->collection('users');

		$field = $users->field('name', 'string');

		self::assertSame($field, $users->field('name'));
		self::assertSame($field, $users->getFields()->get('name'));
	}

	public function testRepeatedValidRelationLookupPreservesWrapperIdentityAndClassChecks(): void
	{
		$users = (new Definitions())->collection('users');

		$relation = $users->relation('posts', HasManyRelation::class);

		self::assertSame($relation, $users->relation('posts', HasManyRelation::class));
		self::assertSame($relation, $users->getRelations()->get('posts'));
		self::assertInstanceOf(HasManyRelation::class, $relation);
	}

	public function testRestoredCollectionCollisionIsRejectedOnWrapperRestore(): void
	{
		$registry = Registry::fromArray([
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => [
				'users' => [
					'class' => Collection::class,
					'values' => ['table' => 'users'],
					'fields' => [
						'posts' => ['class' => Field::class, 'values' => ['type' => 'string']],
					],
					'relations' => [
						'posts' => ['class' => HasManyRelation::class],
					],
				],
			],
		]);

		$this->expectException(DefinitionNameConflictException::class);
		$this->expectExceptionMessage("Definition 'users' member name 'posts' is used by both a field and a relation.");
		$registry->getCollection('users');
	}

	public function testSameNameInSeparateDefinitionsRemainsValid(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->field('posts', 'string');
		$definitions->collection('articles')->relation('posts', HasManyRelation::class)->collection('users')->innerKey('id')->outerKey('id')->end();
		$definitions->collection('articles')->field('id', 'int')->end();
		$definitions->collection('users')->field('id', 'int')->end();

		$registry = $definitions->build();

		self::assertTrue($registry->getCollection('users')?->hasField('posts'));
		self::assertTrue($registry->getCollection('articles')?->hasRelation('posts'));
	}

	public function testRejectedMutationLeavesExportCanonical(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$users->field('posts', 'string');
		$before = $definitions->toArray();

		try {
			$users->relation('posts', HasManyRelation::class);
			self::fail('Expected field/relation name conflict.');
		} catch (DefinitionNameConflictException) {
			$after = $definitions->toArray();
			self::assertSame($before, $after);
			self::assertSame(Field::class, $after['collections']['users']['fields']['posts']['class']);
			self::assertSame('string', $after['collections']['users']['fields']['posts']['values']['type']);
			self::assertArrayNotHasKey('relations', $after['collections']['users']);
		}
	}
}
