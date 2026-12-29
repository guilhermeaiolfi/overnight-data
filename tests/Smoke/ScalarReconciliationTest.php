<?php

declare(strict_types=1);

namespace Tests\ON\Data\Smoke;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use function ON\Data\Query\x;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class ScalarReconciliationTest extends TestCase
{
	public function testGeneratedIdentityAndRequestedDefaultFollowThePublicProjection(): void
	{
		[$db, $users] = $this->fixture();
		$session = $db->database->session();
		$session->on(CommandHook::Enrich, static function (Command $command): void {
			$command->returning->add('bio');
		});
		$writesByCommit = [];
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$writesByCommit): void {
			$writesByCommit[] = count($outcomes);
		});
		$visible = new class () {
			public int $userId;
			public string $name = 'Marina';
			public string $bio;
		};
		$partial = (object) ['name' => 'Ada'];
		$query = $session->query($users);
		$session->create($visible, $query->select($query->id->as('userId'), $query->name, $query->bio)->getRepresentationSchema());
		$query = $session->query($users);
		$session->create($partial, $query->select($query->name)->getRepresentationSchema());

		$session->on(ReportHook::BeforeCommit, static function (array $outcomes) use ($visible): void {
			if ($outcomes === []) {
				return;
			}
			self::assertFalse(isset($visible->userId));
			self::assertFalse(isset($visible->bio));
		});
		$session->flush();
		self::assertSame(['id' => $visible->userId], $db->fetchRow("SELECT id FROM users WHERE name = 'Marina'"));
		self::assertSame('Unspecified', $visible->bio);
		self::assertSame(['name' => 'Ada'], get_object_vars($partial));
		$writesByCommit = [];
		$session->flush();
		self::assertSame(0, array_sum($writesByCommit));
	}

	public function testCommitUpdatesWritableAliasesWithoutExpandingOrRecomputingProjections(): void
	{
		[$db, $users] = $this->fixture();
		$session = $db->database->session();
		$user = $session->query($users)->to(stdClass::class)->writable($session)->fetchOne(1);
		$query = $session->query($users);
		$card = $query->select($query->id, $query->name->as('displayName'), x()->concat($query->name, '!')->as('label'))
			->to(stdClass::class)->writable($session)->fetchOne(1);

		$user->name = 'Marina';
		$session->update($user);
		self::assertSame('Ana', $card->displayName);
		$writesByCommit = [];
		$session->on(ReportHook::BeforeCommit, static function () use ($card, &$writesByCommit): void {
			if ($writesByCommit === []) {
				self::assertSame('Ana', $card->displayName);
			}
		});
		$session->on(ReportHook::Committed, static function (array $outcomes) use ($card, &$writesByCommit): void {
			if ($writesByCommit === []) {
				self::assertSame('Marina', $card->displayName);
			}
			$writesByCommit[] = count($outcomes);
		});
		$session->flush();
		self::assertSame(1, $writesByCommit[0]);
		self::assertSame(['id' => 1, 'displayName' => 'Marina', 'label' => 'Ana!'], get_object_vars($card));
		$session->flush();
		self::assertSame(1, array_sum($writesByCommit));

		// The old name is a real edit against the newly published baseline.
		$card->displayName = 'Ana';
		$session->flush();
		self::assertSame(1, $writesByCommit[array_key_last($writesByCommit)]);
		self::assertSame('Ana', $user->name);
		self::assertSame(['name' => 'Ana'], $db->fetchRow('SELECT name FROM users WHERE id = 1'));
	}

	public function testArrayPatchReconcilesBothObjectsOnlyAfterSuccessfulRetry(): void
	{
		[$db, $users] = $this->fixture();
		$session = $db->database->session();
		$writesByCommit = [];
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$writesByCommit): void {
			$writesByCommit[] = count($outcomes);
		});
		$query = $session->query($users)->to(stdClass::class)->writable($session);
		$first = $query->fetchOne(1);
		$second = $query->fetchOne(1);
		$session->update(['name' => 'Marina', 'bio' => null], $users)->identity(['id' => 1]);

		$attempts = 0;
		$session->on(ReportHook::BeforeCommit, static function () use (&$attempts): void {
			if (++$attempts === 1) {
				throw new RuntimeException('Abort patch');
			}
		});

		try {
			$session->flush();
			self::fail('The patch should have rolled back.');
		} catch (RuntimeException $error) {
			self::assertSame('Abort patch', $error->getMessage());
		}
		self::assertSame(['name' => 'Ana', 'bio' => 'Math'], $db->fetchRow('SELECT name, bio FROM users'));
		foreach ([$first, $second] as $dto) {
			self::assertSame('Ana', $dto->name);
			self::assertSame('Math', $dto->bio);
		}

		$session->flush();
		self::assertSame(1, $writesByCommit[array_key_last($writesByCommit)]);
		foreach ([$first, $second] as $dto) {
			self::assertSame('Marina', $dto->name);
			self::assertNull($dto->bio);
		}
		$writesByCommit = [];
		$session->flush();
		self::assertSame(0, array_sum($writesByCommit));
	}

	public function testLaterEditsSurvivePublicationAndAreWrittenByTheNextFlush(): void
	{
		[$db, $users] = $this->fixture();
		$session = $db->database->session();
		$writesByCommit = [];
		$session->on(ReportHook::Committed, static function (array $outcomes) use (&$writesByCommit): void {
			$writesByCommit[] = count($outcomes);
		});
		$query = $session->query($users)->to(stdClass::class)->writable($session);
		$first = $query->fetchOne(1);
		$second = $query->fetchOne(1);
		$first->name = 'Marina';
		$first->bio = 'Physics';
		$session->on(ReportHook::BeforeCommit, static function () use ($first, $second, &$writesByCommit): void {
			if ($writesByCommit !== []) {
				return;
			}
			$first->name = 'Ana';
			$second->bio = 'Chemistry';
		});

		$session->flush();

		self::assertSame(['name' => 'Marina', 'bio' => 'Physics'], $db->fetchRow('SELECT name, bio FROM users'));
		self::assertSame('Ana', $first->name);
		self::assertSame('Marina', $second->name);
		self::assertSame('Chemistry', $second->bio);
		$report = $session->getLastReconciliation();
		self::assertTrue($report->isIncomplete());
		self::assertTrue($report->hasIssueFor($first, 'name', ReconciliationIssueKind::LateLocalEdit));
		self::assertFalse($report->hasIssueFor($first, 'bio'));
		self::assertCount(1, $report->issuesFor($second));
		self::assertTrue($report->hasIssueFor($second, 'bio', ReconciliationIssueKind::LateLocalEdit));
		$session->flush();
		self::assertTrue($session->getLastReconciliation()->isComplete());
		self::assertSame(1, $writesByCommit[array_key_last($writesByCommit)]);
		self::assertSame(['name' => 'Ana', 'bio' => 'Chemistry'], $db->fetchRow('SELECT name, bio FROM users'));
		self::assertSame('Ana', $second->name);
		self::assertSame('Chemistry', $first->bio);
		$writesByCommit = [];
		$session->flush();
		self::assertSame(0, array_sum($writesByCommit));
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
