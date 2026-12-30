<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\Computed;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use WeakReference;

#[RequiresPhpExtension('pdo_sqlite')]
final class ProjectionAttachmentTest extends TestCase
{
	#[TestWith(['query'])]
	#[TestWith(['adopt'])]
	#[TestWith(['load'])]
	#[TestWith(['create'])]
	public function testGroupedAndAliasedProjectionWorksAcrossAllFourAttachmentEntryPoints(string $entry): void
	{
		[$db, $items, $session] = $this->fixture();
		$query = $session->query($items);
		$query->select(
			$query->id,
			$query->title->as('label'),
			new ObjectSelection('details', code: 'code'),
		);
		$schema = $query->getRepresentationSchema();

		$id = $entry === 'create' ? 2 : 1;
		$dto = $this->groupedDto($id, 'Alpha', 'A1');
		match ($entry) {
			'query' => $dto = $query->to(stdClass::class)->writable($session)->fetchOne($id),
			'adopt' => $session->adopt($dto, $schema),
			'load' => $session->load($items, ['id' => $id, 'title' => 'Alpha', 'code' => 'A1'], $dto, $schema),
			'create' => $session->create($dto, $schema),
		};

		self::assertTrue($session->flush());
		$record = $session->representations->getRecord($dto);
		self::assertNotNull($record);
		self::assertSame($session->recordStore->find($items->getKey($id)), $record);

		$rep = $session->representations->getRepresentation($dto);
		if ($entry === 'adopt') {
			// Adoption binds identity without confirming unverified DTO values in the store.
			self::assertFalse($record->has('title'));
			self::assertFalse($record->has('code'));
			self::assertFalse($rep->has('label'));
			self::assertFalse($rep->has('details.code'));
		} else {
			self::assertTrue($rep->has('label'));
			self::assertSame('Alpha', $rep->get('label'));
			self::assertTrue($rep->has('details.code'));
			self::assertSame('A1', $rep->get('details.code'));
		}
		self::assertFalse($rep->has('note'));

		// Untouched flush is a no-op across all four entry points.
		$changes = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($changes, $db->fetchOne('SELECT total_changes() AS n')['n']);

		// Sparse edit on a grouped path persists and reconciles into another tracked projection.
		$sibling = $query->to(stdClass::class)->writable($session)->fetchOne($id);
		self::assertSame($record->getIdentity(), $session->representations->getRecord($sibling)->getIdentity());

		$dto->details->code = 'B2';
		self::assertTrue($session->flush());
		self::assertSame(['title' => 'Alpha', 'code' => 'B2', 'note' => $id === 1 ? 'kept' : null], $db->fetchOne("SELECT title, code, note FROM items WHERE id = {$id}"));
		self::assertSame('B2', $sibling->details->code);
		self::assertSame('B2', $session->representations->getRepresentation($dto)->get('details.code'));
		self::assertSame('B2', $session->representations->getRepresentation($sibling)->get('details.code'));

		// Dropping the DTO releases it from the session while the canonical Record survives.
		$weak = WeakReference::create($dto);
		unset($dto);
		gc_collect_cycles();
		self::assertNull($weak->get());
		self::assertSame($record->getIdentity(), $session->recordStore->find($items->getKey($id))->getIdentity());
	}

	public function testManualLoadPreservesPreExistingEditsAndRollsBackInsideAtomicScope(): void
	{
		[$db, $items, $session] = $this->fixture();
		$query = $session->query($items);
		$query->select($query->id, $query->title->as('label'), new ObjectSelection('details', code: 'code'));
		$schema = $query->getRepresentationSchema();

		// Pre-existing local edit on a grouped path stays dirty relative to the confirmed row.
		$dto = $this->groupedDto(1, 'Alpha', 'EditedBeforeLoad');
		$record = $session->load($items, ['id' => 1, 'title' => 'Alpha', 'code' => 'A1'], $dto, $schema);
		self::assertSame('A1', $session->representations->getRepresentation($dto)->get('details.code'));
		self::assertFalse($session->representations->getRepresentation($dto)->has('note'));

		self::assertTrue($session->flush());
		self::assertSame(['title' => 'Alpha', 'code' => 'EditedBeforeLoad'], $db->fetchOne('SELECT title, code FROM items WHERE id = 1'));
		self::assertSame('EditedBeforeLoad', $session->representations->getRepresentation($dto)->get('details.code'));

		// Manual load inside an aborted atomic block detaches the DTO and restores representations.
		$aborted = $this->groupedDto(1, 'Alpha', 'EditedBeforeLoad');

		try {
			$session->read(static function () use ($session, $items, $aborted, $schema): void {
				$session->load($items, ['id' => 1, 'title' => 'Alpha', 'code' => 'EditedBeforeLoad'], $aborted, $schema);

				throw new RuntimeException('abort manual load');
			});
			self::fail('Expected atomic block to abort.');
		} catch (RuntimeException $error) {
			self::assertSame('abort manual load', $error->getMessage());
		}

		self::assertNull($session->representations->getRepresentation($aborted));
		self::assertNull($session->representations->getRepresentation($aborted));
		self::assertSame('EditedBeforeLoad', $session->representations->getRepresentation($dto)->get('details.code'));
	}

