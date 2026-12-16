<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\State;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordLifecycle;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class RecordStateStoreTest extends TestCase
{
	use OrmFixture;

	public function testAddIndexesKeylessStateByStateHash(): void
	{
		$state = RecordState::new($this->users(), ['name' => 'A1']);
		$map = new RecordStateStore();

		$map->add($state);

		self::assertTrue($map->hasStateHash($state->getStateHash()));
		self::assertSame($state, $map->getByStateHash($state->getStateHash()));
		self::assertSame([$state], $map->getAll());
	}

	public function testGetByKeyReturnsNullForKeylessState(): void
	{
		$users = $this->users();
		$map = new RecordStateStore();

		$map->add(RecordState::new($users, ['name' => 'A1']));

		self::assertNull($map->getByKey($users->getKey(10)));
	}

	public function testAddIndexesCleanKeyedStateByStateHashAndKeyHash(): void
	{
		$users = $this->users();
		$state = RecordState::clean($users->getKey(10), ['name' => 'A1']);
		$map = new RecordStateStore();

		$map->add($state);

		self::assertSame($state, $map->getByStateHash($state->getStateHash()));
		self::assertTrue($map->hasKey($users->getKey(10)));
		self::assertSame($state, $map->getByKey($users->getKey(10)));
	}

	public function testHasAndGetRemainKeyAliases(): void
	{
		$users = $this->users();
		$state = RecordState::clean($users->getKey(10), ['name' => 'A1']);
		$map = new RecordStateStore();

		$map->add($state);

		self::assertTrue($map->has($users->getKey(10)));
		self::assertSame($state, $map->get($users->getKey(10)));
	}

	public function testCompositeKeyWorks(): void
	{
		$postUser = $this->postUser();
		$key = $postUser->getKey(['post_id' => 10, 'user_id' => 4]);
		$state = RecordState::clean($key, ['role' => 'author']);
		$map = new RecordStateStore();

		$map->add($state);

		self::assertSame($state, $map->get($postUser->getKey(['user_id' => 4, 'post_id' => 10])));
	}

	public function testDuplicateSameStateIsNoOp(): void
	{
		$state = RecordState::new($this->users(), ['name' => 'A1']);
		$map = new RecordStateStore();

		$map->add($state);
		$map->add($state);

		self::assertSame([$state], $map->getAll());
	}

	public function testIndexKeyAfterMarkCleanAliasesSameStateByKey(): void
	{
		$users = $this->users();
		$state = RecordState::new($users, ['name' => 'A1']);
		$stateHash = $state->getStateHash();
		$key = $users->getKey(10);
		$map = new RecordStateStore();
		$map->add($state);

		$state->markClean($key);
		$map->indexKey($state);

		self::assertSame($stateHash, $state->getStateHash());
		self::assertSame($state, $map->getByStateHash($stateHash));
		self::assertSame($state, $map->getByKey($key));
	}

	public function testGetAllReturnsUniqueStatesForStateAndKeyAliases(): void
	{
		$users = $this->users();
		$state = RecordState::new($users, ['name' => 'A1']);
		$map = new RecordStateStore();
		$map->add($state);

		$state->markClean($users->getKey(10));
		$map->indexKey($state);

		self::assertSame([$state], $map->getAll());
	}

	public function testDuplicateSameKeyWithDifferentStateThrows(): void
	{
		$users = $this->users();
		$key = $users->getKey(10);
		$existing = RecordState::clean($key, ['name' => 'A1']);
		$duplicate = RecordState::new($users, ['name' => 'A2']);
		$duplicate->markClean($key);
		$map = new RecordStateStore();
		$map->add($existing);

		$this->expectException(StateException::class);
		$map->add($duplicate);
	}

	public function testDuplicateSameStateHashWithDifferentStateThrows(): void
	{
		self::assertTrue((new ReflectionProperty(RecordState::class, 'stateHash'))->isReadOnly());

		$users = $this->users();
		$existing = RecordState::new($users, ['name' => 'A1']);
		$reflection = new ReflectionClass(RecordState::class);
		$duplicate = $reflection->newInstanceWithoutConstructor();
		$reflection->getProperty('collection')->setValue($duplicate, $users);
		$reflection->getProperty('key')->setValue($duplicate, null);
		$reflection->getProperty('stateHash')->setValue($duplicate, $existing->getStateHash());
		$reflection->getProperty('lifecycle')->setValue($duplicate, RecordLifecycle::NEW);
		$reflection->getProperty('originalValues')->setValue($duplicate, ['name' => 'A2']);
		$reflection->getProperty('values')->setValue($duplicate, ['name' => 'A2']);
		$map = new RecordStateStore();
		$map->add($existing);

		$this->expectException(StateException::class);
		$map->add($duplicate);
	}

	public function testGetSingleRecordReturnsNullWhenNoFieldItemsAttached(): void
	{
		$tracked = RepresentationState::fromRecords(new RepresentationSchema($this->users()), []);

		self::assertNull($tracked->getSingleRecord());
	}

	public function testGetSingleRecordReturnsRecordWhenFieldItemsResolveToOneRecord(): void
	{
		$state = RecordState::new($this->users(), ['name' => 'A1']);
		$tracked = $this->trackedFor($state, ['name']);

		self::assertSame($state, $tracked->getSingleRecord());
	}

	public function testGetSingleRecordReturnsSameRecordForMultipleFieldsOnSameRecord(): void
	{
		$state = RecordState::new($this->users(), ['id' => 10, 'name' => 'A1']);
		$tracked = $this->trackedFor($state, ['id', 'name']);

		self::assertSame($state, $tracked->getSingleRecord());
	}

	public function testGetSingleRecordThrowsWhenFieldItemsResolveToDifferentRecords(): void
	{
		$users = $this->users();
		$first = RecordState::new($users, ['name' => 'A1']);
		$second = RecordState::new($users, ['name' => 'A2']);

		$schema = new RepresentationSchema($users);
		$firstField = new RepresentationFieldSchema('first', $users, 'name');
		$secondField = new RepresentationFieldSchema('second', $users, 'name', sourcePath: ['manager']);
		$schema->addField($firstField);
		$schema->addField($secondField);
		$tracked = RepresentationState::fromRecords($schema, ['' => $first, 'manager' => $second]);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('cannot be collapsed to one record');

		$tracked->getSingleRecord();
	}

	public function testGetSingleRecordCollapsesFieldAndRelationItemsToOneRecord(): void
	{
		$users = $this->users();
		$state = RecordState::new($users, ['id' => 10, 'name' => 'A1']);

		$schema = new RepresentationSchema($users);
		$nameField = new RepresentationFieldSchema('name', $users, 'name');
		$schema->addField($nameField);
		$relationSchema = new RepresentationRelationSchema('posts', $users, 'posts', new RepresentationSchema($this->posts()));
		$schema->addRelation($relationSchema);

		$tracked = RepresentationState::fromRecords($schema, ['' => $state]);

		self::assertSame($state, $tracked->getSingleRecord());
	}

	public function testRemoveOnlyRemovesKeyAlias(): void
	{
		$users = $this->users();
		$key = $users->getKey(10);
		$state = RecordState::clean($key, ['name' => 'A1']);
		$map = new RecordStateStore();
		$map->add($state);

		$map->remove($key);

		self::assertNull($map->getByKey($key));
		self::assertSame($state, $map->getByStateHash($state->getStateHash()));
	}

	public function testRemoveStateRemovesStateHashAndKeyHashIndexes(): void
	{
		$users = $this->users();
		$key = $users->getKey(10);
		$state = RecordState::clean($key, ['name' => 'A1']);
		$map = new RecordStateStore();
		$map->add($state);

		$map->removeState($state);

		self::assertNull($map->getByStateHash($state->getStateHash()));
		self::assertNull($map->getByKey($key));
		self::assertSame([], $map->getAll());
	}

	public function testClearClearsStateHashAndKeyHashIndexes(): void
	{
		$users = $this->users();
		$key = $users->getKey(10);
		$state = RecordState::clean($key, ['name' => 'A1']);
		$map = new RecordStateStore();
		$map->add($state);

		$map->clear();

		self::assertNull($map->getByStateHash($state->getStateHash()));
		self::assertNull($map->getByKey($key));
		self::assertSame([], $map->getAll());
	}

	public function testBindCleanCreatesReusesBackfillsAndRejectsRemovedWithCustomMessage(): void
	{
		$users = $this->users();
		$key = $users->getKey(10);
		$store = new RecordStateStore();

		$created = $store->bindClean($key, ['id' => 10, 'name' => 'A1']);
		self::assertTrue($created->isClean());
		self::assertSame($created, $store->getByKey($key));
		self::assertSame($created, $store->getByStateHash($created->getStateHash()));

		$reused = $store->bindClean($key, ['id' => 99, 'name' => 'Ignored', 'email' => 'a1@example.com']);
		self::assertSame($created, $reused);
		self::assertSame('A1', $reused->getValue('name'));
		self::assertSame('a1@example.com', $reused->getValue('email'));
		self::assertTrue($reused->isClean());

		$reused->markRemoved();

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('Custom removed error.');
		$store->bindClean($key, ['id' => 10], 'Custom removed error.');
	}

	private function postUser(): CollectionInterface
	{
		return (new Definitions())
			->collection('post_user')
			->primaryKey('post_id', 'user_id')
			->field('post_id', 'int')->end()
			->field('user_id', 'int')->end()
			->end()->build()->getCollection('post_user');
	}

	/**
	 * @param list<string> $fieldNames
	 */
	private function trackedFor(RecordState $record, array $fieldNames): RepresentationState
	{
		$schema = new RepresentationSchema($record->getCollection());
		foreach ($fieldNames as $fieldName) {
			$fieldSchema = new RepresentationFieldSchema($fieldName, $record->getCollection(), $fieldName);
			$schema->addField($fieldSchema);
		}

		return RepresentationState::fromRecords($schema, ['' => $record]);
	}
}
