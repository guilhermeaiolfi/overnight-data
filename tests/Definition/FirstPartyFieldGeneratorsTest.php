<?php

declare(strict_types=1);

namespace Tests\ON\Data\Definition;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\FieldGeneratorFactory;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\NowGenerator;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Persistence\FlushExecutor;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\SessionContext;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class FirstPartyFieldGeneratorsTest extends TestCase
{
	public function testUuidGeneratorReturnsRfc4122Version4String(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->field('id', 'string');
		$users = $definitions->build()->getCollection('users');
		self::assertNotNull($users);
		$field = $users->getField('id');
		self::assertNotNull($field);
		$generator = new UuidGenerator();

		$value = $generator->generate(new GenerationContext(
			$users,
			$field,
			[],
			When::INSERT,
		));

		self::assertIsString($value);
		self::assertMatchesRegularExpression(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			$value,
		);
	}

	public function testUuidGeneratorProducesDistinctValues(): void
	{
		$generator = new UuidGenerator();
		$definitions = new Definitions();
		$definitions->collection('users')->field('id', 'string');
		$users = $definitions->build()->getCollection('users');
		self::assertNotNull($users);
		$field = $users->getField('id');
		self::assertNotNull($field);
		$context = new GenerationContext(
			$users,
			$field,
			[],
			When::INSERT,
		);

		self::assertNotSame($generator->generate($context), $generator->generate($context));
	}

	public function testNowGeneratorReturnsDateTimeImmutable(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->field('createdAt', 'datetime');
		$users = $definitions->build()->getCollection('users');
		self::assertNotNull($users);
		$field = $users->getField('createdAt');
		self::assertNotNull($field);
		$before = new DateTimeImmutable('now');

		$value = (new NowGenerator())->generate(new GenerationContext(
			$users,
			$field,
			[],
			When::INSERT,
		));

		$after = new DateTimeImmutable('now');

		self::assertInstanceOf(DateTimeImmutable::class, $value);
		self::assertGreaterThanOrEqual($before->getTimestamp(), $value->getTimestamp());
		self::assertLessThanOrEqual($after->getTimestamp(), $value->getTimestamp());
	}

	public function testNowGeneratorHonorsTimezoneArg(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->field('createdAt', 'datetime');
		$users = $definitions->build()->getCollection('users');
		self::assertNotNull($users);
		$field = $users->getField('createdAt');
		self::assertNotNull($field);

		$value = (new NowGenerator('UTC'))->generate(new GenerationContext(
			$users,
			$field,
			[],
			When::INSERT,
		));

		self::assertInstanceOf(DateTimeImmutable::class, $value);
		self::assertSame('UTC', $value->getTimezone()->getName());
	}

	public function testNowGeneratorRejectsInvalidTimezone(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('timezone');

		new NowGenerator('Not/AZone');
	}

	public function testFactoryCreatesFirstPartyGenerators(): void
	{
		$factory = new FieldGeneratorFactory();

		self::assertInstanceOf(UuidGenerator::class, $factory->create(UuidGenerator::class));
		self::assertInstanceOf(NowGenerator::class, $factory->create(NowGenerator::class, 'UTC'));

		$fromInstance = $factory->create(NowGenerator::class, (new NowGenerator(new DateTimeZone('UTC')))->getDefinitionArg());
		self::assertInstanceOf(NowGenerator::class, $fromInstance);
	}

	public function testInsertFlushAppliesUuidAndNowGenerators(): void
	{
		$definitions = new Definitions();
		$definitions
			->collection('users')
			->primaryKey('id')
			->field('id', 'string')->generator(UuidGenerator::class, null, When::INSERT)->end()
			->field('createdAt', 'datetime')->generator(NowGenerator::class, 'UTC', When::INSERT)->end()
			->field('name', 'string')->end();

		$users = $definitions->build()->getCollection('users');
		self::assertNotNull($users);

		$records = new RecordStateStore();
		$record = RecordState::new($users, ['name' => 'Ada']);
		$records->add($record);
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush(new SessionContext($records));

		$command = $executor->getCommands()[0] ?? null;
		self::assertInstanceOf(InsertCommand::class, $command);
		self::assertMatchesRegularExpression(
			'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
			$command->getValues()['id'],
		);
		self::assertInstanceOf(DateTimeImmutable::class, $command->getValues()['createdAt']);
		self::assertSame('UTC', $command->getValues()['createdAt']->getTimezone()->getName());
	}

	public function testUpdateFlushAppliesNowGenerator(): void
	{
		$definitions = new Definitions();
		$definitions
			->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->field('updatedAt', 'datetime')
				->generator(NowGenerator::class, null, When::UPDATE)
				->end();

		$users = $definitions->build()->getCollection('users');
		self::assertNotNull($users);

		$records = new RecordStateStore();
		$record = RecordState::clean($users->getKey(1), [
			'id' => 1,
			'name' => 'Ada',
			'updatedAt' => new DateTimeImmutable('2020-01-01 00:00:00'),
		]);
		$record->setValues(['name' => 'Grace']);
		$records->add($record);
		$executor = new RecordingCommandExecutor();

		(new FlushExecutor($executor))->flush(new SessionContext($records));

		$command = $executor->getCommands()[0] ?? null;
		self::assertInstanceOf(UpdateCommand::class, $command);
		self::assertInstanceOf(DateTimeImmutable::class, $command->getChanges()['updatedAt']);
		self::assertNotSame('2020-01-01 00:00:00', $command->getChanges()['updatedAt']->format('Y-m-d H:i:s'));
	}

	public function testDefinitionFlattensNowGeneratorInstance(): void
	{
		$field = (new Definitions())
			->collection('users')
			->field('updatedAt', 'datetime')
			->generator(new NowGenerator('UTC'), null, When::INSERT | When::UPDATE);

		self::assertSame([
			'class' => NowGenerator::class,
			'arg' => 'UTC',
			'when' => When::INSERT | When::UPDATE,
		], $field->getGenerator());
	}
}
