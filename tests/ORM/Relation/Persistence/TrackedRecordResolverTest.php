<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\HasManyRelation;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Persistence\CommandBuffer;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\Persistence\TrackedRecordResolver;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class TrackedRecordResolverTest extends TestCase
{
	use OrmFixture;

	public function testResolvesManagedRecordState(): void
	{
		[$relation, $users, $posts] = $this->relation();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5]);
		$context = new PersistenceContext(
			$this->context(new RepresentationStateStore(), $this->records($owner, $child)),
			new CommandBuffer(),
		);

		$resolved = (new TrackedRecordResolver())->resolve($context, $relation, $child, 'child');

		self::assertSame($child, $resolved);
	}

	public function testThrowsWhenRecordStateIsNotManagedBySession(): void
	{
		[$relation, $users, $posts] = $this->relation();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$unmanagedChild = RecordState::clean($posts->getKey(5), ['id' => 5]);
		$context = new PersistenceContext(
			$this->context(new RepresentationStateStore(), $this->records($owner)),
			new CommandBuffer(),
		);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'posts' child RecordState is not managed by the session.");

		(new TrackedRecordResolver())->resolve($context, $relation, $unmanagedChild, 'child');
	}

	public function testThrowsWhenRecordCollectionDoesNotMatchRelationTargetCollection(): void
	{
		[$relation, $users] = $this->relation();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$wrongChild = RecordState::clean($users->getKey(11), ['id' => 11]);
		$context = new PersistenceContext(
			$this->context(new RepresentationStateStore(), $this->records($owner, $wrongChild)),
			new CommandBuffer(),
		);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'posts' child expects records from collection 'posts', got 'users'.");

		(new TrackedRecordResolver())->resolve($context, $relation, $wrongChild, 'child');
	}

	public function testSkipsCollectionCheckWhenDisabled(): void
	{
		[$relation, $users] = $this->relation();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$other = RecordState::clean($users->getKey(11), ['id' => 11]);
		$context = new PersistenceContext(
			$this->context(new RepresentationStateStore(), $this->records($owner, $other)),
			new CommandBuffer(),
		);

		$resolved = (new TrackedRecordResolver())->resolve($context, $relation, $other, 'child', checkCollection: false);

		self::assertSame($other, $resolved);
	}

	/**
	 * @return array{0: HasManyRelation, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function relation(): array
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();

		return [$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id'), $users, $posts];
	}
}
