<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class FieldGeneratorsTest extends TestCase
{
	public function testInsertGeneratesMissingValuesAndPreservesExplicitValues(): void
	{
		[$database, $session, $users] = $this->fixture();
		$missing = $session->create(['id' => null, 'name' => 'Ada'], $users);
		$explicit = $session->create(['name' => 'Grace', 'token' => 'keep'], $users);

		self::assertTrue($session->flush());
		self::assertSame(1, $missing->getKey()->getValue());
		self::assertSame(2, $explicit->getKey()->getValue());
		self::assertSame(
			[['id' => 1, 'token' => 'new:Ada'], ['id' => 2, 'token' => 'keep']],
			$database->fetchAll('SELECT id, token FROM users ORDER BY id'),
		);
	}

	public function testUpdateGeneratorUsesOriginalAndWorkingValuesAndPublishesOnlyAfterCommit(): void
	{
		[$database, $session, $users] = $this->fixture();
		$database->sql("INSERT INTO users VALUES (1, 'Ada', 'old')");
		$dto = $session->query($users)->to(stdClass::class)->writable($session)->fetchOne(1);
		$dto->name = 'Grace';
		$veto = new RuntimeException('veto');
		$attempts = 0;
		$session->on(ReportHook::BeforeCommit, static function () use ($database, $dto, $veto, &$attempts): void {
			self::assertSame(['token' => 'Ada->Grace(was:old)'], $database->fetchOne('SELECT token FROM users'));
			self::assertSame('old', $dto->token);
			if (++$attempts === 1) {
				throw $veto;
			}
		});

		try {
			$session->flush();
			self::fail('Expected the first attempt to roll back.');
		} catch (RuntimeException $failure) {
			self::assertSame($veto, $failure);
		}

		self::assertSame(['name' => 'Ada', 'token' => 'old'], $database->fetchOne('SELECT name, token FROM users'));
		self::assertSame('Grace', $dto->name);
		self::assertSame('old', $dto->token);
		self::assertTrue($session->flush());
		self::assertSame('Ada->Grace(was:old)', $dto->token);
		self::assertTrue($session->flush());
		self::assertSame(2, $attempts);
	}

	private function fixture(): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int')->autoIncrement(true);
		$users->field('name', 'string');
		$users->field('token', 'string')->generator(TrackingTokenGenerator::class, null, When::INSERT | When::UPDATE);
		$registry = $definitions->build();
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, token TEXT NOT NULL)');

		return [$database, new Session($database, $registry), $registry->getCollection('users')];
	}
}

final class TrackingTokenGenerator implements PhpFieldGeneratorInterface
{
	public function generate(GenerationContext $context): mixed
	{
		if ($context->when === When::INSERT) {
			return 'new:' . $context->values['name'];
		}

		return sprintf('%s->%s(was:%s)', $context->originalValues['name'], $context->values['name'], $context->originalValues['token']);
	}
}
