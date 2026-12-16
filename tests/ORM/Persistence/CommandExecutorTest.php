<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use DateTimeImmutable;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Persistence\CommandExecutor;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\TransactionalCommandExecutorInterface;
use ON\Data\ORM\Persistence\UpdateCommand;
use PHPUnit\Framework\TestCase;

final class CommandExecutorTest extends TestCase
{
	public function testExecuteProjectsPhpValuesToStorageWithoutMutatingOriginalCommand(): void
	{
		$articles = (new Definitions())
			->collection('articles')
			->table('articles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('publishedAt', 'datetime')->end()
			->field('meta', 'json')->end()
			->end()->build()->getCollection('articles');

		$publishedAt = new DateTimeImmutable('2026-06-18 13:45:12');
		$meta = ['tags' => ['php']];
		$command = new InsertCommand($articles, [
			'id' => 1,
			'publishedAt' => $publishedAt,
			'meta' => $meta,
		]);

		$inner = new class () implements TransactionalCommandExecutorInterface {
			public ?CommandInterface $lastCommand = null;

			public function execute(CommandInterface $command): CommandResult
			{
				$this->lastCommand = $command;

				return new CommandResult(1);
			}

			public function isInTransaction(): ?bool
			{
				return false;
			}

			public function transaction(callable $callback): mixed
			{
				return $callback();
			}
		};

		$executor = new CommandExecutor($inner);
		$executor->execute($command);

		self::assertSame($publishedAt, $command->getValues()['publishedAt']);
		self::assertSame($meta, $command->getValues()['meta']);

		self::assertInstanceOf(InsertCommand::class, $inner->lastCommand);
		self::assertNotSame($command, $inner->lastCommand);
		self::assertSame('2026-06-18 13:45:12', $inner->lastCommand->getValues()['publishedAt']);
		self::assertSame('{"tags":["php"]}', $inner->lastCommand->getValues()['meta']);
	}

	public function testTransactionDelegatesToTransactionalInnerExecutor(): void
	{
		$inner = new class () implements TransactionalCommandExecutorInterface {
			public bool $transactionCalled = false;

			public function execute(CommandInterface $command): CommandResult
			{
				return new CommandResult(0);
			}

			public function isInTransaction(): ?bool
			{
				return null;
			}

			public function transaction(callable $callback): mixed
			{
				$this->transactionCalled = true;

				return $callback();
			}
		};

		$executor = new CommandExecutor($inner);
		$result = $executor->transaction(static fn (): string => 'ok');

		self::assertTrue($inner->transactionCalled);
		self::assertSame('ok', $result);
	}

	public function testUpdateConvertsIdentityAndChanges(): void
	{
		$articles = (new Definitions())
			->collection('articles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('publishedAt', 'datetime')->end()
			->end()->build()->getCollection('articles');

		$command = new UpdateCommand(
			$articles,
			['id' => 1],
			['publishedAt' => new DateTimeImmutable('2026-07-15 09:30:00')],
		);

		$inner = new class () implements TransactionalCommandExecutorInterface {
			public ?CommandInterface $lastCommand = null;

			public function execute(CommandInterface $command): CommandResult
			{
				$this->lastCommand = $command;

				return new CommandResult(1);
			}

			public function isInTransaction(): ?bool
			{
				return false;
			}

			public function transaction(callable $callback): mixed
			{
				return $callback();
			}
		};

		(new CommandExecutor($inner))->execute($command);

		self::assertInstanceOf(UpdateCommand::class, $inner->lastCommand);
		self::assertSame(['id' => 1], $inner->lastCommand->getIdentity());
		self::assertSame(
			['publishedAt' => '2026-07-15 09:30:00'],
			$inner->lastCommand->getChanges(),
		);
	}

	public function testExecuteConvertsGeneratedStorageValuesBackToPhp(): void
	{
		$articles = (new Definitions())
			->collection('articles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('createdAt', 'datetime')->end()
			->end()->build()->getCollection('articles');

		$command = new InsertCommand($articles, [
			'id' => 1,
		]);

		$inner = new class () implements TransactionalCommandExecutorInterface {
			public function execute(CommandInterface $command): CommandResult
			{
				return new CommandResult(1, [
					'createdAt' => '2026-08-17 12:30:00',
				]);
			}

			public function isInTransaction(): ?bool
			{
				return false;
			}

			public function transaction(callable $callback): mixed
			{
				return $callback();
			}
		};

		$result = (new CommandExecutor($inner))->execute($command);

		self::assertInstanceOf(DateTimeImmutable::class, $result->getGeneratedValues()['createdAt']);
		self::assertSame(
			'2026-08-17 12:30:00',
			$result->getGeneratedValues()['createdAt']->format('Y-m-d H:i:s'),
		);
	}
}
