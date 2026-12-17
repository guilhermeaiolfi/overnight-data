<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\FlushExecutor;
use ON\Data\ORM\Record\RecordLifecycle;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\Sync\FlatIntentOp;
use ON\Data\ORM\Representation\Sync\RepresentationIntent;
use ON\Data\ORM\Representation\Sync\RepresentationIntentLifecycle;
use ON\Data\ORM\SessionCheckpoint;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\ORM\Support\RepresentationStateObjectRegistry;
use Tests\ON\Data\Support\CallbackCommandExecutor;

final class SessionCheckpointTest extends TestCase
{
	use OrmFixture;

	public function testRestoreRevertsTrackedObjectsInPlaceAcrossAllStores(): void
	{
		[$users, $posts] = $this->usersAndPosts();
		$ownerRecord = RecordState::new($users, ['name' => null]);
		$existingPostKey = $posts->getKey(2);
		$existingPost = RecordState::clean($existingPostKey, ['id' => 2, 'title' => 'Existing', 'user_id' => 1]);
		$extraPost = RecordState::new($posts, ['title' => 'Extra']);

		$userSchema = new RepresentationSchema($users);
		$userSchema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$userSchema->addField(new RepresentationFieldSchema('email', $users, 'email'));
		$ownerDto = $this->representation(['name' => null]);
		$ownerState = RepresentationState::fromRecords($userSchema, ['' => $ownerRecord]);

		$manyState = ToManyRelationState::partial($ownerRecord, 'posts', [$existingPost]);
		$managerState = new ToOneRelationState($ownerRecord, 'manager', $ownerRecord);

		$intentDto = $this->representation(['name' => 'Draft']);
		$intent = new RepresentationIntent(RepresentationIntentLifecycle::Create, $userSchema);
		$intent->addFlatOp(new FlatIntentOp('posts', RepresentationIntentLifecycle::Create));

		$context = new SessionContext();
		$context->getRecords()->add($ownerRecord);
		$context->getRecords()->add($existingPost);
		$context->getRepresentations()->add($ownerDto, $ownerState);
		$context->getRelations()->add($manyState);
		$context->getRelations()->add($managerState);
		$context->getIntents()->set($intentDto, $intent);

		$checkpoint = SessionCheckpoint::capture($context);

		// Mutate existing tracked objects in-place AND mutate store memberships.
		$ownerRecord->setValue('name', 'Mutated');
		$ownerRecord->markClean($users->getKey(10));
		$existingPost->markRemoved();
		$ownerState->acceptSyncedValues(['email' => 'a@example.test', 'name' => 'Mutated']);

		$manyState->add($extraPost);
		$manyState->remove($existingPost);
		$manyState->markFullyLoaded();

		$managerState->set($existingPost);

		$intent->setLifecycle(RepresentationIntentLifecycle::Update);
		$intent->setSchema(null);
		$intent->setIdentity($users->getKey(10));
		$intent->addFlatOp(new FlatIntentOp('profile', RepresentationIntentLifecycle::Update));

		$addedRecord = RecordState::new($users, ['name' => 'AddedLater']);
		$context->getRecords()->add($addedRecord);
		$addedDto = $this->representation(['name' => 'AddedLater']);
		$context->getRepresentations()->add($addedDto, RepresentationState::fromRecords($userSchema, ['' => $addedRecord]));
		$addedRelation = new ToManyRelationState($addedRecord, 'posts');
		$context->getRelations()->add($addedRelation);
		$context->getRelations()->remove($ownerRecord, 'manager');
		$context->getIntents()->remove($intentDto);
		$context->getIntents()->set($addedDto, new RepresentationIntent(RepresentationIntentLifecycle::Update));

		$checkpoint->restore();

		self::assertSame($ownerRecord, $context->getRecords()->getByStateHash($ownerRecord->getStateHash()));
		self::assertSame($existingPost, $context->getRecords()->getByKey($existingPostKey));
		self::assertNull($context->getRecords()->getByStateHash($addedRecord->getStateHash()));
		self::assertNull($context->getRecords()->getByKey($users->getKey(10)));

		self::assertTrue($ownerRecord->isNew());
		self::assertSame(RecordLifecycle::NEW, $ownerRecord->getLifecycle());
		self::assertNull($ownerRecord->getKey());
		self::assertSame(['name' => null], $ownerRecord->getValues());
		self::assertSame(['name' => null], $ownerRecord->getOriginalValues());
		self::assertTrue($existingPost->isClean());

		self::assertSame($ownerState, $context->getRepresentations()->get($ownerDto));
		self::assertFalse($context->getRepresentations()->has($addedDto));
		self::assertTrue($ownerState->hasBaseline('name'));
		self::assertNull($ownerState->getBaseline('name'));
		self::assertFalse($ownerState->hasBaseline('email'));

		self::assertSame($manyState, $context->getRelations()->get($ownerRecord, 'posts'));
		self::assertSame($managerState, $context->getRelations()->get($ownerRecord, 'manager'));
		self::assertNull($context->getRelations()->get($addedRecord, 'posts'));
		self::assertTrue($manyState->isPartiallyLoaded());
		self::assertFalse($manyState->hasChanges());
		self::assertSame([$existingPost], $manyState->getItems());
		self::assertSame($ownerRecord, $managerState->getTarget());
		self::assertSame($ownerRecord, $managerState->getBaselineTarget());

		self::assertSame($intent, $context->getIntents()->get($intentDto));
		self::assertFalse($context->getIntents()->has($addedDto));
		self::assertTrue($intent->isCreate());
		self::assertSame($userSchema, $intent->getSchema());
		self::assertNull($intent->getIdentity());
		self::assertCount(1, $intent->getFlatOps());
	}