	public function testManualLoadRejectsSchemaForDifferentCollectionWithoutIngesting(): void
	{
		[$db, $items, $session, $other] = $this->fixture();
		$otherSchema = new RepresentationSchema($other, ['id']);
		$dto = (object) ['id' => 1];

		try {
			$session->load($items, ['id' => 1, 'title' => 'Alpha'], $dto, $otherSchema);
			self::fail('Expected mismatched collection schema to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("Schema for 'other' cannot attach a record from 'items'", $error->getMessage());
		}

		self::assertNull($session->recordStore->find($items->getKey(1)));
		self::assertNull($session->representations->getRepresentation($dto));
	}

	public function testHiddenKeyQueryCannotBeReassignedByManualLoad(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$registry = $definitions->build();

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql("INSERT INTO users VALUES (1, 'John'), (2, 'Jim')");

		$usersCol = $registry->getCollection('users');
		$session = new Session($db, $registry);
		$dto = $session->query($usersCol)->select('name')->to(stdClass::class)->writable($session)->fetchOne(1);
		$original = $session->recordStore->find($usersCol->getKey(1));
		self::assertSame($original, $session->representations->getRecord($dto));
		self::assertSame('John', $session->representations->getRepresentation($dto)->get('name'));

		try {
			$session->load($usersCol, ['id' => 2, 'name' => 'Jim'], $dto);
			self::fail('Expected reassignment to user 2 to be rejected.');
		} catch (LogicException $error) {
			self::assertStringContainsString('cannot be reassigned', $error->getMessage());
		}

		self::assertSame($original, $session->representations->getRecord($dto));
		self::assertSame('John', $session->representations->getRepresentation($dto)->get('name'));
		self::assertNull($session->recordStore->find($usersCol->getKey(2)));
		self::assertTrue($session->flush());
		self::assertSame(
			[['id' => 1, 'name' => 'John'], ['id' => 2, 'name' => 'Jim']],
			$db->fetchAll('SELECT id, name FROM users ORDER BY id'),
		);
	}

	public function testRejectedLoadRollsBackExistingRecordStateIndexesAndCoverage(): void
	{
		[$db, $items, $session] = $this->fixture();
		$db->sql("INSERT INTO items VALUES (2, 'Beta', 'B1', 'orig')");
		$schema = new RepresentationSchema($items, ['title']);

		$first = $session->load($items, ['id' => 1, 'title' => 'Alpha', 'code' => 'A1']);
		$second = $session->load($items, ['id' => 2, 'title' => 'Beta', 'code' => 'B1']);
		$session->recordStore->markCoverage(RecordSlice::fromMap($items, ['code' => 'B1']), RelationCoverage::Full);

		$dto = (object) ['title' => 'Alpha'];
		$session->load($items, ['id' => 1, 'title' => 'Alpha'], $dto, $schema);

		try {
			$session->load($items, ['id' => 2, 'title' => 'Mutated', 'code' => 'B2'], $dto, $schema);
			self::fail('Expected reassignment to existing record 2 to fail.');
		} catch (LogicException) {
		}

		self::assertSame($first, $session->representations->getRecord($dto));
		self::assertSame('Beta', $second->get('title'));
		self::assertSame('B1', $second->get('code'));
		self::assertSame([$second], $session->recordStore->query(RecordSlice::fromMap($items, ['code' => 'B1']))->getAll());
		self::assertSame(RelationCoverage::Full, $session->recordStore->query(RecordSlice::fromMap($items, ['code' => 'B1']))->getCoverage());
		self::assertSame([], $session->recordStore->query(RecordSlice::fromMap($items, ['code' => 'B2']))->getAll());
	}

	public function testRejectedCompositeAndCrossCollectionReassignmentInLoadAndAdopt(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('tenant', 'id');
		$items->field('tenant', 'int');
		$items->field('id', 'int');
		$items->field('title', 'string');
		$other = $definitions->collection('other')->primaryKey('id');
		$other->field('id', 'int');
		$other->field('title', 'string');
		$simple = $definitions->collection('simple')->primaryKey('id');
		$simple->field('id', 'int');
		$simple->field('title', 'string');
		$registry = $definitions->build();

		$db = Database::sqliteMemory();
		$session = new Session($db, $registry);
		$itemsCol = $registry->getCollection('items');
		$otherCol = $registry->getCollection('other');
		$simpleCol = $registry->getCollection('simple');

		$compositeDto = (object) ['tenant' => 1, 'id' => 10, 'title' => 'A'];
		$compositeRecord = $session->load($itemsCol, ['tenant' => 1, 'id' => 10, 'title' => 'A'], $compositeDto);
		$compositeSchema = new RepresentationSchema($itemsCol, ['tenant', 'id', 'title']);

		try {
			$session->load($itemsCol, ['tenant' => 2, 'id' => 10, 'title' => 'B'], $compositeDto, $compositeSchema);
			self::fail('Expected composite load reassignment to fail.');
		} catch (LogicException) {
		}
		self::assertNull($session->recordStore->find($itemsCol->getKey(['tenant' => 2, 'id' => 10])));
		self::assertSame($compositeRecord, $session->representations->getRecord($compositeDto));

		try {
			$session->adopt((object) ['tenant' => 1, 'id' => 10, 'title' => 'A'], $compositeSchema);
			$session->adopt($compositeDto, $compositeSchema, ['tenant' => 2, 'id' => 10]);
			self::fail('Expected composite adopt reassignment to fail.');
		} catch (InvalidArgumentException) {
		}
		self::assertSame($compositeRecord, $session->representations->getRecord($compositeDto));

		$simpleDto = (object) ['id' => 1, 'title' => 'S'];
		$simpleRecord = $session->load($simpleCol, ['id' => 1, 'title' => 'S'], $simpleDto);
		$otherSchema = new RepresentationSchema($otherCol, ['id', 'title']);

		try {
			$session->load($otherCol, ['id' => 1, 'title' => 'O'], $simpleDto, $otherSchema);
			self::fail('Expected cross-collection load reassignment to fail.');
		} catch (LogicException) {
		}
		self::assertNull($session->recordStore->find($otherCol->getKey(1)));
		self::assertSame($simpleRecord, $session->representations->getRecord($simpleDto));

		try {
			$session->adopt($simpleDto, $otherSchema, 1);
			self::fail('Expected cross-collection adopt reassignment to fail.');
		} catch (InvalidArgumentException) {
		}
		self::assertSame($simpleRecord, $session->representations->getRecord($simpleDto));
	}

	public function testPostIngestionAttachmentFailureRollsBackAndAllowsRetry(): void
	{
		[$db, $items, $session] = $this->fixture();
		$schema = new RepresentationSchema($items, [
			'id',
			new readonly class () extends Computed {
				public function name(): string
				{
					return 'display';
				}

				public function inputs(): array
				{
					return ['title'];
				}

				public function get(array $values): mixed
				{
					return strtoupper((string) $values['title']);
				}

				/** @return array<string, mixed> */
				public function set(mixed $value): array
				{
					return ['title' => strtolower((string) $value)];
				}
			},
		]);
		$dto = (object) ['id' => 1, 'display' => 'ALPHA'];

		try {
			$session->load($items, ['id' => 1], $dto, $schema);
			self::fail('Expected missing computed input to fail after ingestion.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("Missing confirmed inputs for 'display'", $error->getMessage());
		}

		self::assertNull($session->recordStore->find($items->getKey(1)));
		self::assertNull($session->representations->getRepresentation($dto));

		$record = $session->load($items, ['id' => 1, 'title' => 'Alpha'], $dto, $schema);
		self::assertSame($record, $session->recordStore->find($items->getKey(1)));
		self::assertSame('ALPHA', $session->representations->getRepresentation($dto)->get('display'));
	}

	public function testTwoDtosShareIdentityAndCreatedObjectRejectsReassignment(): void
	{
		[$db, $items, $session] = $this->fixture();
		$schema = new RepresentationSchema($items, ['id', 'title']);
		$first = $this->groupedDto(1, 'Alpha', 'A1');
		$second = $this->groupedDto(1, 'Alpha', 'A1');
		$firstDto = (object) ['id' => 1, 'title' => 'Alpha'];
		$secondDto = (object) ['id' => 1, 'title' => 'Alpha'];

		$rec1 = $session->load($items, ['id' => 1, 'title' => 'Alpha'], $firstDto, $schema);
		$rec2 = $session->load($items, ['id' => 1, 'title' => 'Alpha'], $secondDto, $schema);
		self::assertSame($rec1, $rec2);

		try {
			$session->load($items, ['id' => 2, 'title' => 'Beta'], $firstDto, $schema);
			self::fail('Expected reassignment of shared DTO to fail.');
		} catch (LogicException) {
		}
		self::assertSame($rec1, $session->representations->getRecord($firstDto));
		self::assertSame($rec1, $session->representations->getRecord($secondDto));

		$firstDto->title = 'Updated';
		self::assertTrue($session->flush());
		self::assertSame('Updated', $secondDto->title);

		$created = (object) ['id' => 2, 'title' => 'Created'];
		$session->create($created, $schema);
		self::assertTrue($session->flush());
		$createdRecord = $session->representations->getRecord($created);
		self::assertNotNull($createdRecord);

		try {
			$session->load($items, ['id' => 1, 'title' => 'Updated'], $created, $schema);
			self::fail('Expected created DTO reassignment via load() to fail.');
		} catch (LogicException) {
		}

		try {
			$session->adopt($created, $schema, 1);
			self::fail('Expected created DTO reassignment via adopt() to fail.');
		} catch (InvalidArgumentException) {
		}
		self::assertSame($createdRecord, $session->representations->getRecord($created));
		self::assertSame(2, $createdRecord->getKey()?->getValue());
	}

	public function testTwoObservationsOfOneRowStayIsolatedThroughRetryAndReconciliation(): void
	{
		[$db, $items, $session] = $this->fixture();
		$query = $session->query($items)->select('title')->to(stdClass::class)->writable($session);
		$first = $query->fetchOne(1);
		$before = $session->representations->getRepresentation($first);
		$db->sql("UPDATE items SET title = 'Beta' WHERE id = 1");
		$second = $query->fetchOne(1);
		$later = $session->representations->getRepresentation($second);
		self::assertSame($before->getRootRecord()->getIdentity(), $later->getRootRecord()->getIdentity());
		self::assertSame('Alpha', $before->getRootRecord()->get('title'));
		self::assertSame('Beta', $later->getRootRecord()->get('title'));
		self::assertCount(1, $session->recordStore->query($items));

		$session->create(['id' => 2, 'title' => 'Unrelated'], $items);
		self::assertTrue($session->flush());
		self::assertSame($before, $session->representations->getRepresentation($first));
		self::assertSame('Alpha', $first->title);

		$first->title = 'Gamma';
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame('Gamma', $first->title);
		self::assertSame('Beta', $second->title);
		self::assertSame($later->getRootRecord(), $session->recordStore->find($items->getKey(1)));
		self::assertSame($before, $session->representations->getRepresentation($first));

		self::assertTrue($session->flush());
		self::assertSame('Gamma', $second->title);
		self::assertSame('Alpha', $before->get('title'));
		self::assertSame('Alpha', $before->getRootRecord()->get('title'));
		self::assertSame('Beta', $later->getRootRecord()->get('title'));
		self::assertSame('Gamma', $session->recordStore->find($items->getKey(1))->get('title'));
		$changes = $db->fetchOne('SELECT total_changes() AS n');
		self::assertTrue($session->flush());
		self::assertSame($changes, $db->fetchOne('SELECT total_changes() AS n'));
	}

	private function groupedDto(int $id, string $label, string $code): stdClass
	{
		$details = new stdClass();
		$details->code = $code;

		$dto = new stdClass();
		$dto->id = $id;
		$dto->label = $label;
		$dto->details = $details;

		return $dto;
	}

	/** @return array{Database, CollectionInterface, Session, CollectionInterface} */
	private function fixture(): array
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('title', 'string');
		$items->field('code', 'string');
		$items->field('note', 'string')->nullable(true);
		$other = $definitions->collection('other')->primaryKey('id');
		$other->field('id', 'int');
		$registry = $definitions->build();

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, title TEXT, code TEXT, note TEXT)');
		$db->sql("INSERT INTO items VALUES (1, 'Alpha', 'A1', 'kept')");

		return [$db, $registry->getCollection('items'), new Session($db, $registry), $registry->getCollection('other')];
	}
}
