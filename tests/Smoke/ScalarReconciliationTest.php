<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use function ON\Data\Query\x;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class ScalarReconciliationTest extends TestCase
{
	public function testGeneratedIdentityAndDefaultFollowThePublicProjection(): void
	{
		[$db, $users] = $this->fixture();
		$session = $db->database->session();
		$visible = new class () {
			public int $userId;
			public string $name = 'Marina';
			public string $bio;
		};
		$partial = (object) ['name' => 'Ada'];
		$query = $db->database->query($users);
		$session->create($visible, $query->select($query->id->as('userId'), $query->name, $query->bio)->projection());
		$query = $db->database->query($users);
		$session->create($partial, $query->select($query->name)->projection());

		$session->flush(beforeCommit: static function () use ($visible): void {
			self::assertFalse(isset($visible->userId));
			self::assertFalse(isset($visible->bio));
		});
		self::assertSame(['id' => $visible->userId], $db->fetchRow("SELECT id FROM users WHERE name = 'Marina'"));
		self::assertSame('Unspecified', $visible->bio);
		self::assertSame(['name' => 'Ada'], get_object_vars($partial));
		self::assertSame([], $session->flush()->getExecutedWrites());
	}

	public function testCommitUpdatesWritableAliasesWithoutExpandingOrRecomputingProjections(): void
	{
		[$db, $users] = $this->fixture();
		$session = $db->database->session();
		$user = $db->database->query($users)->to(stdClass::class)->writable($session)->fetchOne(1);
		$query = $db->database->query($users);
		$card = $query->select($query->id, $query->name->as('displayName'), x()->concat($query->name, '!')->as('label'))
			->to(stdClass::class)->writable($session)->fetchOne(1);

		$user->name = 'Marina';
		$session->sync($user);
		self::assertSame('Ana', $card->displayName);
		$result = $session->flush(
			beforeCommit: static function () use ($card): void {
				self::assertSame('Ana', $card->displayName);
			},
			afterCommit: static function () use ($card): void {
				self::assertSame('Marina', $card->displayName);
			},
		);
		self::assertCount(1, $result->getExecutedWrites());
		self::assertSame(['id' => 1, 'displayName' => 'Marina', 'label' => 'Ana!'], get_object_vars($card));
		self::assertSame([], $session->flush()->getExecutedWrites());

		// The old name is a real edit against the newly published baseline.
		$card->displayName = 'Ana';
		self::assertCount(1, $session->flush()->getExecutedWrites());
		self::assertSame('Ana', $user->name);
		self::assertSame(['name' => 'Ana'], $db->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testArrayPatchReconcilesBothObjectsOnlyAfterSuccessfulRetry(): void
	{
		[$db, $users] = $this->fixture();
		$session = $db->database->session();
		$query = $db->database->query($users)->to(stdClass::class)->writable($session);
		$first = $query->fetchOne(1);
		$second = $query->fetchOne(1);
		$session->update(['name' => 'Marina', 'bio' => null], $users)->identity(['id' => 1]);

		try {
			$session->flush(beforeCommit: static fn () => throw new RuntimeException('Abort patch'));
			self::fail('The patch should have rolled back.');
		} catch (RuntimeException $error) {
			self::assertSame('Abort patch', $error->getMessage());
		}
		self::assertSame(['name' => 'Ana', 'bio' => 'Math'], $db->fetchRow('SELECT name, bio FROM users'));
		foreach ([$first, $second] as $dto) {
			self::assertSame('Ana', $dto->name);
			self::assertSame('Math', $dto->bio);
		}

		self::assertCount(1, $session->flush()->getExecutedWrites());
		foreach ([$first, $second] as $dto) {
			self::assertSame('Marina', $dto->name);
			self::assertNull($dto->bio);
		}
		self::assertSame([], $session->flush()->getExecutedWrites());
	}

	public function testLaterEditsSurvivePublicationAndAreWrittenByTheNextFlush(): void
	{
		[$db, $users] = $this->fixture();
		$session = $db->database->session();
		$query = $db->database->query($users)->to(stdClass::class)->writable($session);
		$first = $query->fetchOne(1);
		$second = $query->fetchOne(1);
		$first->name = 'Marina';
		$first->bio = 'Physics';
		$session->flush(beforeCommit: static function () use ($first, $second): void {
			$first->name = 'Ana';
			$second->bio = 'Chemistry';
		});

		self::assertSame(['name' => 'Marina', 'bio' => 'Physics'], $db->fetchRow('SELECT name, bio FROM users'));
		self::assertSame('Ana', $first->name);
		self::assertSame('Marina', $second->name);
		self::assertSame('Chemistry', $second->bio);
		self::assertCount(1, $session->flush()->getExecutedWrites());
		self::assertSame(['name' => 'Ana', 'bio' => 'Chemistry'], $db->fetchRow('SELECT name, bio FROM users'));
		self::assertSame('Ana', $second->name);
		self::assertSame('Chemistry', $first->bio);
		self::assertSame([], $session->flush()->getExecutedWrites());
	}

	/** @return array{SqliteMemoryHarness, CollectionInterface} */
	private function fixture(): array
	{
		$db = SqliteMemoryHarness::create();
		$db->exec("CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, bio TEXT DEFAULT 'Unspecified')");
		$db->exec("INSERT INTO users VALUES (1, 'Ana', 'Math')");
		$defs = new Definitions();
		$defs->collection('users')->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->field('bio', 'string')->nullable(true);

		return [$db, $defs->build()->getCollection('users')];
	}
}
