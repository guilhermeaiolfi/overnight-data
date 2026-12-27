<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use DomainException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\Attribute\MapFrom;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapper\MapperInterface;
use ON\Data\Mapper\MappingBranch;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\MappingOptions;
use ON\Data\Mapper\Writer\WriterInterface;
use ON\Data\Mapper\Writer\WriterStateInterface;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Execution\PostCommitException;
use ON\Data\ORM\Hook\SyncHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Reconciliation\ReadonlyConflict;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RelationLoadKnowledge;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;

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

	public function testRefreshUsesDeclaredAliasesOnStdClassSubclasses(): void
	{
		$dto = new class () extends stdClass {
			#[MapTo('manager')]
			public string $label = '2';
		};
		[$database, $session, $schema] = $this->fixture($dto);
		$session->update(['id' => 1, 'manager_id' => 3], $schema->getCollection());
		$session->flush();
		self::assertSame(['label' => '3'], get_object_vars($dto));
		$session->flush();
		self::assertSame(['manager_id' => 3], $database->fetchOne('SELECT manager_id FROM people'));
	}

	public function testRejectsAnUnreachableOutputBeforeUpdatingTheWrongProperty(): void
	{
		$dto = new class () {
			#[MapTo('manager')]
			public string $label = '2';

			#[MapFrom('label')]
			public string $other = 'unchanged';
		};
		[$database, $session, $schema] = $this->fixture($dto);
		$session->update(['id' => 1, 'manager_id' => 3], $schema->getCollection());

		try {
			$session->flush();
			self::fail('Expected an unreachable property error.');
		} catch (SyncException $error) {
			self::assertStringContainsString("MapFrom('manager')", $error->getMessage());
		}
		self::assertSame('2', $dto->label);
		self::assertSame('unchanged', $dto->other);
		self::assertSame(['manager_id' => 2], $database->fetchOne('SELECT manager_id FROM people'));
	}

	public function testPairedAliasesUpdateTheCorrectPropertyEvenWhenAnotherInputShadowsIt(): void
	{
		$dto = new class () {
			#[MapFrom('manager'), MapTo('manager')]
			public string $label = '2';

			#[MapFrom('label')]
			public string $other = 'unchanged';
		};
		[, $session, $schema] = $this->fixture($dto);
		$session->update(['id' => 1, 'manager_id' => 3], $schema->getCollection());
		self::assertTrue($session->flush());
		self::assertSame('3', $dto->label);
		self::assertSame('unchanged', $dto->other);
	}

	public function testRefreshPreservesSiblingsInsideAnAliasedArrayGroup(): void
	{
		$dto = new class () {
			#[MapFrom('input'), MapTo('details')]
			public array $data = ['manager_id' => 2, 'other' => 'unchanged'];
		};
		[, $session, $schema] = $this->fixture($dto, group: new ObjectSelection('details', 'manager_id'));
		$session->update(['id' => 1, 'manager_id' => 3], $schema->getCollection());
		self::assertTrue($session->flush());
		self::assertSame(['manager_id' => 3, 'other' => 'unchanged'], $dto->data);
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

	public function testAbsentReadonlyGroupKeyDoesNotPreventAnIndependentUpdate(): void
	{
		$dto = new class ([]) {
			public function __construct(public readonly array $details)
			{
			}
		};
		[$database, $session, $schema] = $this->fixture($dto, group: new ObjectSelection('details', 'manager_id'));
		$session->update(['id' => 1, 'manager_id' => 3], $schema->getCollection());
		$session->flush();
		self::assertSame([], $dto->details);
		self::assertSame(['manager_id' => 3], $database->fetchOne('SELECT manager_id FROM people'));
	}

	public function testCustomWriterRefreshesPrivateGroupsOnceAndPreservesSiblings(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(DetailsMapper::class)->prepend(DetailsWriter::class);
		$dto = new PersonWithDetails();
		[$database, $session, $schema] = $this->fixture($dto, group: new ObjectSelection('details', 'manager_id'), gateway: $gateway);
		$session->update(['id' => 1, 'manager_id' => 3], $schema->getCollection());
		$session->flush();
		$session->flush();
		self::assertSame(['manager_id' => 3, 'other' => 'keep'], $dto->details());
		self::assertSame(1, $dto->writes);
		self::assertSame(['manager_id' => 3], $database->fetchOne('SELECT manager_id FROM people'));
	}

	public function testCustomWriterFailureReportsThatTheDatabaseAlreadyCommitted(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(DetailsMapper::class)->prepend(DetailsWriter::class);
		$dto = new PersonWithDetails();
		[$database, $session, $schema] = $this->fixture($dto, group: new ObjectSelection('details', 'manager_id'), gateway: $gateway);
		$session->update(['id' => 1, 'manager_id' => 9], $schema->getCollection());

		try {
			$session->flush();
			self::fail('Expected the custom writer to reject the confirmed value.');
		} catch (PostCommitException $error) {
			self::assertFalse($error->reconciled);
			self::assertStringContainsString('Database commit confirmed', $error->getMessage());
			self::assertSame('Unsupported manager', $error->getPrevious()?->getMessage());
		}
		self::assertSame(2, $dto->details()['manager_id']);
		self::assertSame(['manager_id' => 9], $database->fetchOne('SELECT manager_id FROM people'));
	}

	public function testReadonlyArrayGroupChecksItsValueBeforeCommit(): void
	{
		$dto = new class () {
			#[MapTo('details')]
			public readonly array $data;

			public function __construct()
			{
				$this->data = ['manager_id' => 2];
			}
		};
		[$db, $session, $schema] = $this->fixture($dto, group: new ObjectSelection('details', 'manager_id'));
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

	public function testReconcilesMapToToManyRelationWhenForeignKeyMoves(): void
	{
		[$database, $session, $users, $posts] = $this->relationFixture();
		$postsRel = $users->getRelation('posts');

		$first = new class () {
			public int $id = 1;

			#[MapTo('posts')]
			public array $articles = [];
		};
		$second = new class () {
			public int $id = 2;

			#[MapTo('posts')]
			public array $articles = [];
		};
		$firstRec = $session->load($users, ['id' => 1], $first);
		$secondRec = $session->load($users, ['id' => 2], $second);
		$first->articles = $session->loadRelation($postsRel, [1], $first);
		$second->articles = $session->loadRelation($postsRel, [2], $second);
		self::assertCount(1, $first->articles);
		self::assertCount(0, $second->articles);
		$movedPost = $first->articles[0];

		$session->update(['id' => 10, 'user_id' => 2], $posts);
		self::assertTrue($session->flush());
		self::assertTrue($session->lastReconciliation()->isComplete());

		self::assertSame([], $first->articles);
		self::assertFalse(property_exists($first, 'posts'));
		self::assertSame([], $session->representations->trackedOf($first)?->relationBaselines['posts']['members']);
		self::assertTrue($firstRec->has('posts', $first));
		self::assertSame([], $firstRec->get('posts', $first));

		self::assertSame([$movedPost], $second->articles);
		self::assertFalse(property_exists($second, 'posts'));
		self::assertSame([$movedPost], $session->representations->trackedOf($second)?->relationBaselines['posts']['members']);
		self::assertTrue($secondRec->has('posts', $second));
		self::assertSame([$movedPost], $secondRec->get('posts', $second));

		// A follow-up flush must not emit phantom unlinks or updates.
		$writes = $database->fetchOne('SELECT total_changes() AS writes');
		self::assertTrue($session->flush());
		self::assertSame($writes, $database->fetchOne('SELECT total_changes() AS writes'));
	}

	public function testReportsIssueForReadonlyMapToToManyRelation(): void
	{
		[, $session, $users, $posts] = $this->relationFixture();
		$postsRel = $users->getRelation('posts');

		$loaded = $session->loadRelation($postsRel, [1]);
		$owner = new class ($loaded) {
			public int $id = 1;

			public function __construct(
				#[MapTo('posts')]
				public readonly array $articles,
			) {
			}
		};
		$session->load($users, ['id' => 1], $owner);
		$session->loadRelation($postsRel, [1], $owner);

		$session->update(['id' => 10, 'user_id' => 2], $posts);
		self::assertTrue($session->flush());
		self::assertFalse($session->lastReconciliation()->isComplete());
		self::assertTrue($session->lastReconciliation()->hasIssueFor($owner, 'posts', ReconciliationIssueKind::ReadOnlyProperty));
		self::assertSame($loaded, $owner->articles);
		self::assertFalse(property_exists($owner, 'posts'));
		self::assertSame(RelationLoadKnowledge::Partial, $session->representations->trackedOf($owner)?->relationBaselines['posts']['coverage']);
	}

	public function testReconcilesSingularMapToRelationAndReportsNonNullableFailure(): void
	{
		[, $session, $users, , $profiles] = $this->relationFixture();
		$profileRel = $users->getRelation('profile');

		$nullableOwner = new class () {
			public int $id = 1;

			#[MapTo('profile')]
			public mixed $details = null;
		};
		$nonNullableOwner = new class () {
			public int $id = 1;

			#[MapTo('profile')]
			public object $details;
		};

		$session->load($users, ['id' => 1], $nullableOwner);
		$session->load($users, ['id' => 1], $nonNullableOwner);
		$profile = $session->loadRelation($profileRel, [1], $nullableOwner)[0];
		$session->loadRelation($profileRel, [1], $nonNullableOwner);
		$nullableOwner->details = $profile;
		$nonNullableOwner->details = $profile;

		$session->update(['id' => 20, 'user_id' => 2], $profiles);
		self::assertTrue($session->flush());

		self::assertNull($nullableOwner->details);
		self::assertFalse(property_exists($nullableOwner, 'profile'));
		self::assertSame([], $session->representations->trackedOf($nullableOwner)?->relationBaselines['profile']['members']);

		self::assertSame($profile, $nonNullableOwner->details);
		self::assertFalse(property_exists($nonNullableOwner, 'profile'));
		self::assertTrue($session->lastReconciliation()->hasIssueFor($nonNullableOwner, 'profile', ReconciliationIssueKind::NonNullableProperty));
	}

	public function testReconcilerReusesNonIgnoredMapToChildDtoThroughProjectionsOf(): void
	{
		[, $session, $users, $posts] = $this->relationFixture();
		$postSchema = new RepresentationSchema($posts, ['id', 'title']);
		$userSchema = new RepresentationSchema($users, ['id', 'posts' => ['id', 'title']]);

		$user = new class () {
			public int $id = 2;

			#[MapTo('posts')]
			public array $articles = [];
		};
		$session->load($users, ['id' => 2], $user, $userSchema);
		$session->loadRelation($users->getRelation('posts'), [2], $user);

		$ignoredChild = new class () {
			public int $id = 10;

			#[MapTo('title')]
			public string $headline = 'Hello';
		};
		$eligibleChild = new class () {
			public int $id = 10;

			#[MapTo('title')]
			public string $headline = 'Hello';
		};
		$session->adopt($ignoredChild, $postSchema);
		$session->ignore($ignoredChild);
		$session->adopt($eligibleChild, $postSchema);

		$session->update(['id' => 10, 'user_id' => 2], $posts);
		self::assertTrue($session->flush());
		self::assertTrue($session->lastReconciliation()->isComplete());
		self::assertSame([$eligibleChild], $user->articles);
		self::assertSame([$session->representations->recordOf($eligibleChild)], $session->representations->trackedOf($user)?->relationBaselines['posts']['members']);
	}

	/** @return array{Database, Session, CollectionInterface, CollectionInterface, CollectionInterface} */
	private function relationFixture(): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id');
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('user_id', 'int')->nullable(true);
		$posts->field('title', 'string');
		$profiles = $definitions->collection('profiles')->primaryKey('id');
		$profiles->field('id', 'int');
		$profiles->field('user_id', 'int')->nullable(true);
		$registry = $definitions->build();

		$database = Database::fromPdo(new PDO('sqlite::memory:'));
		$database->sql('CREATE TABLE users (id INTEGER PRIMARY KEY)');
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
		$database->sql('CREATE TABLE profiles (id INTEGER PRIMARY KEY, user_id INTEGER)');
		$database->sql('INSERT INTO users VALUES (1), (2)');
		$database->sql("INSERT INTO posts VALUES (10, 1, 'Hello')");
		$database->sql('INSERT INTO profiles VALUES (20, 1)');

		return [
			$database,
			new Session($database, $registry),
			$registry->getCollection('users'),
			$registry->getCollection('posts'),
			$registry->getCollection('profiles'),
		];
	}

	/** @return array{Database, Session, RepresentationSchema} */
	private function fixture(object $dto, string $fieldType = 'int', ?ObjectSelection $group = null, ?ConversionGateway $gateway = null): array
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
		$session = new Session($database, $registry, gateway: $gateway);
		$schema = new RepresentationSchema($people);
		if ($group !== null) {
			$schema->addSelection($group);
		} else {
			$schema->addField(new FieldNode('manager', $people, 'manager_id'));
		}
		$session->load($people, ['id' => 1, 'manager_id' => 2]);
		$session->adopt($dto, $schema, 1);

		return [$database, $session, $schema];
	}
}

