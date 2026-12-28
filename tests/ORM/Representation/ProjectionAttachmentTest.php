<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Hook\ExecutionHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Schema\Computed;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\SchemaFields;
use ON\Data\Support\Exception\ValueSnapshotException;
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

	#[TestWith([false])]
	#[TestWith([true])]
	public function testManualLoadCannotSwitchTrackedDtoWithoutVisiblePrimaryKey(bool $preloadSecond): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int')->hidden(true);
		$users->field('name', 'string');
		$users->field('team', 'string')->nullable(true);
		$users->unique('name');
		$registry = $definitions->build();

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT UNIQUE, team TEXT)');
		$db->sql("INSERT INTO users VALUES (1, 'John', 'alpha'), (2, 'Jim', 'beta')");

		$usersCol = $registry->getCollection('users');
		$session = new Session($db, $registry);
		$dto = $session->query($usersCol)->select('name')->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $dto);
		$record1 = $session->representations->recordOf($dto);
		$tracked1 = $session->representations->trackedOf($dto);
		$sibling = $session->query($usersCol)->select('name')->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertSame($record1, $session->representations->recordOf($sibling));

		$record2 = null;
		if ($preloadSecond) {
			$record2 = $session->load($usersCol, ['id' => 2, 'name' => 'Jim', 'team' => 'beta']);
			$session->records()->markCoverage($usersCol, ['team'], ['beta'], RelationLoadKnowledge::Full);
		}

		try {
			$session->load($usersCol, ['id' => 2, 'name' => 'Jim', 'team' => 'changed'], $dto);
			self::fail('Expected manual load to reject switching a tracked DTO to another identity.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting identity', $error->getMessage());
		}

		self::assertSame($record1, $session->representations->recordOf($dto));
		self::assertSame($tracked1, $session->representations->trackedOf($dto));
		self::assertSame('John', $record1->get('name', $dto));
		self::assertSame($record1, $session->representations->recordOf($sibling));
		self::assertSame('John', $record1->get('name', $sibling));

		if ($preloadSecond) {
			self::assertSame($record2, $session->records()->find($usersCol->getKey(2)));
			self::assertSame($record2, $session->records()->findUnique($usersCol, ['name'], ['Jim']));
			self::assertSame([$record2], $session->records()->findBy($usersCol, ['team'], ['beta']));
			self::assertSame('beta', $record2?->get('team'));
		} else {
			self::assertNull($session->records()->find($usersCol->getKey(2)));
			self::assertNull($session->records()->findUnique($usersCol, ['name'], ['Jim']));
		}

		$changes = $db->fetchOne('SELECT total_changes() AS n')['n'];
		self::assertTrue($session->flush());
		self::assertSame($changes, $db->fetchOne('SELECT total_changes() AS n')['n']);
		self::assertSame([
			['id' => 1, 'name' => 'John', 'team' => 'alpha'],
			['id' => 2, 'name' => 'Jim', 'team' => 'beta'],
		], $db->fetchAll('SELECT id, name, team FROM users ORDER BY id'));
	}

	#[TestWith(['query'])]
	#[TestWith(['adopt'])]
	#[TestWith(['load'])]
	#[TestWith(['create'])]
	public function testTrackedDtoCannotSwitchIdentityAcrossAllEntryPoints(string $origin): void
	{
		[$db, $items, $session] = $this->fixture();
		$query = $session->query($items);
		$query->select($query->id, $query->title->as('label'), new ObjectSelection('details', code: 'code'));
		$schema = $query->getRepresentationSchema();

		$id = $origin === 'create' ? 2 : 1;
		$dto = $this->groupedDto($id, 'Alpha', 'A1');
		match ($origin) {
			'query' => $dto = $query->to(stdClass::class)->writable($session)->fetchOne($id),
			'adopt' => $session->adopt($dto, $schema),
			'load' => $session->load($items, ['id' => $id, 'title' => 'Alpha', 'code' => 'A1'], $dto, $schema),
			'create' => $session->create($dto, $schema),
		};
		self::assertTrue($session->flush());
		$record = $session->representations->recordOf($dto);
		$tracked = $session->representations->trackedOf($dto);
		$otherId = $id === 1 ? 2 : 1;

		foreach ([
			'load' => fn () => $session->load($items, ['id' => $otherId, 'title' => 'Other', 'code' => 'Z9'], $dto, $schema),
			'adopt' => fn () => $session->adopt($dto, $schema, $otherId),
		] as $name => $attempt) {
			try {
				$attempt();
				self::fail("Expected {$name} to reject switching identity for {$origin} origin.");
			} catch (InvalidArgumentException $error) {
				self::assertStringContainsString('Conflicting identity', $error->getMessage());
			}
			self::assertSame($record, $session->representations->recordOf($dto));
			self::assertSame($tracked, $session->representations->trackedOf($dto));
		}
	}

	public function testManualLoadAndAdoptRejectCompositeKeyKeylessUniqueAndCollectionConflicts(): void
	{
		$definitions = new Definitions();
		$orders = $definitions->collection('orders')->primaryKey('tenant', 'id');
		$orders->field('tenant', 'int');
		$orders->field('id', 'int');
		$orders->field('code', 'string');
		$orders->unique('code');
		$keyless = $definitions->collection('keyless');
		$keyless->field('code', 'string');
		$keyless->unique('code');
		$other = $definitions->collection('other')->primaryKey('id');
		$other->field('id', 'int');
		$other->field('code', 'string');
		$registry = $definitions->build();

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE orders (tenant INTEGER, id INTEGER, code TEXT UNIQUE, PRIMARY KEY (tenant, id))');
		$db->sql('CREATE TABLE other (id INTEGER PRIMARY KEY, code TEXT)');
		$ordersCol = $registry->getCollection('orders');
		$keylessCol = $registry->getCollection('keyless');
		$otherCol = $registry->getCollection('other');
		$session = new Session($db, $registry);

		$dto = (object) ['tenant' => 1, 'id' => 1, 'code' => 'A'];
		$record = $session->load($ordersCol, ['tenant' => 1, 'id' => 1, 'code' => 'A'], $dto);

		try {
			$session->load($ordersCol, ['tenant' => 2, 'id' => 1, 'code' => 'B'], $dto);
			self::fail('Expected composite key conflict to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting identity', $error->getMessage());
		}

		$otherOrder = $session->load($ordersCol, ['tenant' => 1, 'id' => 2, 'code' => 'TAKEN']);

		try {
			$session->load($ordersCol, ['code' => 'TAKEN'], $dto);
			self::fail('Expected alternate unique key conflict to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting identity', $error->getMessage());
		}
		self::assertSame($otherOrder, $session->records()->findUnique($ordersCol, ['code'], ['TAKEN']));

		// Keyless collection with alternate unique key rejects without throwing PrimaryKeyNotDefinedException.
		$keylessSchema = new RepresentationSchema($keylessCol, ['code']);
		$keylessDto = (object) ['code' => 'K1'];
		$keylessRecord = $session->load($keylessCol, ['code' => 'K1'], $keylessDto, $keylessSchema);
		$session->load($keylessCol, ['code' => 'K2']);

		try {
			$session->load($keylessCol, ['code' => 'K2'], $keylessDto, $keylessSchema);
			self::fail('Expected keyless unique-key conflict to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting identity', $error->getMessage());
		}
		self::assertSame($keylessRecord, $session->representations->recordOf($keylessDto));

		$otherDto = (object) ['id' => 1, 'code' => 'X'];
		$session->load($otherCol, ['id' => 1, 'code' => 'X'], $otherDto);

		foreach ([
			'load' => fn () => $session->load($otherCol, ['id' => 1, 'code' => 'X'], $dto),
			'adopt' => fn () => $session->adopt($dto, $session->defaultSchemaFor($otherCol), 1),
		] as $label => $call) {
			try {
				$call();
				self::fail("Expected {$label} to reject switching collections.");
			} catch (InvalidArgumentException $error) {
				self::assertStringContainsString('Conflicting identity', $error->getMessage());
			}
		}

		self::assertSame($record, $session->representations->recordOf($dto));
	}

	public function testManualLoadRollsBackIngestionOnPostIngestFailureAndAllowsRetry(): void
	{
		[$db, $items, $session] = $this->fixture();
		$existing = $session->load($items, ['id' => 1, 'title' => 'Alpha', 'code' => 'A1']);
		$session->records()->markCoverage($items, ['code'], ['A1'], RelationLoadKnowledge::Full);

		$computed = new readonly class () extends Computed {
			public function name(): string
			{
				return 'computed';
			}

			public function inputs(): array
			{
				return ['title', 'code'];
			}

			public function get(array $values): string
			{
				return $values['title'] . ':' . $values['code'];
			}

			public function set(string $value): array
			{
				return [];
			}
		};
		$schema = new RepresentationSchema($items, ['id', $computed]);
		$dto = (object) ['id' => 2, 'computed' => 'pending'];

		try {
			$session->load($items, ['id' => 2, 'title' => 'Beta'], $dto, $schema);
			self::fail('Expected post-ingest attachment failure to abort.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Missing confirmed inputs', $error->getMessage());
		}

		self::assertNull($session->records()->find($items->getKey(2)));
		self::assertNull($session->representations->trackedOf($dto));

		$badComputed = new readonly class () extends Computed {
			public function name(): string
			{
				return 'computed';
			}

			public function inputs(): array
			{
				return ['title'];
			}

			public function get(array $values): object
			{
				$cycle = new stdClass();
				$cycle->self = $cycle;

				return $cycle;
			}
		};
		$badSchema = new RepresentationSchema($items, ['id', $badComputed]);

		try {
			$session->load($items, ['id' => 1, 'title' => 'Updated', 'code' => 'Z9'], $dto, $badSchema);
			self::fail('Expected snapshot failure after ingestion.');
		} catch (ValueSnapshotException) {
		}

		self::assertSame('Alpha', $existing->get('title'));
		self::assertSame('A1', $existing->get('code'));
		self::assertSame([$existing], $session->records()->findBy($items, ['code'], ['A1']));
		self::assertSame([], $session->records()->findBy($items, ['code'], ['Z9']));
		self::assertSame(RelationLoadKnowledge::Full, $session->records()->coverage($items, ['code'], ['A1']));
		self::assertNull($session->representations->trackedOf($dto));

		$loaded = $session->load($items, ['id' => 2, 'title' => 'Beta', 'code' => 'B2'], $dto, $schema);
		self::assertSame('Beta:B2', $loaded->get('computed', $dto));
		self::assertSame($loaded, $session->representations->recordOf($dto));
	}

	public function testCreateTrackedDtoRejectsBeforeSqlWithoutInsertingDuplicate(): void
	{
		[$db, $items, $session] = $this->fixture();
		$dto = $session->query($items)->select('title')->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(stdClass::class, $dto);
		$session->create($dto, $items);

		try {
			$session->flush();
			self::fail('Expected creating an already-tracked DTO to fail before SQL.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting identity', $error->getMessage());
		}

		self::assertSame(1, $db->fetchOne('SELECT COUNT(*) AS n FROM items')['n']);
	}

	public function testSameIdentityPartialReloadPreservesPendingEdits(): void
	{
		[$db, $items, $session] = $this->fixture();
		$dto = (object) ['id' => 1, 'code' => 'A1', 'title' => 'Alpha'];
		$session->load($items, ['id' => 1, 'code' => 'A1', 'title' => 'Alpha'], $dto);
		$dto->title = 'Edited';

		$session->load($items, ['id' => 1, 'code' => 'A1'], $dto);
		self::assertTrue($session->flush());
		self::assertSame('Edited', $db->fetchOne('SELECT title FROM items WHERE id = 1')['title']);
	}

	public function testReloadByMatchingUniqueKeyCompletesUnknownPrimaryKey(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('code', 'string');
		$items->field('title', 'string')->nullable(true);
		$items->unique('code');
		$registry = $definitions->build();

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE items (id INTEGER PRIMARY KEY, code TEXT UNIQUE, title TEXT)');
		$db->sql("INSERT INTO items VALUES (1, 'A1', 'Initial')");

		$itemsCol = $registry->getCollection('items');
		$session = new Session($db, $registry);
		$dto = (object) ['code' => 'A1', 'title' => 'Initial'];
		$record = $session->load($itemsCol, ['code' => 'A1'], $dto);
		self::assertFalse($record->hasKey());

		try {
			$session->load($itemsCol, ['code' => 'OTHER'], $dto);
			self::fail('Expected conflicting unique code reload before PK completion to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting identity', $error->getMessage());
		}

		$reloaded = $session->load($itemsCol, ['id' => 1, 'code' => 'A1'], $dto);
		self::assertSame($record, $reloaded);
		self::assertTrue($record->hasKey());
		self::assertSame(['id' => 1], $record->key()->getValues());

		try {
			$session->load($itemsCol, ['id' => 2, 'code' => 'A1'], $dto);
			self::fail('Expected conflicting primary key reload to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting identity', $error->getMessage());
		}

		$dto->title = 'Completed';
		self::assertTrue($session->flush());
		self::assertSame('Completed', $db->fetchOne('SELECT title FROM items WHERE id = 1')['title']);
	}

	public function testSameRootReloadExtendsWritableComputedAndRefreshesStaleComputedContext(): void
	{
		[$db, $items, $session] = $this->fixture();
		$computed = new readonly class () extends Computed {
			public function name(): string
			{
				return 'pair';
			}

			public function inputs(): array
			{
				return ['title', 'code'];
			}

			public function get(array $values): string
			{
				return $values['title'] . ':' . $values['code'];
			}

			public function set(string $value): array
			{
				[$title, $code] = explode(':', $value);

				return ['title' => $title, 'code' => $code];
			}
		};

		$dto = (object) ['id' => 1];
		$record = $session->load($items, ['id' => 1], $dto, new RepresentationSchema($items, ['id']));
		$session->load($items, ['id' => 1, 'title' => 'Alpha', 'code' => 'A1'], $dto, new RepresentationSchema($items, ['id', $computed]));
		self::assertSame('Alpha:A1', $record->get('pair', $dto));

		$dto->pair = 'Beta:B2';
		self::assertTrue($session->flush());
		self::assertSame(['title' => 'Beta', 'code' => 'B2'], $db->fetchOne('SELECT title, code FROM items WHERE id = 1'));

		$session->load($items, ['id' => 1, 'title' => 'Gamma'], $dto);
		self::assertSame('Gamma:B2', $record->get('pair', $dto));
	}

	public function testPendingCreatedDtoCannotBeLoadedToConflictingRootDuringExecution(): void
	{
		[$db, $items, $session] = $this->fixture();
		$session->load($items, ['id' => 1, 'title' => 'Alpha', 'code' => 'A1']);
		$dto = (object) ['title' => 'New', 'code' => 'N1'];
		$loaded = false;
		$session->forCollection($items)->on(ExecutionHook::After, static function () use ($session, $items, $dto, &$loaded): void {
			if (! $loaded) {
				$loaded = true;
				$session->load($items, ['id' => 1, 'title' => 'Alpha', 'code' => 'A1'], $dto);
			}
		});

		$session->create($dto, $items);

		try {
			$session->flush();
			self::fail('Expected mid-flush load of pending created DTO to conflicting root to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting identity', $error->getMessage());
		}

		self::assertTrue($loaded);
		self::assertSame(1, $db->fetchOne('SELECT COUNT(*) AS n FROM items')['n']);
		self::assertNull($session->representations->trackedOf($dto));
	}

	public function testSameRootReloadRejectsConflictingFieldOrComputedBindings(): void
	{
		[$db, $items, $session] = $this->fixture();
		$labelCodeSchema = (new RepresentationSchema($items, ['id']))->withAdditionalFields(SchemaFields::bindField($items, null, 'code', 'label'));
		$labelTitleSchema = (new RepresentationSchema($items, ['id']))->withAdditionalFields(SchemaFields::bindField($items, null, 'title', 'label'));

		$dto = (object) ['id' => 1, 'label' => 'A1'];
		$record = $session->load($items, ['id' => 1, 'code' => 'A1', 'title' => 'Alpha'], $dto, $labelCodeSchema);

		try {
			$session->load($items, ['id' => 1, 'code' => 'A1', 'title' => 'Alpha'], $dto, $labelTitleSchema);
			self::fail('Expected conflicting alias field binding on reload to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting projection binding', $error->getMessage());
		}
		self::assertSame('A1', $record->get('label', $dto));

		$readOnlyLabelSchema = (new RepresentationSchema($items, ['id']))->withAdditionalFields(new FieldNode('label', $items, 'code', writable: false));

		try {
			$session->load($items, ['id' => 1, 'code' => 'A1', 'title' => 'Alpha'], $dto, $readOnlyLabelSchema);
			self::fail('Expected conflicting field writability on reload to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting projection binding', $error->getMessage());
		}
		self::assertSame('A1', $record->get('label', $dto));

		$computedA = new readonly class () extends Computed {
			public function name(): string
			{
				return 'pair';
			}

			public function inputs(): array
			{
				return ['title', 'code'];
			}

			public function get(array $values): string
			{
				return $values['title'] . ':' . $values['code'];
			}
		};
		$computedB = new readonly class () extends Computed {
			public function name(): string
			{
				return 'pair';
			}

			public function inputs(): array
			{
				return ['title', 'code'];
			}

			public function get(array $values): string
			{
				return $values['code'] . ':' . $values['title'];
			}
		};

		$pairDto = (object) ['id' => 1];
		$session->load($items, ['id' => 1, 'title' => 'Alpha', 'code' => 'A1'], $pairDto, new RepresentationSchema($items, ['id', $computedA]));

		try {
			$session->load($items, ['id' => 1, 'title' => 'Alpha', 'code' => 'A1'], $pairDto, new RepresentationSchema($items, ['id', $computedB]));
			self::fail('Expected conflicting computed binding on reload to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('Conflicting projection binding', $error->getMessage());
		}
	}

	public function testAddingGroupedWritableComputedOnReloadRequiresConfirmedInputsInRow(): void
	{
		[$db, $items, $session] = $this->fixture();
		$computed = new readonly class () extends Computed {
			public function name(): string
			{
				return 'pair';
			}

			public function inputs(): array
			{
				return ['title', 'code'];
			}

			public function get(array $values): string
			{
				return $values['title'] . ':' . $values['code'];
			}

			public function set(string $value): array
			{
				[$title, $code] = explode(':', $value);

				return ['title' => $title, 'code' => $code];
			}
		};
		$schema = new RepresentationSchema($items, ['id', new ObjectSelection('details', pair: $computed)]);

		$dto = (object) ['id' => 1, 'title' => 'Alpha', 'code' => 'A1', 'details' => (object) ['pair' => 'Alpha:A1']];
		$session->load($items, ['id' => 1, 'title' => 'Alpha', 'code' => 'A1'], $dto);

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Missing confirmed inputs for 'details.pair'");
		$session->load($items, ['id' => 1, 'title' => 'Alpha'], $dto, $schema);
	}

	public function testReloadPromotesImplicitPrimaryKeyToPublicContextualBinding(): void
	{
		[$db, $items, $session] = $this->fixture();
		$query = $session->query($items);
		$query->select('title');
		$titleOnlySchema = $query->getRepresentationSchema();

		$dto = (object) ['id' => 1, 'title' => 'Alpha'];
		$record = $session->load($items, ['id' => 1, 'title' => 'Alpha'], $dto, $titleOnlySchema);
		self::assertFalse($record->has('id', $dto));

		$session->load($items, ['id' => 1, 'title' => 'Alpha'], $dto, new RepresentationSchema($items, ['id', 'title']));
		self::assertTrue($record->has('id', $dto));
		self::assertSame(1, $record->get('id', $dto));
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
