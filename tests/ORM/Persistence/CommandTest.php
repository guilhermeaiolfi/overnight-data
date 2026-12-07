<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordSnapshot;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class CommandTest extends TestCase
{
	use OrmFixture;

	public function testCommandInterfaceOnlyExposesCollection(): void
	{
		self::assertSame(['getCollection'], get_class_methods(CommandInterface::class));
	}

	public function testInsertCommandStoresCollectionAndValues(): void
	{
		$users = $this->users();
		$command = new InsertCommand($users, ['id' => 10, 'name' => 'Ada']);

		self::assertSame($users, $command->getCollection());
		self::assertSame(['id' => 10, 'name' => 'Ada'], $command->getValues());
	}

	public function testUpdateCommandStoresCollectionIdentityAndChanges(): void
	{
		$users = $this->users();
		$command = new UpdateCommand($users, ['tenant_id' => 5, 'id' => 10], ['name' => 'Ada']);

		self::assertSame($users, $command->getCollection());
		self::assertSame(['tenant_id' => 5, 'id' => 10], $command->getIdentity());
		self::assertSame(['name' => 'Ada'], $command->getChanges());
	}

	public function testUpdateCommandRejectsEmptyIdentity(): void
	{
		$this->expectException(InvalidCommandException::class);

		new UpdateCommand($this->users(), [], ['name' => 'Ada']);
	}

	public function testUpdateCommandRejectsEmptyChanges(): void
	{
		$this->expectException(InvalidCommandException::class);

		new UpdateCommand($this->users(), ['id' => 10], []);
	}

	public function testUpdateCommandRejectsChangesThatIncludeIdentityFields(): void
	{
		$this->expectException(InvalidCommandException::class);

		new UpdateCommand($this->users(), ['tenant_id' => 5, 'id' => 10], ['id' => 11, 'name' => 'Ada']);
	}

	public function testUpdateCommandAllowsUpdatingNonPrimaryKeyLookupIdentityFields(): void
	{
		$users = $this->users();
		$command = new UpdateCommand($users, ['email' => 'old@example.test'], ['email' => 'new@example.test']);

		self::assertSame(['email' => 'old@example.test'], $command->getIdentity());
		self::assertSame(['email' => 'new@example.test'], $command->getChanges());
	}

	public function testDeleteCommandStoresCollectionAndIdentity(): void
	{
		$users = $this->users();
		$command = new DeleteCommand($users, ['tenant_id' => 5, 'id' => 10]);

		self::assertSame($users, $command->getCollection());
		self::assertSame(['tenant_id' => 5, 'id' => 10], $command->getIdentity());
	}

	public function testDeleteCommandRejectsEmptyIdentity(): void
	{
		$this->expectException(InvalidCommandException::class);

		new DeleteCommand($this->users(), []);
	}

	public function testInsertCommandRejectsValueRefInValues(): void
	{
		$unresolved = RecordSnapshot::new($this->users())->getValueRef('id');

		try {
			new InsertCommand($this->users(), ['id' => $unresolved]);
			self::fail('Expected InvalidCommandException for unresolved ValueRef in InsertCommand.');
		} catch (InvalidCommandException $exception) {
			self::assertStringContainsString('Insert command', $exception->getMessage());
			self::assertStringContainsString("values field 'id'", $exception->getMessage());
		}

		$resolved = RecordSnapshot::new($this->users(), ['id' => 10])->getValueRef('id');
		$this->expectException(InvalidCommandException::class);

		new InsertCommand($this->users(), ['id' => $resolved]);
	}

	public function testUpdateCommandRejectsValueRefInIdentityAndChanges(): void
	{
		$record = RecordSnapshot::new($this->users(), ['id' => 10, 'name' => 'Ada']);

		try {
			new UpdateCommand($this->users(), ['id' => $record->getValueRef('id')], ['name' => 'Ada']);
			self::fail('Expected InvalidCommandException for ValueRef in UpdateCommand identity.');
		} catch (InvalidCommandException $exception) {
			self::assertStringContainsString('Update command', $exception->getMessage());
			self::assertStringContainsString("identity field 'id'", $exception->getMessage());
		}

		$this->expectException(InvalidCommandException::class);
		$this->expectExceptionMessage("changes field 'name'");

		new UpdateCommand($this->users(), ['id' => 10], ['name' => RecordSnapshot::new($this->users())->getValueRef('name')]);
	}

	public function testDeleteCommandRejectsValueRefInIdentity(): void
	{
		$unresolved = RecordSnapshot::new($this->users())->getValueRef('id');

		try {
			new DeleteCommand($this->users(), ['id' => $unresolved]);
			self::fail('Expected InvalidCommandException for unresolved ValueRef in DeleteCommand.');
		} catch (InvalidCommandException $exception) {
			self::assertStringContainsString('Delete command', $exception->getMessage());
			self::assertStringContainsString("identity field 'id'", $exception->getMessage());
		}

		$resolved = RecordSnapshot::new($this->users(), ['id' => 10])->getValueRef('id');
		$this->expectException(InvalidCommandException::class);

		new DeleteCommand($this->users(), ['id' => $resolved]);
	}

	public function testCommandResultStoresAffectedRowsAndGeneratedValues(): void
	{
		$result = new CommandResult(1, ['id' => 10]);

		self::assertSame(1, $result->getAffectedRows());
		self::assertSame(['id' => 10], $result->getGeneratedValues());
	}

	public function testCommandResultRejectsNegativeAffectedRows(): void
	{
		$this->expectException(InvalidCommandException::class);

		new CommandResult(-1);
	}

	public function testRecordingCommandExecutorRecordsCommandOrder(): void
	{
		$users = $this->users();
		$first = new InsertCommand($users, ['id' => 10]);
		$second = new DeleteCommand($users, ['id' => 10]);
		$result = new CommandResult(2, ['version' => 3]);
		$executor = new RecordingCommandExecutor($result);

		self::assertSame($result, $executor->execute($first));
		self::assertSame($result, $executor->execute($second));
		self::assertSame([$first, $second], $executor->getCommands());

		$executor->clear();

		self::assertSame([], $executor->getCommands());
	}
}
