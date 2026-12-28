<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Behavior\SoftDeletesBehavior;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Record\Record;
use ON\Data\Record\ValueRef;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProvisionalFieldTest extends TestCase
{
	#[TestWith(['code'])]
	#[TestWith(['item_code'])]
	public function testPendingAndExecutedCommandsResolveRenamedFieldReferences(string $input): void
	{
		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int')->end()->field('code', 'string')->column('item_code');
		$definitions->collection('links')->primaryKey('code')->field('code', 'string');
		$registry = $definitions->build();
		$attempt = new Attempt(new DateTimeImmutable());
		$item = new Record($registry->getCollection('items'));
		if ($input === 'item_code') {
			$this->expectException(InvalidArgumentException::class);
			$this->expectExceptionMessage('Unknown field');
		}
		$command = Command::fromChangeSet(ChangeSet::create($item)->set([$input => 'A']));
		$attempt->addCommand($command);
		$links = $registry->getCollection('links');
		$pending = $attempt->upsertInsert($links, ['code' => $item->ref('code')]);
		self::assertSame($pending, $attempt->upsertInsert($links, ['code' => 'A']));
		$command->freeze();
		$attempt->recordOutcome(new Outcome($command, 1));
		$found = false;
		self::assertSame('A', $attempt->provisionalField($item, 'code', $found));
		self::assertTrue($found);
	}

	#[TestWith(['after', 'AFTER'])]
	#[TestWith(['clear', null])]
	public function testAfterHookUsesObservedFieldOutsideOutcomeProjection(string $input, ?string $stored): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT)');
		$db->sql('CREATE TABLE events (id INTEGER PRIMARY KEY, copied TEXT, referenced TEXT)');
		$db->sql("INSERT INTO items VALUES (1, 'before')");
		$db->sql("CREATE TRIGGER normalize AFTER UPDATE OF label ON items BEGIN
			UPDATE items SET label = NULLIF(upper(NEW.label), 'CLEAR') WHERE id = NEW.id;
		END");

		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int')->end()->field('label', 'string');
		$definitions->collection('events')->primaryKey('id')->field('id', 'int')->end()->field('copied', 'string')->end()->field('referenced', 'string');
		$registry = $definitions->build();
		$items = $registry->getCollection('items');
		$events = $registry->getCollection('events');
		$session = DataRuntime::fromDatabase($db)->session($registry);
		$hooks = $session->forCollection($items);
		$hooks->on(CommandHook::Enrich, static function (Command $command): void {
			$command->returning->add('id');
		});
		$hooks->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($events): void {
			self::assertSame([['id' => 1]], $outcome->rows);
			$record = $outcome->command->record() ?? throw new LogicException('Expected an identity update.');
			$found = false;
			$value = $after->provisionalField($record, 'label', $found);
			self::assertTrue($found);
			self::assertNull($after->provisionalField($record, 'unobserved', $found));
			self::assertFalse($found);
			$after->schedule(ChangeSet::create(new Record($events))->set([
				'id' => 1,
				'copied' => $value,
				'referenced' => ValueRef::fieldOf($record, 'label'),
			]));
		});

		$session->update(['label' => $input], $items)->identity(1);
		self::assertTrue($session->flush());
		self::assertSame([['copied' => $stored, 'referenced' => $stored]], $db->fetchAll('SELECT copied, referenced FROM events'));
		self::assertSame(['id' => 1, 'label' => $stored], $session->records()->find($items->getKey(1))?->fields());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSoftDeleteAndBulkEvictionHideDeletedOrEvictedValuesInAttemptView(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT, deleted_at TEXT)');
		$db->sql("INSERT INTO items VALUES (1, 'alive', NULL), (2, 'bulk', NULL)");

		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('label', 'string');
		$items->field('deleted_at', 'string')->nullable(true);
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$session = new Session($db, $registry);
		$session->forCollection($itemsCol)->use(new SoftDeletesBehavior('deleted_at'));
		$first = $session->load($itemsCol, ['id' => 1, 'label' => 'alive', 'deleted_at' => null]);
		$second = $session->load($itemsCol, ['id' => 2, 'label' => 'bulk', 'deleted_at' => null]);

		$observed = [];
		$session->forCollection($itemsCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($first, $second, &$observed): void {
			$found = false;
			$observed[] = [
				'kind' => $outcome->command->logicalOperation->value,
				'firstFound' => ($after->provisionalField($first, 'label', $found) !== null) || $found,
				'secondFound' => ($after->provisionalField($second, 'label', $found) !== null) || $found,
			];
		});

		$session->delete($first);
		$bulk = $session->bulk($itemsCol);
		$bulk->where($bulk->field('id')->eq(2))->delete();
		self::assertTrue($session->flush());
		self::assertSame('delete', $observed[0]['kind']);
		self::assertFalse($observed[0]['firstFound']);
		self::assertFalse($observed[1]['secondFound']);
		self::assertTrue($first->isDeleted());
		self::assertTrue($second->isDeleted());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testRoundTwoFieldGeneratorUsesStagedWorkingValuesAndPreservesOriginalOnRollback(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL, note TEXT NOT NULL, token TEXT NOT NULL)');
		$db->sql("INSERT INTO items (id, name, note, token) VALUES (1, 'Ada', 'orig-note', 'orig')");

		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int')->autoIncrement(true);
		$items->field('name', 'string');
		$items->field('note', 'string');
		$items->field('token', 'string')->generator(AttemptViewTokenGenerator::class, null, When::UPDATE);
		$registry = $definitions->build();

		$itemsCol = $registry->getCollection('items');
		$session = new Session($db, $registry);
		$record = $session->load($itemsCol, ['id' => 1, 'name' => 'Ada', 'note' => 'orig-note', 'token' => 'orig']);

		$scheduled = false;
		$session->forCollection($itemsCol)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($record, &$scheduled): void {
			if (! $scheduled && $outcome->command->kind === ChangeOperation::Update) {
				$scheduled = true;
				$after->schedule(ChangeSet::update($record)->set(['name' => 'Grace']));
			}
		});
		$veto = new RuntimeException('veto');
		$attempts = 0;
		$session->on(ReportHook::BeforeCommit, static function () use ($veto, &$attempts): void {
			if (++$attempts === 1) {
				throw $veto;
			}
		});

		$session->update(['note' => 'r1-note'], $itemsCol)->identity(1);

		try {
			$session->flush();
			self::fail('Expected vetoed flush to roll back.');
		} catch (RuntimeException $error) {
			self::assertSame($veto, $error);
		}
		self::assertSame(['id' => 1, 'name' => 'Ada', 'note' => 'orig-note', 'token' => 'orig'], $record->fields());
		self::assertSame(['name' => 'Ada', 'note' => 'orig-note', 'token' => 'orig'], $db->fetchOne('SELECT name, note, token FROM items WHERE id = 1'));

		$scheduled = false;
		self::assertTrue($session->flush());
		self::assertSame(
			['name' => 'Grace', 'note' => 'r1-note', 'token' => 'orig-note->r1-note->Grace'],
			$db->fetchOne('SELECT name, note, token FROM items WHERE id = 1'),
		);
	}
}

final class AttemptViewTokenGenerator implements PhpFieldGeneratorInterface
{
	public function generate(GenerationContext $context): mixed
	{
		return $context->originalValues['note'] . '->' . $context->values['note'] . '->' . $context->values['name'];
	}
}