	public function testRestoreCanBeRepeatedAfterFurtherMutations(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$dto = $this->representation(['name' => 'Ada']);
		$state = RepresentationState::fromRecords($schema, ['' => $record]);
		$intent = new RepresentationIntent(RepresentationIntentLifecycle::Update, $schema);
		$context = $this->context(records: $this->records($record));
		$context->getRepresentations()->add($dto, $state);
		$context->getIntents()->set($dto, $intent);
		$checkpoint = SessionCheckpoint::capture($context);

		foreach (['Grace', 'Marie'] as $name) {
			$record->setValue('name', $name);
			$state->acceptSyncedValues(['name' => $name]);
			$intent->setLifecycle(RepresentationIntentLifecycle::Create);
			$context->getRepresentations()->remove($dto);
			$context->getIntents()->remove($dto);
			$checkpoint->restore();

			self::assertSame('Ada', $record->getValue('name'));
			self::assertTrue($record->isClean());
			self::assertSame($state, $context->getRepresentations()->get($dto));
			self::assertSame('Ada', $state->getBaseline('name'));
			self::assertSame($intent, $context->getIntents()->get($dto));
			self::assertTrue($intent->isUpdate());
		}
	}

	public function testRestoreKeepsRemovedKeyAliasAbsent(): void
	{
		$users = $this->users();
		$key = $users->getKey(1);
		$record = RecordState::clean($key, ['id' => 1, 'name' => 'Ada']);
		$context = $this->context(records: $this->records($record));
		$context->getRecords()->remove($key);
		$checkpoint = SessionCheckpoint::capture($context);
		$context->getRecords()->indexKey($record);

		$checkpoint->restore();

		self::assertNull($context->getRecords()->getByKey($key));
		self::assertSame($record, $context->getRecords()->getByStateHash($record->getStateHash()));
	}

	public function testAtomicRetainsReassignedKeyAliasAndRethrowsOriginalException(): void
	{
		$users = $this->users();
		$key = $users->getKey(1);
		$local = RecordState::new($users, ['name' => 'Ada']);
		$records = $this->records($local);
		$local->markClean($key);
		$records->indexKey($local);
		$records->remove($key);
		$replacement = RecordState::clean($key, ['id' => 1, 'name' => 'Grace']);
		$records->add($replacement);
		$context = $this->context(records: $records);
		$failure = new RuntimeException('abort atomic');

		try {
			$context->atomic(static function () use ($records, $replacement, $local, $failure): void {
				$records->removeState($replacement);
				$records->indexKey($local);

				throw $failure;
			});
			self::fail('Expected the original exception to propagate.');
		} catch (RuntimeException $exception) {
			self::assertSame($failure, $exception);
		}

		self::assertSame($local, $records->getByStateHash($local->getStateHash()));
		self::assertSame($replacement, $records->getByStateHash($replacement->getStateHash()));
		self::assertSame($replacement, $records->getByKey($key));
	}

