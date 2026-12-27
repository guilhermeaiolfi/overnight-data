<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM;

use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapper\MapperInterface;
use ON\Data\Mapper\Mapping;
use ON\Data\Mapper\MappingBranch;
use ON\Data\Mapper\MappingOptions;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use ON\Data\ORM\Write\ChangeOperation;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class SessionTest extends TestCase
{
	public function testExplicitGatewayReadsCustomMappedValuesForCreateUpdateSyncFlushAndIdentify(): void
	{
		$default = Mapping::getDefaultGateway();
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(SessionUserMapper::class);
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$harness->exec("INSERT INTO users VALUES (22, 'Original'), (33, 'Identified')");
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('name', 'string');
		$registry = $definitions->build();
		$session = new Session($harness->sql, $registry, gateway: $gateway);
		$users = $registry->getCollection('users');
		$schema = $session->defaultSchemaFor($users);

		$created = new SessionMappedUser(11, 'Created');
		$session->create($created, $schema);
		self::assertTrue($session->flush());
		self::assertSame(['id' => 11, 'name' => 'Created'], $harness->fetchRow('SELECT * FROM users WHERE id = 11'));

		$created->rename('Changed after create');
		$session->update(new SessionMappedUser(22, 'Patched'), $schema);
		$identity = $session->identify($users, 33);
		$identified = new SessionMappedUser(33, 'Identified');
		$session->adopt($identified, $schema, $identity->key());
		self::assertSame(['name' => 'Identified'], $harness->fetchRow('SELECT name FROM users WHERE id = 33'));
		$identified->rename('Flushed');

		self::assertTrue($session->flush());
		self::assertSame(['name' => 'Changed after create'], $harness->fetchRow('SELECT name FROM users WHERE id = 11'));
		self::assertSame(['name' => 'Patched'], $harness->fetchRow('SELECT name FROM users WHERE id = 22'));
		self::assertSame(['name' => 'Flushed'], $harness->fetchRow('SELECT name FROM users WHERE id = 33'));
		self::assertSame('Flushed', $identity->internalRecord()->get('name'));
		self::assertSame($default, Mapping::getDefaultGateway());
		self::assertFalse($default->getMapperManager()->has(SessionUserMapper::class));
	}

	public function testCustomMapperExposesPrivateRelationsForCreateSyncAndFlush(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(SessionUserMapper::class);
		$harness = SqliteMemoryHarness::create();
		$harness->exec('PRAGMA foreign_keys = ON');
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
		$harness->exec('CREATE TABLE profiles (id INTEGER PRIMARY KEY, name TEXT NOT NULL, user_id INTEGER UNIQUE NOT NULL REFERENCES users(id))');
		$harness->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, name TEXT NOT NULL, user_id INTEGER NOT NULL REFERENCES users(id))');
		$definitions = new Definitions();
		foreach (['profiles', 'posts'] as $child) {
			$definitions->collection($child)->primaryKey('id')
				->field('id', 'int')->end()->field('name', 'string')->end()->field('user_id', 'int');
		}
		$users = $definitions->collection('users')->primaryKey('id')
			->field('id', 'int')->end()->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$session = new Session($harness->sql, $registry, gateway: $gateway);

		$profile = new SessionMappedUser(21, 'Profile');
		$post = new SessionMappedUser(null, 'Post');
		$user = new SessionMappedUser(11, 'Owner', $profile, [$post]);
		$session->create($profile, $session->defaultSchemaFor($registry->getCollection('profiles')));
		$session->create($user, $session->defaultSchemaFor($registry->getCollection('users')));
		$post->rename('Post at flush');

		self::assertTrue($session->flush());
		self::assertTrue($session->lastReconciliation()->hasIssueFor($post, 'id', ReconciliationIssueKind::UnwritableProperty));
		self::assertNull($post->getId());
		self::assertSame(['id' => 11, 'name' => 'Owner'], $harness->fetchRow('SELECT * FROM users'));
		self::assertSame(['id' => 21, 'name' => 'Profile', 'user_id' => 11], $harness->fetchRow('SELECT * FROM profiles'));
		self::assertSame(['name' => 'Post at flush', 'user_id' => 11], $harness->fetchRow('SELECT name, user_id FROM posts'));

		$profile->rename('Edited profile');
		$post->rename('Edited post');
		$user->addPost(new SessionMappedUser(null, 'Added after create'));
		self::assertTrue($session->flush());
		self::assertSame(['name' => 'Edited profile'], $harness->fetchRow('SELECT name FROM profiles'));
		self::assertSame(['name' => 'Edited post'], $harness->fetchRow('SELECT name FROM posts WHERE id = 1'));
		self::assertSame(['name' => 'Added after create', 'user_id' => 11], $harness->fetchRow('SELECT name, user_id FROM posts WHERE id = 2'));

		$user->addPost(new SessionMappedUser(31, 'Ambiguous post'));
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage("Ambiguous identity on 'posts'");
		$session->flush();
	}

	public function testIdentificationReusesTheCanonicalCompositeRecordWithoutWriting(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (tenant INTEGER, id INTEGER, name TEXT, PRIMARY KEY (tenant, id))');
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('tenant', 'id')
			->field('tenant', 'int')->end()->field('id', 'int')->end()->field('name', 'string');
		$registry = $definitions->build();
		$session = $harness->database->session($registry);
		$users = $registry->getCollection('users');
		$first = $session->identify($users, ['tenant' => 7, 'id' => 10]);
		$second = $session->identify($users, ['id' => 10, 'tenant' => 7]);
		self::assertSame(['tenant' => 7, 'id' => 10], $first->key()->getValues());
		self::assertSame($first->internalRecord(), $second->internalRecord());
		$session->on(CommandHook::BeforeExecute, static function (): void {
			self::fail('Identifying a row must not write it.');
		});
		self::assertTrue($session->flush());
		self::assertNull($harness->fetchRow('SELECT * FROM users'));
	}

	public function testFlushDeletesOnlyOnceAndKeepsOtherTrackedRepresentationsWritable(): void
	{
		$harness = SqliteMemoryHarness::create();
		$harness->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$harness->exec("INSERT INTO users VALUES (1, 'Alice'), (2, 'Bob')");
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')->field('id', 'int')->end()->field('name', 'string');
		$registry = $definitions->build();
		$session = $harness->database->session($registry);
		$users = $registry->getCollection('users');
		$survivor = $session->query($users)->to(stdClass::class)->writable($session)->fetchOne(2);
		self::assertInstanceOf(stdClass::class, $survivor);
		$operations = [];
		$session->on(CommandHook::BeforeExecute, static function (Command $command) use (&$operations): void {
			$operations[] = $command->kind;
		});
		$session->delete($session->identify($users, 1));
		self::assertSame(['name' => 'Alice'], $harness->fetchRow('SELECT name FROM users WHERE id = 1'));
		self::assertTrue($session->flush());
		self::assertNull($harness->fetchRow('SELECT name FROM users WHERE id = 1'));

		$survivor->name = 'Robert';
		self::assertTrue($session->flush());
		self::assertTrue($session->flush());
		self::assertSame([ChangeOperation::Delete, ChangeOperation::Update], $operations);
		self::assertSame(['name' => 'Robert'], $harness->fetchRow('SELECT name FROM users WHERE id = 2'));
	}
}

final class SessionMappedUser
{
	/** @param list<object> $posts */
	public function __construct(
		private ?int $id,
		private string $displayName,
		private ?object $profile = null,
		private array $posts = [],
	) {
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getName(): string
	{
		return $this->displayName;
	}

	public function getProfile(): ?object
	{
		return $this->profile;
	}

	/** @return list<object> */
	public function getPosts(): array
	{
		return $this->posts;
	}

	public function addPost(object $post): void
	{
		$this->posts[] = $post;
	}

	public function rename(string $name): void
	{
		$this->displayName = $name;
	}
}

final class SessionUserMapper implements MapperInterface
{
	public static function canMap(mixed $source, MappingOptions $options): bool
	{
		return $source instanceof SessionMappedUser;
	}

	public function map(MappingBranch $context): mixed
	{
		/** @var SessionMappedUser $user */
		$user = $context->getSource();
		$context->write('id', $user->getId());
		$context->write('name', $user->getName());
		$context->write('profile', $user->getProfile());
		$context->write('posts', $user->getPosts());

		return $context->getResult();
	}
}
