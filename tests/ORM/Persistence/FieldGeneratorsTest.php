<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use Closure;
use ON\Data\Behavior\FieldGenerators;
use ON\Data\Behavior\Slug;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Behavior\DependentFieldGeneratorInterface;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class FieldGeneratorsTest extends TestCase
{
	public function testDisablingTheDefaultBehaviorLeavesDatabaseGenerationActive(): void
	{
		[$database, , $users] = $this->fixture();
		$session = DataRuntime::fromDatabase($database)->withoutBehaviors(FieldGenerators::class)->session($users->getRegistry());
		$intent = $session->create(['name' => 'Ada'], $users);

		self::assertTrue($session->flush());
		self::assertSame(1, $intent->getKey()->getValue());
		self::assertSame(['token' => 'database'], $database->fetchOne('SELECT token FROM users'));
	}

	public function testGeneratorsSeeEnrichedInputsAndResolveDependenciesPerCommand(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int')->autoIncrement(true);
		$users->field('label', 'string')->generator(TokenLabel::class);
		$users->field('token', 'string')->generator(TrackingTokenGenerator::class);
		$users->field('name', 'string');
		$registry = $definitions->build();
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, token TEXT, label TEXT)');
		$session = new Session($database, $registry);
		$session->on(CommandHook::Enrich, static function (Command $command): void {
			$command->values->set('name', strtoupper($command->values->get('name')));
		});
		foreach (['Ada', 'Grace'] as $name) {
			$session->create(['name' => $name], $registry->getCollection('users'));
		}

		self::assertTrue($session->flush());
		self::assertSame(['[new:ADA]', '[new:GRACE]'], array_column($database->fetchAll('SELECT label FROM users ORDER BY id'), 'label'));
	}

	public function testASlugCanConsumeAGeneratedValueAndSupplyAnotherGenerator(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')->use(Slug::class, ['from' => 'token']);
		$users->field('id', 'int')->autoIncrement(true);
		$users->field('name', 'string');
		$users->field('label', 'string')->generator(TokenLabel::class, 'slug');
		$users->field('token', 'string')->generator(TrackingTokenGenerator::class);
		$registry = $definitions->build();
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, token TEXT, slug TEXT UNIQUE, label TEXT)');
		$session = new Session($database, $registry);
		$session->create(['name' => 'Ada'], $registry->getCollection('users'));

		self::assertTrue($session->flush());
		self::assertSame(['slug' => 'new-ada', 'label' => '[new-ada]'], $database->fetchOne('SELECT slug, label FROM users'));
	}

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

	public function testAnUnavailableGeneratorInputStopsTheWriteAndCanBeSuppliedOnRetry(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int')->autoIncrement(true);
		$users->field('label', 'string')->generator(TokenLabel::class);
		$users->field('token', 'string');
		$registry = $definitions->build();
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, token TEXT, label TEXT)');
		$session = new Session($database, $registry);
		$session->create(['id' => 1], $registry->getCollection('users'));

		try {
			$session->flush();
			self::fail('Expected the missing token to prevent generation.');
		} catch (RuntimeException $failure) {
			self::assertStringContainsString('users.label', $failure->getMessage());
			self::assertStringContainsString('token', $failure->getMessage());
		}
		self::assertSame([], $database->fetchAll('SELECT * FROM users'));

		// The generator is waiting when a later hook supplies its fallback in the final round.
		$fallback = static function (Command $command, Enrichment $scope) use (&$fallback): ?Closure {
			if (! $scope->isStalled()) {
				return $fallback;
			}
			$command->values->set('token', 'manual');

			return null;
		};
		$session->on(CommandHook::Enrich, $fallback);
		self::assertTrue($session->flush());
		self::assertSame(['label' => '[manual]'], $database->fetchOne('SELECT label FROM users'));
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
		$database->sql("CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, token TEXT NOT NULL DEFAULT 'database')");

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

final class TokenLabel implements DependentFieldGeneratorInterface
{
	public function __construct(private readonly string $source = 'token')
	{
	}

	public function dependencies(): array
	{
		return [$this->source];
	}

	public function generate(GenerationContext $context): string
	{
		return '[' . $context->values[$this->source] . ']';
	}
}
