<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Persistence\FieldGeneratorApplier;
use ON\Data\ORM\Persistence\FlushExecutor;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\SessionContext;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class FieldGeneratorApplierTest extends TestCase
{
	public function testInsertFlushAppliesPhpGeneratorWhenValueMissing(): void
	{
		$users = (new Definitions())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('token', 'string')
				->generator(FixedTokenGenerator::class, 'x', When::INSERT)
				->end()
			->end()->build()->getCollection('users');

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
		$users = (new Definitions())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('token', 'string')
				->generator(FixedTokenGenerator::class, null, When::INSERT)
				->end()
			->end()->build()->getCollection('users');

		$generated = (new FieldGeneratorApplier())->generate($users, ['id' => 1, 'token' => 'keep'], When::INSERT);

		self::assertSame([], $generated);
	}

	public function testUpdateGenerationReceivesFullWorkingAndOriginalValues(): void
	{
		$users = (new Definitions())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->field('token', 'string')
				->generator(OriginalAwareTokenGenerator::class, null, When::UPDATE)
				->end()
			->end()->build()->getCollection('users');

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
		$users = (new Definitions())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->field('token', 'string')
				->generator(FixedTokenGenerator::class, 'u', When::UPDATE)
				->end()
			->end()->build()->getCollection('users');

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
		$users = (new Definitions())
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->end()->build()->getCollection('users');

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

	public function testPendingFieldNamesCoversAutoIncrementDatabaseAndPhpGenerators(): void
	{
		$items = (new Definitions())
			->collection('items')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('uuid', 'string')->generator(FixedTokenGenerator::class, 'u', When::INSERT)->end()
			->field('db_created', 'string')->generator(DatabaseGenerator::class, null, When::INSERT)->end()
			->field('db_updated', 'string')->generator(DatabaseGenerator::class, null, When::UPDATE)->end()
			->field('php_updated', 'string')->generator(FixedTokenGenerator::class, 'up', When::UPDATE)->end()
			->field('title', 'string')->end()
			->end()->build()->getCollection('items');

		$applier = new FieldGeneratorApplier();

		// Missing/null fields on INSERT are pending.
		self::assertSame(
			['id', 'uuid', 'db_created'],
			$applier->pendingFieldNames($items, ['id' => null, 'title' => 'Hello'], When::INSERT),
		);

		// Explicitly supplied non-null fields on INSERT are not pending.
		self::assertSame(
			['db_created'],
			$applier->pendingFieldNames($items, ['id' => 42, 'uuid' => 'explicit', 'title' => 'Hello'], When::INSERT),
		);

		// On UPDATE, When::UPDATE generators (both DB and PHP) are pending even if present in payload.
		self::assertSame(
			['db_updated', 'php_updated'],
			$applier->pendingFieldNames($items, ['title' => 'Changed', 'db_updated' => 'old', 'php_updated' => 'old'], When::UPDATE),
		);

		// Inspecting pending fields must not instantiate PHP generators.
		$noInstantiate = (new Definitions())
			->collection('lazy')
			->primaryKey('id')
			->field('id', 'string')->generator(ThrowingCtorGenerator::class, null, When::INSERT)->end()
			->end()->build()->getCollection('lazy');
		self::assertSame(['id'], $applier->pendingFieldNames($noInstantiate, [], When::INSERT));
	}
}

final class ThrowingCtorGenerator implements PhpFieldGeneratorInterface
{
	public function __construct()
	{
		throw new RuntimeException('Generator should not be instantiated during pendingFieldNames().');
	}

	public function generate(GenerationContext $context): mixed
	{
		return 'never';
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
