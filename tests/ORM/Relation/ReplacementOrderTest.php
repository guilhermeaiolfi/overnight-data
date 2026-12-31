<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Record\RelationCoverage;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class ReplacementOrderTest extends TestCase
{
	#[TestWith([true, [11, 12, 13]])]
	#[TestWith([false, [11, 12]])]
	public function testOnlyChangesAfterReplacementApplyToItsTargets(bool $replaceFirst, array $expected): void
	{
		[$session, $owner, $items] = $this->fixture();
		$handle = $session->relation($owner, 'items');
		if ($replaceFirst) {
			$handle->replace([11, 12]);
		}
		$owner->items[] = $items[13];
		if (! $replaceFirst) {
			$handle->replace([11, 12]);
		}
		self::assertSame([10, 11, 13], array_column($owner->items, 'id'));
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([10, 11, 13], array_column($owner->items, 'id'));
		self::assertSame([10, 11], $this->stored($session));
		self::assertTrue($session->flush());
		self::assertSame($expected, $this->stored($session));
		self::assertSame($expected, array_column($owner->items, 'id'));
		$session->flush();
		self::assertSame($expected, $this->stored($session));
	}

	public function testVerifiedReplacementSeesALaterBulkMoveAndPreservesLateEdits(): void
	{
		[$session, $owner, $items] = $this->fixture();
		$query = $session->query($session->getRegistry()->getCollection('owners'));
		$query->select('id');
		$query->items->select('id', 'label');
		$other = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$before = $session->representations->getRepresentation($owner);
		$session->relation($owner, 'items')->clear();
		$bulk = $session->bulk($session->getRegistry()->getCollection('items'));
		$bulk->where($bulk->field('id')->eq(12))->update(['ownerId' => 1]);
		$session->on(ReportHook::BeforeReconciliation, static function () use ($owner, $items): void {
			$owner->items = [$items[13]];
		});

		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame($before, $session->representations->getRepresentation($owner));
		self::assertSame([10, 11], array_column($owner->items, 'id'));
		self::assertTrue($session->flush());
		self::assertSame([12], array_column($other->items, 'id'));
		self::assertSame([$items[13]], $owner->items);
		self::assertSame(RelationCoverage::Partial, $session->representations->getRepresentation($owner)->getRelation('items')->getCoverage());
		self::assertSame([12], $this->stored($session));
		self::assertTrue($session->flush());
		self::assertSame([12, 13], $this->stored($session));
		$db = $session->getDatabase();
		$writes = $db->fetchOne('SELECT total_changes() AS writes');
		self::assertTrue($session->flush());
		self::assertSame($writes, $db->fetchOne('SELECT total_changes() AS writes'));
	}

	public function testLastReplacementObservesItsOwnLocalMembership(): void
	{
		[$session, $owner, $items] = $this->fixture();
		$handle = $session->relation($owner, 'items');
		$handle->replace([10]);
		$owner->items[] = $items[13];
		$handle->replace([12, 11]);
		$owner->items[] = $items[12];
		array_pop($owner->items);
		self::assertTrue($session->flush());
		self::assertSame([11, 12], $this->stored($session));
		self::assertSame([12, 11], array_column($owner->items, 'id'));
	}

	public function testRetryRecomputesEditsFromTheOriginalReplacement(): void
	{
		[$session, $owner, $items] = $this->fixture();
		$session->relation($owner, 'items')->replace([11, 12]);
		$owner->items[] = $items[13];
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([10, 11], $this->stored($session));

		array_pop($owner->items);
		array_pop($owner->items);
		self::assertTrue($session->flush());
		self::assertSame([12], $this->stored($session));
		self::assertSame([$items[12]], $owner->items);
	}

	public function testInvalidatingANewTargetCancelsTheWholeReplacement(): void
	{
		[$session, $owner, $items] = $this->fixture();
		$collection = $session->representations->getRecord($items[10])->collection;
		$new = $session->create(['id' => 14, 'label' => 'new'], $collection);
		$session->relation($owner, 'items')->replace([12, $new]);
		$items[10]->label = 'updated';

		try {
			$new->identity(15);
			self::fail('A conflicting identity must invalidate the new target.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting identity', $error->getMessage());
		}
		self::assertTrue($session->flush());
		self::assertSame([10, 11], $this->stored($session));
		self::assertSame([['label' => 'updated']], $session->getDatabase()->fetchAll('SELECT label FROM items WHERE id IN (10, 14, 15)'));
	}

	public function testLocalRemovalAfterReplacementRemovesKeptMember(): void
	{
		[$session, $owner, $items] = $this->fixture();
		$session->relation($owner, 'items')->replace([11, 12]);
		array_pop($owner->items);
		$session->flush();
		self::assertSame([12], $this->stored($session));
		self::assertSame([$items[12]], $owner->items);
	}

	public function testClearThenAddNewObject(): void
	{
		[$session, $owner] = $this->fixture();
		$session->relation($owner, 'items')->clear();
		$new = (object) ['label' => 'new'];
		$owner->items[] = $new;
		$session->flush();
		self::assertSame([14], $this->stored($session));
		self::assertSame([$new], $owner->items);
	}

	public function testReplaceSupersedesUntrackedDraftWithoutInsertingIt(): void
	{
		[$session, $owner, $items] = $this->fixture();
		$draft = (object) ['label' => 'abandoned'];
		$owner->items[] = $draft;
		$session->relation($owner, 'items')->replace([12, 11]);
		$session->flush();
		self::assertSame([12, 11], array_column($owner->items, 'id'));
		self::assertNull($session->representations->getRecord($draft));
		self::assertCount(4, $session->getDatabase()->fetchAll('SELECT id FROM items'));
	}

	public function testConcurrentMemberSurvivesDetachButNotWholeReplacement(): void
	{
		[$session, $owner] = $this->fixture();
		$session->getDatabase()->sql('UPDATE items SET owner_id = 1 WHERE id = 13');
		$session->relation($owner, 'items')->detach(11);
		$session->flush();
		self::assertSame([10, 13], $this->stored($session));
		$session->relation($owner, 'items')->replace([10, 12]);
		$session->flush();
		self::assertSame([10, 12], $this->stored($session));
	}

	public function testClearWithoutPriorSelectionDoesNotResurrectMembers(): void
	{
		[$session, $owner, $items] = $this->fixture();
		$owners = $session->representations->getRecord($owner)->collection;
		$query = $session->query($owners);
		$other = $query->select($query->id)->to(stdClass::class)->writable($session)->fetchOne(1);
		$other->items = [$items[10]];
		$session->relation($other, 'items')->clear();
		$session->flush();
		self::assertSame([], $other->items);
		$session->flush();
		self::assertSame([], $this->stored($session));
	}

	public function testReplacementAfterRollbackSupersedesExclusiveDeletion(): void
	{
		[$session, $owner] = $this->fixture(exclusive: true);
		$handle = $session->relation($owner, 'items');
		$handle->replace([11]);
		self::assertFalse($session->flush(forceRollback: true));
		$handle->replace([10, 11]);
		self::assertTrue($session->flush());
		self::assertSame([10, 11], $this->stored($session));
	}

	public function testConflictingEditsOnIndependentProjectionsFailBeforeWriting(): void
	{
		[$session, $owner, $items] = $this->fixture();
		$owners = $session->representations->getRecord($owner)->collection;
		$query = $session->query($owners);
		$query->select($query->id);
		$query->items->select('id', 'label')->where($query->items->id->eq(10));
		$other = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$session->relation($owner, 'items')->replace([11, 12]);
		array_pop($owner->items);
		$other->items[] = $items[11];
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Conflicting relation intents');

		try {
			$session->flush();
		} finally {
			self::assertSame([10, 11], $this->stored($session));
		}
	}

	public function testCreatedOwnerIgnoresDraftAlreadyPresentWhenCleared(): void
	{
		[$session, $owner] = $this->fixture();
		$owners = $session->representations->getRecord($owner)->collection;
		$dto = (object) ['id' => 2, 'items' => [(object) ['label' => 'old']]];
		$intent = $session->create($dto, $owners);
		$session->relation($intent, 'items')->clear();
		$new = (object) ['label' => 'new'];
		$dto->items[] = $new;
		$session->flush();
		self::assertSame([['label' => 'new']], $session->getDatabase()->fetchAll("SELECT label FROM items WHERE id > 13"));
		self::assertSame([$new], $dto->items);
	}

	public function testLaterUpdateContributesBeforeTheReplacementIsPlanned(): void
	{
		[$session, $owner, $items] = $this->fixture();
		$owners = $session->representations->getRecord($owner)->collection;
		$session->relation($owner, 'items')->replace([11, 12]);
		$dto = (object) ['id' => 1, 'items' => [$items[13]]];
		$session->update($dto, $owners);
		$session->flush();
		self::assertSame([11, 12, 13], $this->stored($session));
	}

	public function testEarlierUpdateViaAnotherRepresentationDoesNotOverrideReplacement(): void
	{
		[$session, $owner, $items] = $this->fixture();
		$owners = $session->representations->getRecord($owner)->collection;
		$dto = (object) ['id' => 1, 'items' => [$items[13]]];
		$session->update($dto, $owners);
		$session->relation($owner, 'items')->replace([11, 12]);
		$session->flush();
		self::assertSame([11, 12], $this->stored($session));
	}

	public function testRemovingFromFilteredProjectionPreservesOtherKnownAndUnseenMembers(): void
	{
		[$session, $owner] = $this->fixture();
		$query = $session->query($session->representations->getRecord($owner)->collection);
		$query->select($query->id);
		$query->items->select('id')->where($query->items->id->eq(11));
		$partial = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertSame([11], array_column($partial->items, 'id'));
		$session->getDatabase()->sql("INSERT INTO items VALUES (14, 'E', 1)");
		$partial->items = [];
		$session->flush();
		self::assertSame([10, 14], $this->stored($session));
		self::assertSame([], $partial->items);
		self::assertSame([10], array_column($owner->items, 'id'));
	}

	private function stored(Session $session): array
	{
		return array_column($session->getDatabase()->fetchAll('SELECT id FROM items WHERE owner_id = 1 ORDER BY id'), 'id');
	}

	private function fixture(bool $exclusive = false): array
	{
		$defs = new Definitions();
		$owners = $defs->collection('owners')->primaryKey('id');
		$owners->field('id', 'int');
		$owners->hasMany('items', 'items')->innerKey('id')->outerKey('ownerId')->nullable(true)->exclusive($exclusive);
		$items = $defs->collection('items')->primaryKey('id');
		$items->field('id', 'int')->autoIncrement(true);
		$items->field('label', 'string');
		$items->field('ownerId', 'int')->column('owner_id')->nullable(true);
		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE owners (id INTEGER PRIMARY KEY)');
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, label TEXT, owner_id INTEGER)');
		$db->sql('INSERT INTO owners VALUES (1)');
		$db->sql("INSERT INTO items VALUES (10, 'A', 1), (11, 'B', 1), (12, 'C', NULL), (13, 'D', NULL)");
		$registry = $defs->build();
		$session = new Session($db, $registry);
		$query = $session->query($registry->getCollection('owners'));
		$query->select($query->id);
		$query->items->select('id', 'label')->orderBy($query->items->id->asc());
		$owner = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$query = $session->query($registry->getCollection('items'));
		$query->select($query->id, $query->label);

		return [$session, $owner, array_column($query->to(stdClass::class)->writable($session)->fetchAll(), null, 'id')];
	}
}
