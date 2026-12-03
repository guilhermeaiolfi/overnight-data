<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Registry;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Persistence\CommandBuffer;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use ON\Data\ORM\SessionContext;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class PersistenceContextTest extends TestCase
{
	use OrmFixture;

	public function testGettersReturnExactInstancesPassedToConstructor(): void
	{
		$records = new RecordStateStore();
		$representations = new RepresentationStateStore();
		$relations = new RelationStateStore();
		$commands = new CommandBuffer();
		$session = new SessionContext($records, $representations, $relations);
		$context = new PersistenceContext($session, $commands);

		self::assertSame($session, $context->getSession());
		self::assertSame($records, $context->getRecords());
		self::assertSame($representations, $context->getRepresentations());
		self::assertSame($relations, $context->getRelations());
		self::assertSame($commands, $context->getCommands());
	}

	public function testContextDoesNotAddRepresentationSpecificShortcuts(): void
	{
		self::assertFalse(method_exists(PersistenceContext::class, 'getRecordForRepresentation'));
		self::assertFalse(method_exists(PersistenceContext::class, 'requireRecordForRepresentation'));
	}

	public function testRequiresTheExactManagedRecordInstance(): void
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')->primaryKey('id')->field('id', 'int')->end();
		$relation = $registry->collection('users')->hasMany('posts', 'posts');
		$key = $posts->getKey(5);
		$managed = RecordState::clean($key, ['id' => 5]);
		$unmanaged = RecordState::clean($key, ['id' => 5]);
		$context = new PersistenceContext($this->context(records: $this->records($managed)), new CommandBuffer());

		$context->assertManagedRecord($managed, $relation, 'child');

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage("Relation 'posts' child RecordState is not managed by the session.");
		$context->assertManagedRecord($unmanaged, $relation, 'child');
	}
}
