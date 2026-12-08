<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Persistence\FieldGeneratorApplier;
use ON\Data\ORM\Persistence\FlushExecutor;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\SessionContext;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class FieldGeneratorApplierTest extends TestCase
{
	public function testInsertFlushAppliesPhpGeneratorWhenValueMissing(): void
	{
		$users = (new Registry())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('token', 'string')
				->generator(FixedTokenGenerator::class, 'x', When::INSERT)
				->end();

		$record = RecordState::new($users, ['id' => 1]);
		$records = new RecordStateStore();
		$records->add($record);
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush(new SessionContext($records));

		$command = $executor->getCommands()[0] ?? null;
		self::assertInstanceOf(InsertCommand::class, $command);
		self::assertSame('x-ok', $command->getValues()['token']);
		self::assertSame('x-ok', $record->getValue('token'));
	}

	public function testInsertPlanningSkipsPhpGeneratorWhenValuePresent(): void
	{
		$users = (new Registry())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('token', 'string')
				->generator(FixedTokenGenerator::class, null, When::INSERT)
				->end();

		$generated = (new FieldGeneratorApplier())->generate($users, ['id' => 1, 'token' => 'keep'], When::INSERT);

		self::assertSame([], $generated);
	}

	public function testUpdateGenerationReceivesFullWorkingAndOriginalValues(): void
	{
		$users = (new Registry())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->field('token', 'string')
				->generator(OriginalAwareTokenGenerator::class, null, When::UPDATE)
				->end();

		$generated = (new FieldGeneratorApplier())->generate(
			$users,
			['name' => 'Grace'],
			When::UPDATE,
			existingValues: ['id' => 1, 'name' => 'Ada', 'token' => 'old'],
			originalValues: ['id' => 1, 'name' => 'Ada', 'token' => 'old'],
		);

		self::assertSame(['token' => 'Ada->Grace(was:old)'], $generated);
	}

	public function testUpdateFlushAppliesPhpGeneratorForWhenUpdate(): void
	{
		$users = (new Registry())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->field('token', 'string')
				->generator(FixedTokenGenerator::class, 'u', When::UPDATE)
				->end();

		$record = RecordState::clean($users->getKey(1), [
			'id' => 1,
			'name' => 'Ada',
			'token' => 'old',
		]);
		$record->setValues(['name' => 'Grace']);
		$records = new RecordStateStore();
		$records->add($record);
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush(new SessionContext($records));

		$command = $executor->getCommands()[0] ?? null;
		self::assertInstanceOf(UpdateCommand::class, $command);
		self::assertSame('u-ok', $command->getChanges()['token']);
		self::assertSame('u-ok', $record->getValue('token'));
	}

	public function testInsertOmitsNullDatabaseGeneratedPrimaryKey(): void
	{
		$users = (new Registry())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();

		$record = RecordState::new($users, ['id' => null, 'name' => 'Ada']);
		$records = new RecordStateStore();
		$records->add($record);
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush(new SessionContext($records));

		$command = $executor->getCommands()[0] ?? null;
		self::assertInstanceOf(InsertCommand::class, $command);
		self::assertArrayNotHasKey('id', $command->getValues());
		self::assertSame('Ada', $command->getValues()['name']);
	}
}

final class FixedTokenGenerator implements PhpFieldGeneratorInterface
{
	public function __construct(
		private readonly ?string $prefix = null,
	) {
	}

	public function generate(GenerationContext $context): mixed
	{
		return ($this->prefix ?? 'tok') . '-ok';
	}
}

final class OriginalAwareTokenGenerator implements PhpFieldGeneratorInterface
{
	public function generate(GenerationContext $context): mixed
	{
		return sprintf(
			'%s->%s(was:%s)',
			(string) ($context->originalValues['name'] ?? ''),
			(string) ($context->values['name'] ?? ''),
			(string) ($context->originalValues['token'] ?? ''),
		);
	}
}