	public function testRestoreRetainsCustomRelationStoreMembership(): void
	{
		$owner = RecordState::new($this->users(), []);
		$context = $this->context(records: $this->records($owner));
		$state = $this->createStub(RelationStateInterface::class);
		$state->method('getOwner')->willReturn($owner);
		$state->method('getRelationName')->willReturn('custom');
		$context->getRelations()->add($state);
		$checkpoint = SessionCheckpoint::capture($context);
		$context->getRelations()->remove($owner, 'custom');
		$context->getRelations()->add(new ToManyRelationState($owner, 'custom'));

		$checkpoint->restore();

		self::assertSame($state, $context->getRelations()->get($owner, 'custom'));
	}

	public function testAtomicReturnsResultOnSuccessAndRestoresOnFailure(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$context = $this->context(records: $this->records($record));

		$value = $context->atomic(function () use ($record): string {
			$record->setValue('name', 'Grace');

			return 'ok';
		});

		self::assertSame('ok', $value);
		self::assertSame('Grace', $record->getValue('name'));
		self::assertTrue($record->isDirty());

		try {
			$context->atomic(function () use ($context, $users, $record): void {
				$record->setValue('name', 'Broken');
				$context->getRecords()->add(RecordState::new($users, ['name' => 'Transient']));

				throw new RuntimeException('abort atomic');
			});
			self::fail('Expected RuntimeException to be rethrown.');
		} catch (RuntimeException $exception) {
			self::assertSame('abort atomic', $exception->getMessage());
		}

		self::assertSame('Grace', $record->getValue('name'));
		self::assertCount(1, $context->getRecords()->getAll());
	}

	public function testFlushExecutorRestoresRecordsBaselinesAndRelationsWhenFlushFails(): void
	{
		[$users, $posts] = $this->usersAndPosts();
		$owner = RecordState::new($users, ['name' => 'Ada']);
		$post = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Old', 'user_id' => 1]);
		$ownerDto = $this->representation(['name' => 'Ada Updated']);

		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$ownerState = RepresentationStateObjectRegistry::remember(
			$ownerDto,
			RepresentationState::fromRecords($schema, ['' => $owner]),
		);
		$many = ToManyRelationState::partial($owner, 'posts');
		$many->add($post);

		$relations = new RelationStateStore();
		$relations->add($many);

		$context = $this->context(
			$this->representations($ownerState),
			$this->records($owner, $post),
			$relations,
		);

		$executor = new CallbackCommandExecutor(static function (CommandInterface $command, array $recorded): CommandResult {
			if (count($recorded) === 1) {
				return new CommandResult(1, ['id' => 10]);
			}

			throw new RuntimeException('db write failed');
		});

		try {
			(new FlushExecutor($executor))->flush($context);
			self::fail('Expected RuntimeException from failing executor.');
		} catch (RuntimeException $exception) {
			self::assertSame('db write failed', $exception->getMessage());
		}

		self::assertTrue($owner->isNew());
		self::assertNull($owner->getKey());
		self::assertSame(['name' => 'Ada'], $owner->getValues());
		self::assertSame('Ada', $ownerState->getBaseline('name'));
		self::assertSame($many, $context->getRelations()->get($owner, 'posts'));
		self::assertTrue($many->hasChanges());
	}

	public function testFlushExecutorPreservesSessionStateWhenPrepareThrowsBeforeCheckpoint(): void
	{
		[$users, $posts] = $this->usersAndPosts();
		$owner = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$many = new ToManyRelationState($owner, 'posts');
		$relations = new RelationStateStore();
		$relations->add($many);
		$context = $this->context(records: $this->records($owner), manyStates: $relations);

		$executor = new CallbackCommandExecutor(static fn (): CommandResult => new CommandResult(1));

		try {
			(new FlushExecutor($executor))->flush($context, prepare: static function (): void {
				throw new RuntimeException('prepare failed');
			});
			self::fail('Expected RuntimeException from prepare.');
		} catch (RuntimeException $exception) {
			self::assertSame('prepare failed', $exception->getMessage());
		}

		self::assertCount(0, $executor->getCommands());
		self::assertSame([$owner], $context->getRecords()->getAll());
		self::assertSame($many, $context->getRelations()->get($owner, 'posts'));
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function usersAndPosts(): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->generator(DatabaseGenerator::class)->end()
			->field('name', 'string')->end()
			->field('email', 'string')->end();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');

		return [$users, $posts];
	}
}
