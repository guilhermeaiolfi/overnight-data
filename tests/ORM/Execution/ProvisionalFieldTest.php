<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Hook\HookDispatcher;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\AfterExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ProvisionalFieldTest extends TestCase
{
	public function testRetainedReferenceUsesCurrentFieldAndGeneratedComponentSurvivesRetry(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT)');
		$db->sql('CREATE TABLE copies (tenant INTEGER, item INTEGER, label TEXT, PRIMARY KEY (tenant, item))');
		$db->sql("INSERT INTO items VALUES (1, 'new')");
		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int')->end()->field('label', 'string');
		$copies = $definitions->collection('copies')->primaryKey('tenant', 'item');
		$copies->field('tenant', 'int');
		$copies->field('item', 'int');
		$copies->field('label', 'string');
		$registry = $definitions->build();
		$items = $registry->getCollection('items');
		$copies = $registry->getCollection('copies');
		$session = DataRuntime::fromDatabase($db)->session($registry);
		$old = $session->load($items, ['id' => 1, 'label' => 'old']);
		$parent = $session->create(['label' => 'source'], $items);
		$draft = $parent->getInternalRecord();
		$copy = $session->create(['tenant' => 7, 'item' => $draft->ref('id'), 'label' => $old->ref('label')], $copies);
		$session->load($items, ['id' => 1, 'label' => 'new']);
		self::assertFalse($session->flush(forceRollback: true));
		self::assertFalse($parent->hasKey());
		self::assertFalse($copy->hasKey());
		self::assertTrue($session->recordStore->query($copies)->isEmpty());
		self::assertTrue($session->flush());
		self::assertFalse($draft->hasKey());
		self::assertSame('old', $old->get('label'));
		self::assertSame(['tenant' => 7, 'item' => 2], $copy->getKey()->getValues());
		self::assertSame('new', $session->recordStore->find($copy->getKey())->get('label'));
		self::assertSame([['tenant' => 7, 'item' => 2, 'label' => 'new']], $db->fetchAll('SELECT * FROM copies'));
	}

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
		$pending = $attempt->upsert($links, ['code' => $item->ref('code')]);
		self::assertSame($pending, $attempt->upsert($links, ['code' => 'A']));
		$command->freeze();
		$attempt->recordOutcome(new Outcome($command, 1));
		self::assertSame('A', $attempt->resolve($item->ref('code')));
	}

	public function testRecoveryNeverResolvesAnOmittedFieldFromUnwrittenInputs(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('label', 'string');
		$pending = new Record($definitions->build()->getCollection('items'));
		$attempt = new Attempt(new DateTimeImmutable());
		$command = Command::fromChangeSet(ChangeSet::create($pending)->set(['id' => 1, 'label' => 'proposal']));
		$attempt->addCommand($command);
		$command->freeze();
		$attempt->recordOutcome(new Outcome($command, 0, 1, rows: [['id' => 1]]));
		$reference = $pending->ref('label');
		self::assertSame($reference, $attempt->resolve($reference));
	}

	public function testUnresolvedAssignmentShadowsOlderValuesForHooksAndUniqueMatches(): void
	{
		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int')->end()->field('code', 'string');
		$definitions->collection('links')->primaryKey('code')->field('code', 'string');
		$registry = $definitions->build();
		$items = $registry->getCollection('items');
		$links = $registry->getCollection('links');
		$store = new RecordStore();
		$item = $store->ingest($items, ['id' => 1, 'code' => 'stored']);
		$store->ingest($links, ['code' => 'stored']);
		$store->ingest($links, ['code' => 'earlier']);
		$attempt = new Attempt(new DateTimeImmutable(), $store);
		$reference = $item->ref('code');
		$pending = (new Record($items))->ref('code');
		self::assertSame($pending, $pending->resolve());
		self::assertSame('stored', $attempt->resolve($reference));
		self::assertNull($reference->resolve(['code' => null]));
		self::assertSame($reference, $reference->resolve(['code' => $pending]));

		$earlier = Command::fromChangeSet(ChangeSet::update($item)->set(['code' => 'earlier']));
		$earlier->freeze();
		$attempt->recordOutcome(new Outcome($earlier, 1, rows: [['code' => 'earlier']]));
		self::assertSame('earlier', $attempt->resolve($reference));

		$latest = Command::fromChangeSet(ChangeSet::update($item)->set(['code' => $pending]));
		$latest->freeze();
		$outcome = new Outcome($latest, 1, rows: [['id' => 1]]);
		$attempt->recordOutcome($outcome);
		HookDispatcher::dispatch([static function (Outcome $outcome, AfterExecution $scope) use ($reference): void {
			self::assertSame($reference, $scope->resolve($reference));
		}], $outcome, new AfterExecution($attempt));
		$new = $attempt->upsert($links, ['code' => $reference]);
		self::assertFalse($new->getRecord()->hasKey());
		self::assertNull($attempt->upsert($links, ['code' => 'stored']));

		$clear = Command::fromChangeSet(ChangeSet::update($item)->set(['code' => null]));
		$clear->freeze();
		$attempt->recordOutcome(new Outcome($clear, 1, rows: [['id' => 1]]));
		self::assertNull($attempt->resolve($reference));
	}

	public function testDeletedRowCannotSupplyAStaleReferenceDuringExecution(): void
	{
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT)');
		$db->sql("INSERT INTO items VALUES (1, 'before')");
		$definitions = new Definitions();
		$definitions->collection('items')->primaryKey('id')->field('id', 'int')->end()->field('label', 'string');
		$registry = $definitions->build();
		$items = $registry->getCollection('items');
		$session = DataRuntime::fromDatabase($db)->session($registry);
		$item = $session->load($items, ['id' => 1, 'label' => 'before']);
		$reference = $item->ref('label');
		$session->forCollection($items)->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $scope) use ($reference): void {
			self::assertSame($reference, $scope->resolve($reference));
		});
		$session->delete($item);
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame('before', $reference->resolve(store: $session->recordStore));
		self::assertTrue($session->flush());
		self::assertSame($reference, $reference->resolve(store: $session->recordStore));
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
		$hooks->on(ExecutionHook::After, static function (Outcome $outcome, AfterExecution $after) use ($events, $stored): void {
			self::assertSame([['id' => 1]], $outcome->getRows());
			$record = $outcome->command->getRecord() ?? throw new LogicException('Expected an identity update.');
			$value = $after->resolve($record->ref('label'));
			self::assertSame($stored, $value);
			$missing = $record->ref('unobserved');
			self::assertSame($missing, $after->resolve($missing));
			$after->schedule(ChangeSet::create(new Record($events))->set([
				'id' => 1,
				'copied' => $value,
				'referenced' => $record->ref('label'),
			]));
		});

		$session->update(['label' => $input], $items)->identity(1);
		self::assertTrue($session->flush());
		self::assertSame([['copied' => $stored, 'referenced' => $stored]], $db->fetchAll('SELECT copied, referenced FROM events'));
		self::assertSame(['id' => 1, 'label' => $stored], $session->recordStore->find($items->getKey(1))?->getFields());
	}
}
