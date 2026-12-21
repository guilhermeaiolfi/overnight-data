<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use Closure;
use ON\Data\ORM\Exception\PostCommitPublicationException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\History\FlushHistory;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\FlushDraft;
use ON\Data\ORM\Persistence\FlushPlanTransformerInterface;
use ON\Data\ORM\Persistence\TransactionalCommandExecutorInterface;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Session;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class ScalarReconciliationTest extends TestCase
{
	use OrmFixture;

	public function testSuppressedAndUnappliedInsertsRetainWorkWithoutPublishingIdentity(): void
	{
		$executor = new RecordingCommandExecutor(results: [
			new CommandResult(0, ['id' => 98]),
			new CommandResult(1, ['id' => 99]),
		]);
		$session = new Session($executor);
		$users = $this->users();
		$schema = RepresentationSchema::forPrimaryKey($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$dto = $this->representation(['name' => 'Ada']);
		$session->create($dto, $schema);
		$skip = new class () implements FlushPlanTransformerInterface {
			public bool $remove = true;

			public function transform(FlushDraft $draft): void
			{
				foreach ($draft as $id => $effect) {
					if ($this->remove) {
						$draft->remove($id);
					} else {
						$draft->replace($id, $effect->expect(ExpectedAffectedRows::zeroOrOne()));
					}
				}
			}
		};

		self::assertSame([], $session->flush(transformer: $skip)->getExecutedWrites());
		self::assertFalse(isset($dto->id));
		$skip->remove = false;
		$skipped = $session->flush(transformer: $skip)->getExecutedWrites();
		self::assertCount(1, $skipped);
		self::assertFalse($skipped[0]->wasApplied());
		self::assertFalse(isset($dto->id));

		self::assertCount(1, $session->flush()->getExecutedWrites());
		self::assertSame(99, $dto->id);
		self::assertSame([], $session->flush()->getExecutedWrites());
	}

	public function testUsesDestinationTypeAndRecognizesLaterTypedEdit(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$dto = new class () {
			public string $manager = '2';
		};
		[$record, $state] = $this->trackField($session, $dto, 'manager', 'manager_id', 2, '2');
		$record->setValue('manager_id', 3);

		$session->flush();

		self::assertSame('3', $dto->manager);
		self::assertSame('3', $state->getBaseline('manager'));
		self::assertSame([], $session->flush()->getExecutedWrites());
		$dto->manager = '2';
		self::assertCount(1, $session->flush()->getExecutedWrites());
	}

	#[DataProvider('impossibleAssignments')]
	public function testRejectsImpossibleAssignmentInsideTransaction(object $dto, mixed $replacement, string $message): void
	{
		$executor = new class () implements TransactionalCommandExecutorInterface {
			public bool $committed = false;

			public function execute(CommandInterface $command): CommandResult
			{
				return new CommandResult(1);
			}

			public function isInTransaction(): ?bool
			{
				return null;
			}

			public function transaction(callable $callback): mixed
			{
				$result = $callback();
				$this->committed = true;

				return $result;
			}
		};
		$session = new Session($executor);
		[$record, $state] = $this->trackField($session, $dto, 'manager', 'manager_id', 2, 2);
		$record->setValue('manager_id', $replacement);

		try {
			$session->flush();
			self::fail('Expected destination assignment to fail.');
		} catch (SyncException $failure) {
			self::assertStringContainsString($message, $failure->getMessage());
		}

		self::assertFalse($executor->committed);
		self::assertSame(2, $dto->manager);
		self::assertSame(2, $state->getBaseline('manager'));
		self::assertTrue($record->isDirty());
	}

	public static function impossibleAssignments(): iterable
	{
		yield 'readonly' => [new class (2) {
			public function __construct(public readonly int $manager)
			{
			}
		}, 3, 'readonly'];
		yield 'incompatible type' => [new class () {
			public int $manager = 2;
		}, 'incompatible', 'type int'];
	}

	public function testReportsPublicationFailureWithCommittedResultAndHistory(): void
	{
		$dto = $this->representation(['profile' => $this->representation(['name' => 'Ada'])]);
		$beforePublication = static function () use ($dto): void {
			$dto->profile = new class ('Ada') {
				public function __construct(public readonly string $name)
				{
				}
			};
		};
		$executor = new class ($beforePublication) implements TransactionalCommandExecutorInterface {
			public function __construct(private readonly Closure $onCommit)
			{
			}

			public function execute(CommandInterface $command): CommandResult
			{
				return new CommandResult(1);
			}

			public function isInTransaction(): ?bool
			{
				return null;
			}

			public function transaction(callable $callback): mixed
			{
				$result = $callback();
				($this->onCommit)();

				return $result;
			}
		};
		$history = new FlushHistory();
		$session = new Session($executor, observer: $history);
		[$record] = $this->trackField($session, $dto, 'profile.name', 'name', 'Ada', 'Ada');
		$record->setValue('name', 'Grace');

		try {
			$session->flush();
			self::fail('Expected destination publication to fail.');
		} catch (PostCommitPublicationException $failure) {
			self::assertCount(1, $failure->result->getExecutedWrites());
			self::assertInstanceOf(SyncException::class, $failure->getPrevious());
		}

		self::assertCount(1, $history);
		self::assertTrue($record->isClean());
		self::assertSame('Grace', $record->getValue('name'));
		self::assertSame('Ada', $dto->profile->name);
		self::assertSame([], $session->flush()->getExecutedWrites());
	}

	/** @return array{RecordState, RepresentationState} */
	private function trackField(Session $session, object $dto, string $path, string $field, mixed $value, mixed $baseline): array
	{
		$users = $this->users();
		$record = RecordState::clean($users->getKey(1), ['id' => 1, $field => $value]);
		$session->getRecords()->add($record);
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema($path, $users, $field));
		$state = $session->adopt($dto, RepresentationState::fromRecords($schema, ['' => $record], [$path => $baseline]));

		return [$record, $state];
	}
}
