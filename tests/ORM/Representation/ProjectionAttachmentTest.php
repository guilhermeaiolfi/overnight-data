<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Persistence\Session;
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
		$record = $session->representations->recordOf($dto);
		self::assertNotNull($record);
		self::assertSame($session->records()->find($items->getKey($id)), $record);

		if ($entry === 'adopt') {
			// Adoption binds identity without confirming unverified DTO values in the store.
			self::assertFalse($record->has('title'));
			self::assertFalse($record->has('code'));
			self::assertFalse($record->has('label', $dto));
			self::assertFalse($record->has('details.code', $dto));
		} else {
			self::assertTrue($record->has('label', $dto));
			self::assertSame('Alpha', $record->get('label', $dto));
			self::assertTrue($record->has('details.code', $dto));
			self::assertSame('A1', $record->get('details.code', $dto));
		}
		self::assertFalse($record->has('note', $dto));

		// Untouched flush is a no-op across all four entry points.
		$changes = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($changes, $db->fetchOne('SELECT total_changes() AS n')['n']);

		// Sparse edit on a grouped path persists and reconciles into another tracked projection.
		$sibling = $query->to(stdClass::class)->writable($session)->fetchOne($id);
		self::assertSame($record, $session->representations->recordOf($sibling));

		$dto->details->code = 'B2';
		self::assertTrue($session->flush());
		self::assertSame(['title' => 'Alpha', 'code' => 'B2', 'note' => $id === 1 ? 'kept' : null], $db->fetchOne("SELECT title, code, note FROM items WHERE id = {$id}"));
		self::assertSame('B2', $sibling->details->code);
		self::assertSame('B2', $record->get('details.code', $dto));
		self::assertSame('B2', $record->get('details.code', $sibling));

		// Dropping the DTO releases it from the session while the canonical Record survives.
		$weak = WeakReference::create($dto);
		unset($dto);
		gc_collect_cycles();
		self::assertNull($weak->get());
		self::assertSame($record, $session->records()->find($items->getKey($id)));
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
		self::assertSame('A1', $record->get('details.code', $dto));
		self::assertFalse($record->has('note', $dto));

		self::assertTrue($session->flush());
		self::assertSame(['title' => 'Alpha', 'code' => 'EditedBeforeLoad'], $db->fetchOne('SELECT title, code FROM items WHERE id = 1'));
		self::assertSame('EditedBeforeLoad', $record->get('details.code', $dto));

		// Manual load inside an aborted atomic block detaches the DTO and restores contextual bindings.
		$aborted = $this->groupedDto(1, 'Alpha', 'EditedBeforeLoad');

		try {
			$session->records()->atomic(static function () use ($session, $items, $aborted, $schema): void {
				$session->load($items, ['id' => 1, 'title' => 'Alpha', 'code' => 'EditedBeforeLoad'], $aborted, $schema);

				throw new RuntimeException('abort manual load');
			});
			self::fail('Expected atomic block to abort.');
		} catch (RuntimeException $error) {
			self::assertSame('abort manual load', $error->getMessage());
		}

		self::assertNull($session->representations->trackedOf($aborted));
		self::assertNull($record->context($aborted));
		self::assertSame('EditedBeforeLoad', $record->get('details.code', $dto));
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

		self::assertNull($session->records()->find($items->getKey(1)));
		self::assertNull($session->representations->trackedOf($dto));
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
