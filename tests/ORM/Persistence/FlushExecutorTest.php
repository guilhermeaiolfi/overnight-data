<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\NonTransactionalFlushException;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Persistence\CommandExecutor;
use ON\Data\ORM\Persistence\CommandExecutorInterface;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\ExecutedWrite;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\FlushExecutor;
use ON\Data\ORM\Persistence\FlushObserverInterface;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\TransactionalCommandExecutorInterface;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\ORM\Support\RepresentationStateObjectRegistry;
use Tests\ON\Data\Support\CallbackCommandExecutor;
use Tests\ON\Data\Support\RecordingCommandExecutor;
use Tests\ON\Data\Support\Relation\RecordingRelationPersistencePlanner;

final class FlushExecutorTest extends TestCase
{
	use OrmFixture;

	/** @var array<int, list<RecordState>> */
	private array $recordsBySchemaId = [];

	protected function setUp(): void
	{
		RecordingRelationPersistencePlanner::reset();
	}

	public function testFlushSynchronizesRepresentationChangesBeforePersistencePlanning(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'A1']);
		$tracked = $this->tracked($this->representation(['name' => 'A2']), $this->schema([
			'name' => [$record, 'name'],
		]));
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush($this->context($this->representations($tracked), $this->records($record)));

		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame(['name' => 'A2'], $command->getChanges());
	}

	public function testFlushReturnsSyncPlansAndCommandResults(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$tracked = $this->tracked($this->representation(['name' => 'A2']), $this->schema([
			'name' => [$record, 'name'],
		]));
		$commandResult = new CommandResult(1, ['id' => 10]);
		$executor = new RecordingCommandExecutor($commandResult);

		$result = (new FlushExecutor($executor))->flush($this->context($this->representations($tracked), $this->records($record)));

		self::assertCount(1, $result->getSyncPlans());
		self::assertCount(1, $result->getSyncPlans()[0]->getUpdates());
		self::assertSame([$commandResult], $result->getCommandResults());
	}

	public function testFlushStillFlushesDirtyNewAndRemovedRecordsWhenThereAreNoRepresentationChanges(): void
	{
		$users = $this->users();
		$new = RecordState::new($users, ['id' => 20, 'name' => 'New']);
		$dirty = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'A1']);
		$dirty->setValue('name', 'A2');
		$removed = RecordState::clean($users->getKey(30), ['id' => 30, 'name' => 'Removed']);
		$removed->markRemoved();
		$executor = new RecordingCommandExecutor(results: [
			new CommandResult(1),
			new CommandResult(1),
			new CommandResult(1),
		]);

		(new FlushExecutor($executor))->flush($this->context(new RepresentationStateStore(), $this->records($new, $dirty, $removed)));

		self::assertInstanceOf(InsertCommand::class, $executor->getCommands()[0]);
		self::assertInstanceOf(UpdateCommand::class, $executor->getCommands()[1]);
		self::assertInstanceOf(DeleteCommand::class, $executor->getCommands()[2]);
	}

	public function testSyncExceptionPreventsCommandExecution(): void
	{
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$tracked = $this->tracked($this->representation(['name' => 'A3']), $this->schema([
			'name' => [$record, 'name'],
		]));
		$record->setValue('name', 'A2');
		$executor = new RecordingCommandExecutor();

		$this->expectException(SyncException::class);

		try {
			(new FlushExecutor($executor))->flush($this->context($this->representations($tracked), $this->records($record)));
		} finally {
			self::assertSame([], $executor->getCommands());
			self::assertSame('A2', $record->getValue('name'));
		}
	}

	public function testCommandExecutorExceptionBubbles(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'Ada']);
		$executor = new CallbackCommandExecutor(static function (CommandInterface $command, array $commands): CommandResult {
			throw new LogicException('executor failed');
		});

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('executor failed');

		(new FlushExecutor($executor))->flush($this->context(new RepresentationStateStore(), $this->records($record)));
	}

	public function testFailedFlushRestoresRecordValuesAndBaselinesSoAnEditedObjectCanBeRetried(): void
	{
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'Original']);
		$object = $this->representation(['name' => 'Changed']);
		$tracked = $this->tracked($object, $this->schema(['name' => [$record, 'name']]));
		$context = $this->context($this->representations($tracked), $this->records($record));
		$executor = new CallbackCommandExecutor(static function (CommandInterface $command, array $commands): CommandResult {
			if (count($commands) === 1) {
				throw new LogicException('transient failure');
			}

			return new CommandResult(1);
		});
		$flusher = new FlushExecutor($executor);

		try {
			$flusher->flush($context);
			self::fail('Expected the first flush to fail.');
		} catch (LogicException $exception) {
			self::assertSame('transient failure', $exception->getMessage());
		}

		self::assertSame('Original', $record->getValue('name'));
		self::assertSame('Original', $tracked->getBaseline('name'));

		$result = $flusher->flush($context);
		self::assertCount(1, $result->getCommandResults());
		self::assertSame('Changed', $record->getValue('name'));
		self::assertTrue($record->isClean());
		$object->name = 'Changed again';
		self::assertCount(1, $flusher->flush($context)->getCommandResults());
	}

	public function testFailedFlushDoesNotExecuteLaterDependentCommands(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$owner = RecordState::new($users, ['name' => 'Owner']);
		$child = RecordState::new($posts, ['title' => 'Post']);
		$collection = new ToManyRelationState($owner, 'posts');
		$collection->add($child);
		$executor = new CallbackCommandExecutor(static function (CommandInterface $command, array $commands): CommandResult {
			throw new LogicException('owner insert failed');
		});

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('owner insert failed');

		try {
			(new FlushExecutor($executor))->flush($this->context(
				new RepresentationStateStore(),
				$this->records($owner, $child),
				$this->manyStates($collection)
			));
		} finally {
			self::assertCount(1, $executor->getCommands());
			self::assertSame($users, $executor->getCommands()[0]->getCollection());
			self::assertTrue($owner->isNew());
			self::assertTrue($child->isNew());
		}
	}

	public function testGeneratedKeyIsMergedBeforeDependentCommandExecutes(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$owner = RecordState::new($users, ['name' => 'Owner']);
		$child = RecordState::new($posts, ['title' => 'Post']);
		$collection = new ToManyRelationState($owner, 'posts');
		$collection->add($child);
		$executor = new CallbackCommandExecutor(static function (CommandInterface $command, array $commands): CommandResult {
			if (count($commands) === 1) {
				return new CommandResult(1, ['id' => 10]);
			}

			if (! $command instanceof InsertCommand) {
				throw new LogicException('Expected child insert.');
			}

			if ($command->getValues()['user_id'] !== 10) {
				throw new LogicException('Dependent command executed before generated key merge.');
			}

			return new CommandResult(1, ['id' => 5]);
		});

		(new FlushExecutor($executor))->flush($this->context(
			new RepresentationStateStore(),
			$this->records($owner, $child),
			$this->manyStates($collection)
		));

		self::assertSame(10, $owner->getValue('id'));
		self::assertCount(2, $executor->getCommands());
		self::assertFalse($this->commandContainsValueRef($executor->getCommands()[1]));
	}

	public function testManyToManyThroughRowWithUnresolvedValuesFailsBeforeWritingThroughRow(): void
	{
		[$users, $tags, $through] = $this->usersWithTags();
		$owner = RecordState::new($users, ['name' => 'Owner']);
		$target = RecordState::clean($tags->getKey(3), ['id' => 3, 'label' => 'Tag']);
		$collection = new ToManyRelationState($owner, 'tags');
		$collection->add($target);
		$executor = new RecordingCommandExecutor(new CommandResult(1));

		$this->expectException(InvalidCommandException::class);

		try {
			(new FlushExecutor($executor))->flush($this->context(
				new RepresentationStateStore(),
				$this->records($owner, $target),
				$this->manyStates($collection)
			));
		} finally {
			self::assertCount(1, $executor->getCommands());
			self::assertSame($users, $executor->getCommands()[0]->getCollection());
			self::assertNotSame($through, $executor->getCommands()[0]->getCollection());
			self::assertTrue($collection->hasChanges());
		}
	}

	public function testTransactionalFailureRestoresGeneratedValuesAndLeavesRelationChangesPending(): void
	{
		[$users, $tags] = $this->usersWithTags();
		$owner = RecordState::new($users, ['name' => 'Owner']);
		$target = RecordState::clean($tags->getKey(3), ['id' => 3, 'label' => 'Tag']);
		$collection = new ToManyRelationState($owner, 'tags');
		$collection->add($target);
		$records = $this->records($owner, $target);
		$executor = new class () implements TransactionalCommandExecutorInterface {
			public int $transactions = 0;

			/** @var list<CommandInterface> */
			public array $commands = [];

			public function execute(CommandInterface $command): CommandResult
			{
				$this->commands[] = $command;

				return match (count($this->commands)) {
					1 => new CommandResult(1, ['id' => 10]),
					default => throw new LogicException('through insert failed'),
				};
			}

			public function isInTransaction(): ?bool
			{
				return null;
			}

			public function transaction(callable $callback): mixed
			{
				++$this->transactions;

				return $callback();
			}
		};

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('through insert failed');

		try {
			(new FlushExecutor($executor))->flush($this->context(
				new RepresentationStateStore(),
				$records,
				$this->manyStates($collection)
			));
		} finally {
			self::assertSame(1, $executor->transactions);
			self::assertCount(2, $executor->commands);
			self::assertTrue($owner->isNew());
			self::assertFalse($owner->hasValue('id'));
			self::assertNull($owner->getKey());
			self::assertSame(['name' => 'Owner'], $owner->getValues());
			self::assertSame($owner, $records->getAll()[0]);
			self::assertTrue($collection->hasChanges());
		}
	}

	public function testFlushPrefersTransactionalPathWheneverExecutorSupportsTransactions(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'Ada']);
		$executor = new class () implements TransactionalCommandExecutorInterface {
			public int $transactions = 0;

			public bool $insideTransaction = false;

			/** @var list<CommandInterface> */
			public array $commands = [];

			public function execute(CommandInterface $command): CommandResult
			{
				if (! $this->insideTransaction) {
					throw new LogicException('FlushExecutor used the non-transactional path.');
				}

				$this->commands[] = $command;

				return new CommandResult(1);
			}

			public function isInTransaction(): ?bool
			{
				return null;
			}

			public function transaction(callable $callback): mixed
			{
				++$this->transactions;

				$this->insideTransaction = true;

				try {
					return $callback();
				} finally {
					$this->insideTransaction = false;
				}
			}
		};

		(new FlushExecutor($executor))->flush($this->context(new RepresentationStateStore(), $this->records($record)));

		self::assertSame(1, $executor->transactions);
		self::assertCount(1, $executor->commands);
		self::assertTrue($record->isClean());
	}

	public function testFlushRefusesNonTransactionalExecutor(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'Ada']);
		$executor = new class () implements CommandExecutorInterface {
			public function execute(CommandInterface $command): CommandResult
			{
				return new CommandResult(1);
			}
		};

		$this->expectException(NonTransactionalFlushException::class);

		(new FlushExecutor($executor))->flush(
			$this->context(new RepresentationStateStore(), $this->records($record)),
			prepare: static fn () => self::fail('Rejected flush must leave pending work untouched.'),
		);
	}

	public function testPreparationRunsInsideFlushBeforeTransactionAndAbortsCleanlyWhenTransactionThrows(): void
	{
		$inner = new class () implements TransactionalCommandExecutorInterface {
			public function execute(CommandInterface $command): CommandResult
			{
				return new CommandResult(1);
			}

			public function isInTransaction(): ?bool
			{
				return false;
			}

			public function transaction(callable $callback): mixed
			{
				throw new InvalidCommandException('Transaction failed to start.');
			}
		};
		$users = (new Definitions())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->end()->build()->getCollection('users');
		$record = RecordState::new($users, ['id' => 1, 'name' => 'Ada']);
		$flusher = new FlushExecutor(new CommandExecutor($inner));
		$context = $this->context(new RepresentationStateStore(), $this->records($record));

		$this->expectException(InvalidCommandException::class);
		$flusher->flush($context);
	}

	public function testTransactionalFlushRunsSchedulerInsideTransactionWithImmediateValueMergeAndDeferredFinalizers(): void
	{
		[$users, $tags, $through] = $this->usersWithTags();
		$owner = RecordState::new($users, ['name' => 'Owner']);
		$target = RecordState::new($tags, ['label' => 'Tag']);
		$collection = new ToManyRelationState($owner, 'tags');
		$collection->add($target);
		$records = $this->records($owner, $target);
		$executor = new class () implements TransactionalCommandExecutorInterface {
			public bool $insideTransaction = false;

			/** @var list<CommandInterface> */
			public array $commands = [];

			public function execute(CommandInterface $command): CommandResult
			{
				if (! $this->insideTransaction) {
					throw new LogicException('Commands must execute inside the transaction.');
				}

				$this->commands[] = $command;

				return match (count($this->commands)) {
					1 => new CommandResult(1, ['id' => 10]),
					2 => new CommandResult(1, ['id' => 3]),
					default => new CommandResult(1),
				};
			}

			public function isInTransaction(): ?bool
			{
				return null;
			}

			public function transaction(callable $callback): mixed
			{
				$this->insideTransaction = true;

				try {
					return $callback();
				} finally {
					$this->insideTransaction = false;
				}
			}
		};

		(new FlushExecutor($executor))->flush($this->context(
			new RepresentationStateStore(),
			$records,
			$this->manyStates($collection)
		));

		self::assertCount(3, $executor->commands);
		self::assertSame(10, $owner->getValue('id'));
		self::assertSame(3, $target->getValue('id'));
		self::assertTrue($owner->isClean());
		self::assertTrue($target->isClean());
		self::assertFalse($collection->hasChanges());
		$throughCommand = $executor->commands[2];
		if (! $throughCommand instanceof InsertCommand) {
			self::fail('Expected a through insert command.');
		}

		self::assertSame($through, $throughCommand->getCollection());
		self::assertSame(['user_id' => 10, 'tag_id' => 3], $throughCommand->getValues());
	}

	public function testTransactionalFlushDefersStateCleanupUntilTransactionSucceeds(): void
	{
		RecordingRelationPersistencePlanner::$addCommand = true;
		$users = $this->usersWithPosts();
		$dirty = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'before']);
		$dirty->setValue('name', 'dirty');
		$removed = RecordState::clean($users->getKey(20), ['id' => 20, 'name' => 'removed']);
		$removed->markRemoved();
		$records = $this->records($dirty, $removed);
		$collection = $this->changedToManyRelationState($dirty, $records);
		$executor = new class () implements TransactionalCommandExecutorInterface {
			public int $transactions = 0;

			/** @var list<CommandInterface> */
			public array $commands = [];

			public function execute(CommandInterface $command): CommandResult
			{
				$this->commands[] = $command;
				if ($command instanceof InsertCommand) {
					throw new LogicException('relation command failed');
				}

				return new CommandResult(1);
			}

			public function isInTransaction(): ?bool
			{
				return null;
			}

			public function transaction(callable $callback): mixed
			{
				++$this->transactions;

				return $callback();
			}
		};

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('relation command failed');

		try {
			(new FlushExecutor($executor))->flush($this->context(
				new RepresentationStateStore(),
				$records,
				$this->manyStates($collection)
			));
		} finally {
			self::assertSame(1, $executor->transactions);
			self::assertCount(3, $executor->commands);
			self::assertTrue($dirty->isDirty());
			self::assertSame(['id' => 10, 'name' => 'before'], $dirty->getOriginalValues());
			self::assertTrue($removed->isRemoved());
			self::assertSame($removed, $records->getByKey($users->getKey(20)));
			self::assertTrue($collection->hasChanges());
		}
	}

	public function testNewRecordChangedThroughRepresentationSyncIsInsertedWithSynchronizedValues(): void
	{
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$tracked = $this->tracked($this->representation(['name' => 'A2']), $this->schema([
			'name' => [$record, 'name'],
		]));
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush($this->context($this->representations($tracked), $this->records($record)));

		$command = $executor->getCommands()[0];
		if (! $command instanceof InsertCommand) {
			self::fail('Expected an insert command.');
		}

		self::assertSame(['name' => 'A2'], $command->getValues());
	}

	public function testDirtyRecordChangedThroughRepresentationSyncIsUpdatedAndMarkedClean(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'A1']);
		$tracked = $this->tracked($this->representation(['name' => 'A2']), $this->schema([
			'name' => [$record, 'name'],
		]));
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush($this->context($this->representations($tracked), $this->records($record)));

		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame(['name' => 'A2'], $command->getChanges());
		self::assertTrue($record->isClean());
		self::assertSame(['id' => 10, 'name' => 'A2'], $record->getOriginalValues());
	}

	public function testRemovedRecordsExecuteDeleteCommandsAndLeaveTheRecordStore(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'A1']);
		$records = $this->records($record);
		$record->markRemoved();
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush($this->context(new RepresentationStateStore(), $records));

		self::assertInstanceOf(DeleteCommand::class, $executor->getCommands()[0]);
		self::assertSame([], $records->getAll());
	}

	public function testSecondFlushAfterSuccessfulInsertDoesNotInsertAgain(): void
	{
		$record = RecordState::new($this->users(), ['id' => 10, 'name' => 'A1']);
		$records = $this->records($record);
		$executor = new RecordingCommandExecutor();
		$flusher = new FlushExecutor($executor);

		$flusher->flush($this->context(new RepresentationStateStore(), $records));
		$flusher->flush($this->context(new RepresentationStateStore(), $records));

		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(InsertCommand::class, $executor->getCommands()[0]);
	}

	public function testSecondFlushAfterSuccessfulUpdateDoesNotUpdateAgain(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'A1']);
		$record->setValue('name', 'A2');
		$records = $this->records($record);
		$executor = new RecordingCommandExecutor();
		$flusher = new FlushExecutor($executor);

		$flusher->flush($this->context(new RepresentationStateStore(), $records));
		$flusher->flush($this->context(new RepresentationStateStore(), $records));

		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(UpdateCommand::class, $executor->getCommands()[0]);
	}

	public function testSecondFlushAfterSuccessfulDeleteDoesNotDeleteAgain(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'A1']);
		$record->markRemoved();
		$records = $this->records($record);
		$executor = new RecordingCommandExecutor();
		$flusher = new FlushExecutor($executor);

		$flusher->flush($this->context(new RepresentationStateStore(), $records));
		$flusher->flush($this->context(new RepresentationStateStore(), $records));

		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(DeleteCommand::class, $executor->getCommands()[0]);
	}

	public function testSecondFlushAfterToManyRelationAddDoesNotRepeatRelationCommand(): void
	{
		[$users, $tags, $through] = $this->usersWithTags();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$target = RecordState::clean($tags->getKey(5), ['id' => 5, 'label' => 'Tag']);
		$collection = new ToManyRelationState($owner, 'tags');
		$collection->add($target);
		$executor = new RecordingCommandExecutor();
		$flusher = new FlushExecutor($executor);

		$representations = new RepresentationStateStore();
		$records = $this->records($owner, $target);
		$manyStates = $this->manyStates($collection);

		$flusher->flush($this->context($representations, $records, $manyStates));
		$flusher->flush($this->context($representations, $records, $manyStates));

		self::assertFalse($collection->hasChanges());
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		self::assertInstanceOf(InsertCommand::class, $command);
		self::assertSame($through, $command->getCollection());
	}

	public function testSecondFlushAfterToManyRelationRemoveDoesNotRepeatRelationCommand(): void
	{
		[$users, $tags, $through] = $this->usersWithTags();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$target = RecordState::clean($tags->getKey(5), ['id' => 5, 'label' => 'Tag']);
		$collection = ToManyRelationState::full($owner, 'tags', [$target]);
		$collection->remove($target);
		$representations = new RepresentationStateStore();
		$records = $this->records($owner, $target);
		$manyStates = $this->manyStates($collection);
		$executor = new RecordingCommandExecutor();
		$flusher = new FlushExecutor($executor);

		$flusher->flush($this->context($representations, $records, $manyStates));
		$flusher->flush($this->context($representations, $records, $manyStates));

		self::assertFalse($collection->hasChanges());
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		self::assertInstanceOf(DeleteCommand::class, $command);
		self::assertSame($through, $command->getCollection());
	}

	public function testSecondFlushAfterToOneRelationSetDoesNotRepeatForeignKeyUpdate(): void
	{
		[$posts, $users] = $this->postsWithDefaultBelongsToAuthor();
		$owner = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Post', 'author_id' => null]);
		$target = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Author']);
		$reference = new ToOneRelationState($owner, 'author');
		$reference->set($target);
		$executor = new RecordingCommandExecutor();
		$flusher = new FlushExecutor($executor);

		$flusher->flush($this->context(new RepresentationStateStore(), $this->records($owner, $target), new RelationStateStore(), $this->oneStates($reference)));
		$flusher->flush($this->context(new RepresentationStateStore(), $this->records($owner, $target), new RelationStateStore(), $this->oneStates($reference)));

		self::assertFalse($reference->hasChanges());
		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(UpdateCommand::class, $executor->getCommands()[0]);
	}

	public function testSecondFlushAfterToOneRelationClearDoesNotRepeatForeignKeyNulling(): void
	{
		[$posts, $users] = $this->postsWithDefaultBelongsToAuthor();
		$owner = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Post', 'author_id' => 10]);
		$target = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Author']);
		$reference = new ToOneRelationState($owner, 'author', $target);
		$reference->clear();
		$executor = new RecordingCommandExecutor();
		$flusher = new FlushExecutor($executor);

		$flusher->flush($this->context(new RepresentationStateStore(), $this->records($owner, $target), new RelationStateStore(), $this->oneStates($reference)));
		$flusher->flush($this->context(new RepresentationStateStore(), $this->records($owner, $target), new RelationStateStore(), $this->oneStates($reference)));

		self::assertFalse($reference->hasChanges());
		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(UpdateCommand::class, $executor->getCommands()[0]);
	}

	public function testRepresentationSyncRunsBeforeRelationPersistencePlanning(): void
	{
		$users = $this->usersWithPosts();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'before']);
		$tracked = $this->tracked($this->representation(['name' => 'after']), $this->schema([
			'name' => [$record, 'name'],
		]));
		$records = $this->records($record);
		$manyStates = $this->manyStates($this->changedToManyRelationState($record, $records));

		(new FlushExecutor(new RecordingCommandExecutor()))->flush($this->context($this->representations($tracked), $records, $manyStates));

		self::assertSame(['after'], RecordingRelationPersistencePlanner::$observedOwnerValues);
	}

	public function testChangedToOneRelationStateIsPlannedAndClearedAfterFlush(): void
	{
		$users = $this->usersWithProfile();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$records = $this->records($record);
		$reference = $this->changedToOneRelationState($record, $records);
		$relations = $this->oneStates($reference);

		(new FlushExecutor(new RecordingCommandExecutor()))->flush($this->context(
			new RepresentationStateStore(),
			$records,
			$relations,
		));

		self::assertCount(1, RecordingRelationPersistencePlanner::$changes);
		self::assertInstanceOf(ToOneRelationChange::class, RecordingRelationPersistencePlanner::$changes[0]);
		self::assertSame($record->getStateHash(), RecordingRelationPersistencePlanner::$changes[0]->getOwner()->getStateHash());
		self::assertFalse($reference->hasChanges());
	}

	public function testPlannedToOneRelationStateChangesAreClearedOnlyAfterSuccessfulFlush(): void
	{
		$users = $this->usersWithProfile();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$records = $this->records($record);
		$reference = $this->changedToOneRelationState($record, $records);

		(new FlushExecutor(new RecordingCommandExecutor()))->flush($this->context(
			new RepresentationStateStore(),
			$records,
			new RelationStateStore(),
			$this->oneStates($reference)
		));

		self::assertFalse($reference->hasChanges());
	}

	public function testRelationPersistencePlanningRunsBeforeRecordScheduling(): void
	{
		RecordingRelationPersistencePlanner::$mutateOwnerField = 'name';
		RecordingRelationPersistencePlanner::$mutateOwnerValue = 'planned';
		$users = $this->usersWithPosts();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'before']);
		$records = $this->records($record);
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush($this->context(
			new RepresentationStateStore(),
			$records,
			$this->manyStates($this->changedToManyRelationState($record, $records))
		));

		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame(['name' => 'planned'], $command->getChanges());
	}

	public function testRelationProducedCommandsExecuteAfterScalarRecordCommandsAndResultsKeepOrder(): void
	{
		RecordingRelationPersistencePlanner::$addCommand = true;
		$users = $this->usersWithPosts();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'before']);
		$record->setValue('name', 'dirty');
		$records = $this->records($record);
		$scalarResult = new CommandResult(1);
		$relationResult = new CommandResult(1);
		$executor = new RecordingCommandExecutor(results: [$scalarResult, $relationResult]);

		$result = (new FlushExecutor($executor))->flush($this->context(
			new RepresentationStateStore(),
			$records,
			$this->manyStates($this->changedToManyRelationState($record, $records))
		));

		self::assertInstanceOf(UpdateCommand::class, $executor->getCommands()[0]);
		self::assertInstanceOf(InsertCommand::class, $executor->getCommands()[1]);
		self::assertSame([$scalarResult, $relationResult], $result->getCommandResults());
	}

	public function testRelationCollectionsClearChangesOnlyAfterAllCommandsSucceed(): void
	{
		RecordingRelationPersistencePlanner::$addCommand = true;
		$record = RecordState::clean($this->usersWithPosts()->getKey(10), ['id' => 10, 'name' => 'before']);
		$records = $this->records($record);
		$collection = $this->changedToManyRelationState($record, $records);

		(new FlushExecutor(new RecordingCommandExecutor()))->flush($this->context(
			new RepresentationStateStore(),
			$records,
			$this->manyStates($collection)
		));

		self::assertFalse($collection->hasChanges());
	}

	public function testRelationChangesAreNotClearedIfRelationPlanningThrows(): void
	{
		$users = $this->usersWithPosts();
		RecordingRelationPersistencePlanner::$effectsCallback = static function (): iterable {
			throw new RelationPersistenceException('relation planning failed');
		};
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'before']);
		$records = $this->records($record);
		$collection = $this->changedToManyRelationState($record, $records);
		$executor = new RecordingCommandExecutor();

		$this->expectException(RelationPersistenceException::class);

		try {
			(new FlushExecutor($executor))->flush($this->context(
				new RepresentationStateStore(),
				$records,
				$this->manyStates($collection)
			));
		} finally {
			self::assertTrue($collection->hasChanges());
			self::assertSame([], $executor->getCommands());
		}
	}

	public function testReferenceChangesAreNotClearedIfRelationPlanningThrows(): void
	{
		$users = $this->usersWithProfile(false);
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'before']);
		$records = $this->records($record);
		$reference = $this->changedToOneRelationState($record, $records);
		$executor = new RecordingCommandExecutor();

		$this->expectException(RelationPersistenceException::class);

		try {
			(new FlushExecutor($executor))->flush($this->context(
				new RepresentationStateStore(),
				$records,
				new RelationStateStore(),
				$this->oneStates($reference)
			));
		} finally {
			self::assertTrue($reference->hasChanges());
			self::assertSame([], $executor->getCommands());
		}
	}

	public function testHasManyAddFlushMutatesChildForeignKeyBeforeScalarRecordFlush(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Post', 'user_id' => null]);
		$collection = new ToManyRelationState($owner, 'posts');
		$collection->add($child);
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush($this->context(
			new RepresentationStateStore(),
			$this->records($owner, $child),
			$this->manyStates($collection)
		));

		self::assertSame(10, $child->getValue('user_id'));
		self::assertFalse($collection->hasChanges());
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame($posts, $command->getCollection());
		self::assertSame(['id' => 5], $command->getIdentity());
		self::assertSame(['user_id' => 10], $command->getChanges());
	}

	public function testHasManyAddWithGeneratedOwnerKeyFlushesOwnerThenChildWithConcreteForeignKey(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$owner = RecordState::new($users, ['name' => 'Owner']);
		$child = RecordState::new($posts, ['title' => 'Post']);
		$collection = new ToManyRelationState($owner, 'posts');
		$collection->add($child);
		$executor = new RecordingCommandExecutor(results: [
			new CommandResult(1, ['id' => 10]),
			new CommandResult(1, ['id' => 5]),
		]);

		(new FlushExecutor($executor))->flush($this->context(
			new RepresentationStateStore(),
			$this->records($owner, $child),
			$this->manyStates($collection)
		));

		self::assertFalse($collection->hasChanges());
		self::assertSame(10, $owner->getValue('id'));
		self::assertSame(10, $child->getValue('user_id'));
		self::assertCount(2, $executor->getCommands());
		$ownerCommand = $executor->getCommands()[0];
		$childCommand = $executor->getCommands()[1];
		self::assertInstanceOf(InsertCommand::class, $ownerCommand);
		self::assertInstanceOf(InsertCommand::class, $childCommand);
		self::assertSame($users, $ownerCommand->getCollection());
		self::assertSame($posts, $childCommand->getCollection());
		self::assertSame(['name' => 'Owner'], $ownerCommand->getValues());
		self::assertSame(['title' => 'Post', 'user_id' => 10], $childCommand->getValues());
		self::assertNotContains('ref', array_map(
			static fn (mixed $value): string => $value instanceof ValueRef ? 'ref' : 'scalar',
			array_merge($ownerCommand->getValues(), $childCommand->getValues()),
		));
	}

	public function testManyToManyAddWithGeneratedOwnerAndTargetKeysFlushesThroughCommandWithConcreteValues(): void
	{
		[$users, $tags, $through] = $this->usersWithTags();
		$owner = RecordState::new($users, ['name' => 'Owner']);
		$target = RecordState::new($tags, ['label' => 'Tag']);
		$collection = new ToManyRelationState($owner, 'tags');
		$collection->add($target);
		$executor = new RecordingCommandExecutor(results: [
			new CommandResult(1, ['id' => 10]),
			new CommandResult(1, ['id' => 3]),
			new CommandResult(1),
		]);

		(new FlushExecutor($executor))->flush($this->context(
			new RepresentationStateStore(),
			$this->records($owner, $target),
			$this->manyStates($collection)
		));

		self::assertSame(10, $owner->getValue('id'));
		self::assertSame(3, $target->getValue('id'));
		self::assertFalse($collection->hasChanges());
		self::assertCount(3, $executor->getCommands());
		self::assertInstanceOf(InsertCommand::class, $executor->getCommands()[0]);
		self::assertInstanceOf(InsertCommand::class, $executor->getCommands()[1]);
		$throughCommand = $executor->getCommands()[2];
		if (! $throughCommand instanceof InsertCommand) {
			self::fail('Expected a through insert command.');
		}

		self::assertSame($through, $throughCommand->getCollection());
		self::assertSame(['user_id' => 10, 'tag_id' => 3], $throughCommand->getValues());
		self::assertFalse($this->commandContainsValueRef($throughCommand));
	}

	public function testManyToManyAddWithConcreteOwnerAndGeneratedTargetFlushesThroughCommandWithConcreteValues(): void
	{
		[$users, $tags, $through] = $this->usersWithTags();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$target = RecordState::new($tags, ['label' => 'Tag']);
		$collection = new ToManyRelationState($owner, 'tags');
		$collection->add($target);
		$executor = new RecordingCommandExecutor(results: [
			new CommandResult(1, ['id' => 3]),
			new CommandResult(1),
		]);

		(new FlushExecutor($executor))->flush($this->context(
			new RepresentationStateStore(),
			$this->records($owner, $target),
			$this->manyStates($collection)
		));

		self::assertCount(2, $executor->getCommands());
		$throughCommand = $executor->getCommands()[1];
		if (! $throughCommand instanceof InsertCommand) {
			self::fail('Expected a through insert command.');
		}

		self::assertSame($through, $throughCommand->getCollection());
		self::assertSame(['user_id' => 10, 'tag_id' => 3], $throughCommand->getValues());
		self::assertFalse($this->commandContainsValueRef($throughCommand));
	}

	public function testManyToManyAddWithGeneratedOwnerAndConcreteTargetFlushesThroughCommandWithConcreteValues(): void
	{
		[$users, $tags, $through] = $this->usersWithTags();
		$owner = RecordState::new($users, ['name' => 'Owner']);
		$target = RecordState::clean($tags->getKey(3), ['id' => 3, 'label' => 'Tag']);
		$collection = new ToManyRelationState($owner, 'tags');
		$collection->add($target);
		$executor = new RecordingCommandExecutor(results: [
			new CommandResult(1, ['id' => 10]),
			new CommandResult(1),
		]);

		(new FlushExecutor($executor))->flush($this->context(
			new RepresentationStateStore(),
			$this->records($owner, $target),
			$this->manyStates($collection)
		));

		self::assertCount(2, $executor->getCommands());
		$throughCommand = $executor->getCommands()[1];
		if (! $throughCommand instanceof InsertCommand) {
			self::fail('Expected a through insert command.');
		}

		self::assertSame($through, $throughCommand->getCollection());
		self::assertSame(['user_id' => 10, 'tag_id' => 3], $throughCommand->getValues());
		self::assertFalse($this->commandContainsValueRef($throughCommand));
	}

	public function testNullableHasManyRemoveFlushSetsChildForeignKeyToNullThroughScalarUpdate(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts(nullable: true);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Post', 'user_id' => 10]);
		$collection = ToManyRelationState::full($owner, 'posts', [$child]);
		$collection->remove($child);
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush($this->context(
			new RepresentationStateStore(),
			$this->records($owner, $child),
			$this->manyStates($collection)
		));

		self::assertNull($child->getValue('user_id'));
		self::assertFalse($collection->hasChanges());
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame($posts, $command->getCollection());
		self::assertSame(['id' => 5], $command->getIdentity());
		self::assertSame(['user_id' => null], $command->getChanges());
	}

	public function testHasOneSetFlushMutatesTargetForeignKeyThroughScalarUpdate(): void
	{
		[$users, $profiles] = $this->usersWithDefaultHasOneProfile();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'label' => 'Profile', 'user_id' => null]);
		$reference = ToOneRelationState::known($owner, 'profile');
		$reference->set($target);
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush($this->context(
			new RepresentationStateStore(),
			$this->records($owner, $target),
			new RelationStateStore(),
			$this->oneStates($reference)
		));

		self::assertSame(10, $target->getValue('user_id'));
		self::assertFalse($reference->hasChanges());
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame($profiles, $command->getCollection());
		self::assertSame(['id' => 5], $command->getIdentity());
		self::assertSame(['user_id' => 10], $command->getChanges());
	}

	public function testRelationChangesAreNotClearedIfScalarRecordFlushThrows(): void
	{
		$record = RecordState::clean($this->usersWithPosts()->getKey(10), ['id' => 10, 'name' => 'before']);
		$record->setValue('name', 'dirty');
		$records = $this->records($record);
		$collection = $this->changedToManyRelationState($record, $records);
		$executor = new CallbackCommandExecutor(static function (CommandInterface $command, array $commands): CommandResult {
			throw new LogicException('scalar failed');
		});

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('scalar failed');

		try {
			(new FlushExecutor($executor))->flush($this->context(
				new RepresentationStateStore(),
				$records,
				$this->manyStates($collection)
			));
		} finally {
			self::assertTrue($collection->hasChanges());
		}
	}

	public function testReferenceChangesAreNotClearedIfScalarRecordFlushThrows(): void
	{
		$record = RecordState::clean($this->usersWithProfile()->getKey(10), ['id' => 10, 'name' => 'before']);
		$record->setValue('name', 'dirty');
		$records = $this->records($record);
		$reference = $this->changedToOneRelationState($record, $records);
		$executor = new CallbackCommandExecutor(static function (CommandInterface $command, array $commands): CommandResult {
			throw new LogicException('scalar failed');
		});

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('scalar failed');

		try {
			(new FlushExecutor($executor))->flush($this->context(
				new RepresentationStateStore(),
				$records,
				new RelationStateStore(),
				$this->oneStates($reference)
			));
		} finally {
			self::assertTrue($reference->hasChanges());
		}
	}

	public function testRelationChangesAreNotClearedIfRelationCommandExecutionThrows(): void
	{
		RecordingRelationPersistencePlanner::$addCommand = true;
		$record = RecordState::clean($this->usersWithPosts()->getKey(10), ['id' => 10, 'name' => 'before']);
		$records = $this->records($record);
		$collection = $this->changedToManyRelationState($record, $records);
		$executor = new CallbackCommandExecutor(static function (CommandInterface $command, array $commands): CommandResult {
			throw new LogicException('relation command failed');
		});

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('relation command failed');

		try {
			(new FlushExecutor($executor))->flush($this->context(
				new RepresentationStateStore(),
				$records,
				$this->manyStates($collection)
			));
		} finally {
			self::assertTrue($collection->hasChanges());
		}
	}

	public function testReferenceChangesAreNotClearedIfRelationCommandExecutionThrows(): void
	{
		RecordingRelationPersistencePlanner::$addCommand = true;
		$record = RecordState::clean($this->usersWithProfile()->getKey(10), ['id' => 10, 'name' => 'before']);
		$records = $this->records($record);
		$reference = $this->changedToOneRelationState($record, $records);
		$executor = new CallbackCommandExecutor(static function (CommandInterface $command, array $commands): CommandResult {
			throw new LogicException('relation command failed');
		});

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('relation command failed');

		try {
			(new FlushExecutor($executor))->flush($this->context(
				new RepresentationStateStore(),
				$records,
				new RelationStateStore(),
				$this->oneStates($reference)
			));
		} finally {
			self::assertTrue($reference->hasChanges());
		}
	}

	public function testFlushExecutorDoesNotMentionDatabaseSqlOrTransactionClasses(): void
	{
		$source = file_get_contents(__DIR__ . '/../../../src/ORM/Persistence/FlushExecutor.php');

		self::assertIsString($source);
		self::assertStringNotContainsString('EntityManager', $source);
		self::assertStringNotContainsString('UnitOfWork', $source);
		self::assertStringNotContainsString('Database', $source);
		self::assertStringNotContainsString('Sql', $source);
		self::assertStringNotContainsString('SQL', $source);
	}

	/**
	 * @param array<string, array{RecordState, string}> $fields
	 */
	private function schema(array $fields): RepresentationSchema
	{
		$first = reset($fields);
		$schema = new RepresentationSchema($first[0]->getCollection());
		$records = [];
		foreach ($fields as $path => [$record, $fieldName]) {
			$sourcePath = $record === $first[0] ? [] : [$record->getStateHash()];
			$field = new RepresentationFieldSchema((string) $path, $record->getCollection(), $fieldName, sourcePath: $sourcePath);
			$schema->addField($field);
			$records[$field->getSourcePathKey()] = $record;
		}
		$this->recordsBySchemaId[spl_object_id($schema)] = $records;

		return $schema;
	}

	private function tracked(object $representation, RepresentationSchema $schema): RepresentationState
	{
		$records = $this->recordsBySchemaId[spl_object_id($schema)] ?? [];

		return RepresentationStateObjectRegistry::remember(
			$representation,
			RepresentationState::fromRecords($schema, $records)
		);
	}

	private function manyStates(ToManyRelationState ...$collections): RelationStateStore
	{
		$map = new RelationStateStore();
		foreach ($collections as $collection) {
			$map->add($collection);
		}

		return $map;
	}

	private function oneStates(ToOneRelationState ...$references): RelationStateStore
	{
		$map = new RelationStateStore();
		foreach ($references as $reference) {
			$map->add($reference);
		}

		return $map;
	}

	private function changedToManyRelationState(RecordState $owner, ?RecordStateStore $records = null): ToManyRelationState
	{
		$posts = $this->posts();
		$target = $records !== null
			? RecordState::clean($posts->getKey(900), ['id' => 900])
			: RecordState::new($posts);
		$records?->add($target);
		$collection = new ToManyRelationState($owner, 'posts');
		$collection->add($target);

		return $collection;
	}

	private function changedToOneRelationState(RecordState $owner, ?RecordStateStore $records = null): ToOneRelationState
	{
		$profiles = $this->profiles();
		$target = $records !== null
			? RecordState::clean($profiles->getKey(900), ['id' => 900])
			: RecordState::new($profiles);
		$records?->add($target);
		$reference = new ToOneRelationState($owner, 'profile');
		$reference->set($target);

		return $reference;
	}

	private function usersWithPosts(bool $withPlanner = true): CollectionInterface
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('title', 'string')->end()->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$relation = $users->hasMany('posts', 'posts')->innerKey('id')->outerKey('id');
		if ($withPlanner) {
			$relation->persistencePlanner(RecordingRelationPersistencePlanner::class);
		}
		$registry = $definitions->build();

		return $registry->getCollection('users');
	}

	private function usersWithProfile(bool $withPlanner = true): CollectionInterface
	{
		$definitions = new Definitions();
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end()->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$relation = $users->hasOne('profile', 'profiles')
			->innerKey('id')
			->outerKey('user_id');
		if ($withPlanner) {
			$relation->persistencePlanner(RecordingRelationPersistencePlanner::class);
		}
		$registry = $definitions->build();

		return $registry->getCollection('users');
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function usersWithDefaultHasManyPosts(bool $nullable = false): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable($nullable);
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');

		return [$users, $posts];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function usersWithDefaultHasOneProfile(): array
	{
		$definitions = new Definitions();
		$profiles = $definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$profiles = $registry->getCollection('profiles');
		$users = $registry->getCollection('users');

		return [$users, $profiles];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function postsWithDefaultBelongsToAuthor(): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('author_id', 'int')->end();
		$posts->belongsTo('author', 'users')->innerKey('author_id')->outerKey('id')->nullable(true);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');

		return [$posts, $users];
	}

	private function schemaFor(RecordState $record): RepresentationSchema
	{
		$schema = new RepresentationSchema($record->getCollection());
		foreach (array_keys($record->getValues()) as $field) {
			$field = (string) $field;
			$schema->addField(new RepresentationFieldSchema($field, $record->getCollection(), $field));
		}
		$this->recordsBySchemaId[spl_object_id($schema)] = ['' => $record];

		return $schema;
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function usersWithTags(): array
	{
		$definitions = new Definitions();
		$definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->end();
		$definitions->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$tags = $registry->getCollection('tags');
		$through = $registry->getCollection('user_tag');
		self::assertInstanceOf(CollectionInterface::class, $tags);
		self::assertInstanceOf(CollectionInterface::class, $through);

		return [$users, $tags, $through];
	}

	private function commandContainsValueRef(CommandInterface $command): bool
	{
		if ($command instanceof InsertCommand) {
			return $this->containsValueRef($command->getValues());
		}

		if ($command instanceof UpdateCommand) {
			return $this->containsValueRef($command->getIdentity())
				|| $this->containsValueRef($command->getChanges());
		}

		if ($command instanceof DeleteCommand) {
			return $this->containsValueRef($command->getIdentity());
		}

		return false;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function containsValueRef(array $values): bool
	{
		foreach ($values as $value) {
			if ($value instanceof ValueRef) {
				return true;
			}
		}

		return false;
	}

	public function testFlushObserverReceivesScopeLifecycleAcrossCommitAndRollback(): void
	{
		$users = (new Definitions())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->end()->build()->getCollection('users');

		$events = [];
		$observer = new class ($events) implements FlushObserverInterface {
			/** @param list<string> $events */
			public function __construct(
				private array &$events,
				public bool $failBegin = false,
			) {
			}

			public function beginFlush(?string $label = null): void
			{
				if ($this->failBegin) {
					throw new LogicException('Observer refused flush.');
				}

				$this->events[] = 'begin:' . ($label ?? '');
			}

			public function recordExecutedWrite(ExecutedWrite $write): void
			{
				$this->events[] = 'record:' . $write->command::class;
			}

			public function afterCommit(FlushResult $result, ?string $label = null): void
			{
				$this->events[] = 'afterCommit';
			}

			public function endFlush(): void
			{
				$this->events[] = 'end';
			}
		};

		$records = new RecordStateStore();
		$record = RecordState::new($users, ['id' => 1, 'name' => 'Ada']);
		$records->add($record);
		$context = $this->context(new RepresentationStateStore(), $records);
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor, observer: $observer))->flush($context, 'seed');
		self::assertSame([
			'begin:seed',
			'record:' . InsertCommand::class,
			'afterCommit',
			'end',
		], $events);
		self::assertTrue($record->isClean());

		// Failed transaction calls end() without afterCommit().
		$events = [];
		$failingExecutor = new CallbackCommandExecutor(static function (): CommandResult {
			throw new InvalidCommandException('DB error');
		});
		$records->add(RecordState::new($users, ['id' => 2, 'name' => 'Grace']));

		try {
			(new FlushExecutor($failingExecutor, observer: $observer))->flush($context, 'fail');
			self::fail('Expected DB failure.');
		} catch (InvalidCommandException) {
		}
		self::assertSame(['begin:fail', 'end'], $events);

		// Failed beginFlush() neither invokes $prepare nor calls end().
		$events = [];
		$observer->failBegin = true;

		try {
			(new FlushExecutor($executor, observer: $observer))->flush(
				$context,
				'blocked',
				static fn () => self::fail('Prepare must not run if beginFlush() throws.'),
			);
			self::fail('Expected beginFlush failure.');
		} catch (LogicException) {
		}
		self::assertSame([], $events);
	}

	public function testStagedSyncFailureLeavesLiveRecordAndRepresentationBaselineUnchanged(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$dto = $this->representation(['name' => 'Grace']);
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$state = RepresentationStateObjectRegistry::remember(
			$dto,
			RepresentationState::fromRecords($schema, ['' => $record]),
		);

		$context = $this->context(
			$this->representations($state),
			$this->records($record),
		);

		$failingExecutor = new CallbackCommandExecutor(static function (): CommandResult {
			throw new InvalidCommandException('simulated failure');
		});

		try {
			(new FlushExecutor($failingExecutor))->flush($context);
			self::fail('Expected flush failure.');
		} catch (InvalidCommandException) {
		}

		self::assertTrue($record->isClean());
		self::assertSame('Ada', $record->getValue('name'));
		self::assertSame('Ada', $state->getBaseline('name'));

		$recordingExecutor = new RecordingCommandExecutor();
		(new FlushExecutor($recordingExecutor))->flush($context);

		self::assertCount(1, $recordingExecutor->getCommands());
		self::assertTrue($record->isClean());
		self::assertSame('Grace', $record->getValue('name'));
		self::assertSame('Grace', $state->getBaseline('name'));
	}

	public function testRevertingDirtyRecordBackToOriginalViaDtoFlushesZeroCommandsAndMarksClean(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$record->setValue('name', 'Temp');
		$dto = $this->representation(['name' => 'Temp']);
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$state = RepresentationStateObjectRegistry::remember(
			$dto,
			RepresentationState::fromRecords($schema, ['' => $record]),
		);
		$dto->name = 'Ada';

		$context = $this->context(
			$this->representations($state),
			$this->records($record),
		);
		$executor = new RecordingCommandExecutor();

		$result = (new FlushExecutor($executor))->flush($context);

		self::assertSame([], $executor->getCommands());
		self::assertSame([], $result->getCommandResults());
		self::assertTrue($record->isClean());
		self::assertSame('Ada', $record->getValue('name'));
		self::assertSame('Ada', $state->getBaseline('name'));
	}

	public function testRemovedRecordWithStagedDtoEditDoesNotMutateRecordBeforeDelete(): void
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$dto = $this->representation(['name' => 'Ada']);
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$state = RepresentationStateObjectRegistry::remember(
			$dto,
			RepresentationState::fromRecords($schema, ['' => $record]),
		);
		$dto->name = 'Grace';
		$record->markRemoved();

		$context = $this->context(
			$this->representations($state),
			$this->records($record),
		);
		$executor = new RecordingCommandExecutor(results: [new CommandResult(1)]);

		(new FlushExecutor($executor))->flush($context);

		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(DeleteCommand::class, $executor->getCommands()[0]);
		self::assertNull($context->getRecords()->getByStateHash($record->getStateHash()));
		self::assertFalse($context->getRepresentations()->has($dto));
		self::assertTrue($record->isRemoved());
		self::assertSame('Ada', $record->getValue('name'));
		self::assertSame('Ada', $state->getBaseline('name'));
	}

	public function testSurvivingStagedEditAcknowledgesBaselineWhenSiblingRecordIsEvictedOnZeroRowUpdate(): void
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('user_id')
			->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');

		$edited = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$editedDto = $this->representation(['name' => 'Ada']);
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$editedState = RepresentationStateObjectRegistry::remember(
			$editedDto,
			RepresentationState::fromRecords($schema, ['' => $edited]),
		);
		$editedDto->name = 'Grace';

		$stale = RecordState::clean($users->getKey(20), ['id' => 20, 'name' => 'Linus']);
		$staleDto = $this->representation(['name' => 'Linus']);
		$staleState = RepresentationStateObjectRegistry::remember(
			$staleDto,
			RepresentationState::fromRecords($schema, ['' => $stale]),
		);

		$post = RecordState::clean($posts->getKey(900), ['id' => 900, 'title' => 'Post', 'user_id' => 20]);
		$relationState = new ToManyRelationState($stale, 'posts');
		$relationState->add($post);

		$records = $this->records($edited, $stale, $post);
		$context = $this->context(
			$this->representations($editedState, $staleState),
			$records,
			$this->manyStates($relationState),
		);

		RecordingRelationPersistencePlanner::$effectsCallback = static function (mixed $rel, RelationChange $change): iterable {
			yield RowEffect::update(
				$change->getOwner(),
				['name' => 'Ghost'],
				expectedAffectedRows: ExpectedAffectedRows::zeroOrOne(),
			);
		};

		$executor = new CallbackCommandExecutor(static function (CommandInterface $command): CommandResult {
			if ($command instanceof UpdateCommand && ($command->getIdentity()['id'] ?? null) === 10) {
				return new CommandResult(1);
			}

			return new CommandResult(0);
		});

		try {
			(new FlushExecutor($executor))->flush($context);
		} finally {
			RecordingRelationPersistencePlanner::reset();
		}

		self::assertTrue($edited->isClean());
		self::assertSame('Grace', $edited->getValue('name'));
		self::assertSame('Grace', $editedState->getBaseline('name'));
		self::assertTrue($context->getRepresentations()->has($editedDto));

		self::assertTrue($stale->isClean());
		self::assertSame('Linus', $stale->getValue('name'));
		self::assertNull($context->getRecords()->getByStateHash($stale->getStateHash()));
		self::assertFalse($context->getRepresentations()->has($staleDto));
	}

	public function testAfterCommitCallbackRunsBeforeObserverPostCommitAndEndFlushDoesNotMaskPrimaryError(): void
	{
		$users = $this->users();
		$record = RecordState::new($users, ['id' => 1, 'name' => 'Ada']);
		$context = $this->context(new RepresentationStateStore(), $this->records($record));

		$events = [];
		$observer = new class ($events) implements FlushObserverInterface {
			/** @param list<string> $events */
			public function __construct(
				private array &$events,
				public bool $failAfterCommit = false,
				public bool $failEndFlush = false,
			) {
			}

			public function beginFlush(?string $label = null): void
			{
				$this->events[] = 'begin';
			}

			public function recordExecutedWrite(ExecutedWrite $write): void
			{
				$this->events[] = 'record';
			}

			public function afterCommit(FlushResult $result, ?string $label = null): void
			{
				$this->events[] = 'observer:afterCommit';
				if ($this->failAfterCommit) {
					throw new LogicException('observer afterCommit error');
				}
			}

			public function endFlush(): void
			{
				$this->events[] = 'end';
				if ($this->failEndFlush) {
					throw new LogicException('observer endFlush error');
				}
			}
		};

		// Post-commit: $afterCommit callback runs BEFORE observer::afterCommit(), and primary observer error wins over endFlush.
		$observer->failAfterCommit = true;
		$observer->failEndFlush = true;
		$committed = false;

		try {
			(new FlushExecutor(new RecordingCommandExecutor(), observer: $observer))->flush(
				$context,
				afterCommit: static function () use (&$committed, &$events): void {
					$committed = true;
					$events[] = 'callback:afterCommit';
				},
			);
			self::fail('Expected observer afterCommit error.');
		} catch (LogicException $error) {
			self::assertSame('observer afterCommit error', $error->getMessage());
		}

		self::assertTrue($committed);
		self::assertSame(['begin', 'record', 'callback:afterCommit', 'observer:afterCommit', 'end'], $events);

		// Pre-commit error: $afterCommit does NOT run and primary error is not masked by endFlush().
		$events = [];
		$observer->failAfterCommit = false;
		$observer->failEndFlush = true;
		$committed = false;
		$record2 = RecordState::new($users, ['id' => 2, 'name' => 'Grace']);
		$context2 = $this->context(new RepresentationStateStore(), $this->records($record2));
		$failingExecutor = new CallbackCommandExecutor(static function (): CommandResult {
			throw new InvalidCommandException('primary execute failure');
		});

		try {
			(new FlushExecutor($failingExecutor, observer: $observer))->flush(
				$context2,
				afterCommit: static function () use (&$committed): void {
					$committed = true;
				},
			);
			self::fail('Expected primary execute failure.');
		} catch (InvalidCommandException $error) {
			self::assertSame('primary execute failure', $error->getMessage());
		}

		self::assertFalse($committed);
		self::assertSame(['begin', 'end'], $events);
	}
}
