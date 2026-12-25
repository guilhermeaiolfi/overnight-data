<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Definitions;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Hook\SyncHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Reconciliation\ReadonlyConflict;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class TypedReconciliationTest extends TestCase
{
	public function testUsesDestinationTypeAndRecognizesLaterTypedEdit(): void
	{
		$dto = new class () {
			#[MapTo('manager')]
			public string $label = '2';

			private int $manager = 99;

			public function privateManager(): int
			{
				return $this->manager;
			}
		};
		[$database, $session, $schema] = $this->fixture($dto);
		$people = $schema->getCollection();
		$session->update(['id' => 1, 'manager_id' => 3], $people);

		self::assertTrue($session->flush());
		self::assertSame('3', $dto->label);
		self::assertSame(['manager' => '3'], $session->representations->trackedOf($dto)?->fieldBaseline);
		self::assertSame(99, $dto->privateManager());
		self::assertSame(['manager_id' => 3], $database->fetchOne('SELECT manager_id FROM people'));

		$writes = $database->fetchOne('SELECT total_changes() AS writes');
		self::assertTrue($session->flush());
		self::assertSame($writes, $database->fetchOne('SELECT total_changes() AS writes'));

		$dto->label = '2';
		self::assertTrue($session->flush());
		self::assertSame(['manager_id' => 2], $database->fetchOne('SELECT manager_id FROM people'));
	}

	public function testPreservesAnEditAfterSyncWithAConvertedBaseline(): void
	{
		$dto = new class () {
			public string $manager = '2';
		};
		[$database, $session, $schema] = $this->fixture($dto);
		$session->update(['id' => 1, 'manager_id' => 3], $schema->getCollection());
		$session->on(SyncHook::After, static function () use ($dto): void {
			$dto->manager = '4';
		});

		self::assertTrue($session->flush());
		self::assertSame('4', $dto->manager);
		self::assertSame(['manager' => '3'], $session->representations->trackedOf($dto)?->fieldBaseline);
		self::assertSame(['manager_id' => 3], $database->fetchOne('SELECT manager_id FROM people'));

		self::assertTrue($session->flush());
		self::assertSame(['manager_id' => 4], $database->fetchOne('SELECT manager_id FROM people'));
	}

	public function testReadonlyArrayGroupChecksItsMappedPropertyBeforeCommit(): void
	{
		$dto = new class () {
			#[MapTo('details')]
			public readonly array $data;

			public function __construct()
			{
				$this->data = ['manager_id' => 2];
			}
		};
		[$db, $session, $schema] = $this->fixture($dto, group: new ObjectNode('details', 'manager_id'));
		$session->update(['id' => 1, 'manager_id' => 3], $schema->getCollection());

		try {
			$session->flush();
			self::fail('Expected a readonly group conflict.');
		} catch (ReadonlyConflict $error) {
			self::assertSame('details.manager_id', $error->path);
		}
		self::assertSame(['manager_id' => 2], $db->fetchOne('SELECT manager_id FROM people'));
	}

	public function testAcceptsAnEquivalentReadonlyValueAfterConversion(): void
	{
		$dto = new class ('3') {
			public function __construct(public readonly string $manager)
			{
			}
		};
		[$database, $session, $schema] = $this->fixture($dto);
		$session->update(['id' => 1, 'manager_id' => 3], $schema->getCollection());

		self::assertTrue($session->flush());
		self::assertSame('3', $dto->manager);
		self::assertSame(['manager_id' => 3], $database->fetchOne('SELECT manager_id FROM people'));
		self::assertTrue($session->lastReconciliation()->isComplete());
	}

	#[DataProvider('impossibleAssignments')]
	public function testRejectsImpossibleAssignmentInsideTransaction(object $dto, mixed $replacement, string $exception, string $message): void
	{
		[$database, $session, $schema] = $this->fixture($dto, is_string($replacement) ? 'string' : 'int');
		$session->update(['id' => 1, 'manager_id' => $replacement], $schema->getCollection());

		try {
			$session->flush();
			self::fail('Expected destination assignment to fail.');
		} catch (ReadonlyConflict|SyncException $failure) {
			self::assertInstanceOf($exception, $failure);
			self::assertStringContainsString($message, $failure->getMessage());
		}

		self::assertFalse($database->connection()->isInTransaction());
		self::assertSame(['manager_id' => 2], $database->fetchOne('SELECT manager_id FROM people'));
		self::assertSame(['manager' => 2], $session->representations->trackedOf($dto)?->fieldBaseline);
		self::assertSame(2, $session->representations->recordOf($dto)?->get('manager_id'));

		$session->ignore($dto);
		self::assertTrue($session->flush());
		self::assertSame(['manager_id' => $replacement], $database->fetchOne('SELECT manager_id FROM people'));
	}

	/** @return iterable<string, array{object, mixed, class-string, string}> */
	public static function impossibleAssignments(): iterable
	{
		yield 'readonly' => [new class (2) {
			public function __construct(public readonly int $manager)
			{
			}
		}, 3, ReadonlyConflict::class, 'readonly'];
		yield 'incompatible type' => [new class () {
			public int $manager = 2;
		}, 'incompatible', SyncException::class, 'type int'];
		yield 'non-nullable' => [new class () {
			public int $manager = 2;
		}, null, SyncException::class, 'type int'];
	}

	/** @return array{Database, Session, RepresentationSchema} */
	private function fixture(object $dto, string $fieldType = 'int', ?ObjectNode $group = null): array
	{
		$definitions = new Definitions();
		$people = $definitions->collection('people')->primaryKey('id');
		$people->field('id', 'int');
		$people->field('manager_id', $fieldType);
		$registry = $definitions->build();
		$people = $registry->getCollection('people');
		$database = Database::fromPdo(new PDO('sqlite::memory:'));
		$database->sql('CREATE TABLE people (id INTEGER PRIMARY KEY, manager_id INTEGER)');
		$database->sql('INSERT INTO people VALUES (1, 2)');
		$session = new Session($database, $registry);
		$schema = new RepresentationSchema($people);
		if ($group !== null) {
			$schema->addObject($group);
		} else {
			$schema->addField(new RepresentationFieldSchema('manager', $people, 'manager_id'));
		}
		$session->load($people, ['id' => 1, 'manager_id' => 2]);
		$session->adopt($dto, $schema, 1);

		return [$database, $session, $schema];
	}
}
