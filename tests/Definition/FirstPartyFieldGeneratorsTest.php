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
use ON\Data\ORM\Persistence\Session;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;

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

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testInsertFlushPersistsGeneratedUuidAndCreationTime(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'string')->generator(UuidGenerator::class, null, When::INSERT);
		$users->field('createdAt', 'datetime')->column('created_at')->generator(NowGenerator::class, 'UTC', When::INSERT);
		$users->field('name', 'string');

		$registry = $definitions->build();
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id TEXT PRIMARY KEY, created_at TEXT NOT NULL, name TEXT NOT NULL)');
		$session = new Session($database, $registry);
		$before = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		$intent = $session->create(['name' => 'Ada'], $registry->getCollection('users'));

		self::assertTrue($session->flush());

		$after = new DateTimeImmutable('now', new DateTimeZone('UTC'));
		$row = $database->fetchOne('SELECT id, created_at, name FROM users');
		self::assertSame($intent->getKey()->getValue(), $row['id']);
		self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $row['id']);
		self::assertGreaterThanOrEqual($before->format('Y-m-d H:i:s'), $row['created_at']);
		self::assertLessThanOrEqual($after->format('Y-m-d H:i:s'), $row['created_at']);
		self::assertSame('Ada', $row['name']);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testUpdateFlushRefreshesTimestampOnTheWritableProjection(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('updatedAt', 'datetime')->column('updated_at')->generator(NowGenerator::class, 'UTC', When::UPDATE);

		$registry = $definitions->build();
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, updated_at TEXT NOT NULL)');
		$database->sql("INSERT INTO users VALUES (1, 'Ada', '2020-01-01 00:00:00')");
		$session = new Session($database, $registry);
		$dto = $session->query($registry->getCollection('users'))->to(stdClass::class)->writable($session)->fetchOne(1);
		$dto->name = 'Grace';

		self::assertTrue($session->flush());

		$row = $database->fetchOne('SELECT name, updated_at FROM users WHERE id = 1');
		self::assertSame('Grace', $row['name']);
		self::assertNotSame('2020-01-01 00:00:00', $row['updated_at']);
		self::assertInstanceOf(DateTimeImmutable::class, $dto->updatedAt);
		self::assertSame($row['updated_at'], $dto->updatedAt->format('Y-m-d H:i:s'));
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
