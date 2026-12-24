<?php

declare(strict_types=1);

namespace Tests\ON\Data\Runtime;

use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\FlushHook;
use ON\Data\ORM\Planning\Command;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PHPUnit\Framework\TestCase;

final class SharedRuntimeBehaviorsTest extends TestCase
{
	public function testDerivedRuntimesShareDatabaseAndServicesAndIsolateHooksDuringNestedFlush(): void
	{
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE articles (id INTEGER PRIMARY KEY, title TEXT NOT NULL, visible INTEGER NOT NULL DEFAULT 1)');
		$database->sql("INSERT INTO articles VALUES (1, 'Private', 0)");
		$registry = (new Definitions())->collection('articles')->policy(AllowAllPolicy::class)->primaryKey('id')
			->field('id', 'int')->end()->field('title', 'string')->end()
			->field('visible', 'int')->default(1)->end()->end()->build();
		$articles = $registry->getCollection('articles');
		$services = new SimpleServiceResolver();
		$runtime = DataRuntime::fromDatabase($database, services: $services);
		$scoped = $runtime->withScopes(ScopeSet::empty()->with(
			$articles,
			new Scope('visible', static fn (FieldSourceInterface $source) => $source->field('visible')->eq(1)),
		))->forUser(null);
		$first = $scoped->session($registry);
		$second = $scoped->session($registry);
		self::assertSame($services, $first->services);
		self::assertSame($services, $second->services);

		$first->forCollection($articles)->on(CommandHook::Enrich, static function (Command $command): void {
			$command->values->set('title', strtoupper((string) $command->values->get('title')));
		});
		$first->create(['id' => 2, 'title' => 'first'], $articles);
		$second->create(['id' => 3, 'title' => 'second'], $articles);
		$first->on(FlushHook::Before, static function () use ($second, $database): void {
			self::assertTrue($second->flush());
			self::assertSame([['id' => 1], ['id' => 3]], $database->fetchAll('SELECT id FROM articles ORDER BY id'));
		});
		self::assertTrue($first->flush());

		self::assertSame(['Private', 'FIRST', 'second'], array_column($runtime->query($articles)->fetchAll(), 'title'));
		self::assertSame(['FIRST', 'second'], array_column($scoped->query($articles)->fetchAll(), 'title'));
		self::assertSame(['FIRST', 'second'], array_column($second->query($articles)->fetchAll(), 'title'));
	}
}