final class PersonWithDetails implements WriterStateInterface
{
	public int $writes = 0;
	private array $data = ['manager_id' => 2, 'other' => 'keep'];

	public function details(): array
	{
		return $this->data;
	}

	public function updateDetails(array $data): void
	{
		if ($data['manager_id'] === 9) {
			throw new DomainException('Unsupported manager');
		}
		$this->writes++;
		$this->data = $data;
	}
}

final class DetailsMapper implements MapperInterface
{
	public static function canMap(mixed $source, MappingOptions $options): bool
	{
		return $source instanceof PersonWithDetails;
	}

	public function map(MappingBranch $context): mixed
	{
		$context->write('details', $context->getSource()->details());

		return $context->getResult();
	}
}

final class DetailsWriter implements WriterInterface
{
	public static function canWrite(mixed $target, MappingOptions $options): bool
	{
		return $target instanceof PersonWithDetails;
	}

	public function createState(MappingNode $node): WriterStateInterface
	{
		return $node->getTarget();
	}

	public function write(WriterStateInterface $state, string|int $name, mixed $value, MappingNode $node): void
	{
		if ($state instanceof PersonWithDetails && $name === 'details') {
			$state->updateDetails($value);
		}
	}

	public function getResult(WriterStateInterface $state, MappingNode $node): mixed
	{
		return $state;
	}
}
