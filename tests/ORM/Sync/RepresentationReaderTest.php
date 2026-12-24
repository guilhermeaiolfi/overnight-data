<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Sync;

use ArrayIterator;
use DateTimeImmutable;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\Attribute\Hidden;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapper\MapperInterface;
use ON\Data\Mapper\Mapping;
use ON\Data\Mapper\MappingBranch;
use ON\Data\Mapper\MappingOptions;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Representation\Sync\RepresentationReader;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use stdClass;
use UnexpectedValueException;

final class RepresentationReaderTest extends TestCase
{
	private ?Registry $registry = null;

	public function testReadsFieldValues(): void
	{
		$row = new stdClass();
		$row->name = 'A1';

		self::assertSame('A1', $this->reader()->readPath($row, 'name'));

		$dto = new PublicPropertyUser();
		$dto->name = 'A1';

		self::assertSame('A1', $this->reader()->readPath($dto, 'name'));

		$row->name = null;

		self::assertNull($this->reader()->readPath($row, 'name'));
	}

	public function testReadsNestedPath(): void
	{
		$row = new stdClass();
		$row->author = new stdClass();
		$row->author->name = 'Ada';

		self::assertSame('Ada', $this->reader()->readPath($row, 'author.name'));

		$post = new PublicPropertyPost();
		$post->author = new PublicPropertyUser();
		$post->author->name = 'Ada';

		self::assertSame('Ada', $this->reader()->readPath($post, 'author.name'));

		$row = new stdClass();
		$row->posts = [];
		$row->posts[0] = new stdClass();
		$row->posts[0]->title = 'Hello';

		self::assertSame(
			'Hello',
			$this->reader()->readPath($row, 'posts.0.title')
		);
	}

	public function testMapperHidesPropertiesAndResolvesRenamedNestedPaths(): void
	{
		$author = new class () extends stdClass {
			#[MapTo('name')]
			public $displayName = 'Ada';

			#[Hidden]
			public string $email = 'ada@example.test';
		};
		$post = new stdClass();
		$post->author = $author;

		$reader = $this->reader();

		self::assertSame($author, $reader->readPath($post, 'author'));
		self::assertSame('Ada', $reader->readPath($post, 'author.name'));
		self::assertSame(
			['author' => $author, 'author.name' => 'Ada'],
			$reader->readFields($post, ['author', 'author.name', 'author.displayName', 'author.email'])
		);
	}

	public function testDynamicPropertiesAreReadFromEachInstance(): void
	{
		$source = new class () extends stdClass {};
		$reader = $this->reader();
		self::assertSame([], $reader->readFields($source, ['name']));

		$other = clone $source;
		$other->name = 'Ada';

		self::assertSame('Ada', $reader->readPath($other, 'name'));
		self::assertSame([], $reader->readFields($source, ['name']));

		$third = new class () extends stdClass {
			public string $title = 'Developer';
		};
		$fourth = clone $third;
		$third->name = 'Grace';

		self::assertSame('Grace', $reader->readPath($third, 'name'));
		self::assertSame([], $reader->readFields($fourth, ['name']));
	}

	public function testReaderMapsEachObjectOnceAndUsesTheConfiguredGateway(): void
	{
		$default = Mapping::getDefaultGateway();
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(ReaderBagMapper::class);
		$reader = new RepresentationReader($gateway);
		$author = (object) ['displayName' => 'Ada'];
		$author->self = $author;
		$author->profile = new stdClass();
		$post = (object) ['author' => $author, 'editor' => $author];
		$otherPost = (object) ['author' => $author];

		self::assertSame('Ada', $reader->readPath($post, 'author.name'));
		self::assertSame('Ada', $reader->readPath($post, 'editor.self.name'));
		self::assertSame($author, $reader->readPath($post, 'author.self'));
		self::assertSame('Ada', $reader->readPath($otherPost, 'author.name'));
		self::assertSame(['name' => 'Ada'], $reader->readFields($author, ['name', 'missing']));
		$mapper = $gateway->getMapperManager()->getMapper(ReaderBagMapper::class);
		self::assertInstanceOf(ReaderBagMapper::class, $mapper);
		self::assertSame(1, $mapper->reads);

		$author->displayName = 'Grace';
		self::assertSame('Ada', $reader->readPath($post, 'author.name'));
		self::assertSame('Grace', (new RepresentationReader($gateway))->readPath($post, 'author.name'));
		self::assertSame(2, $mapper->reads);
		self::assertSame($default, Mapping::getDefaultGateway());
		self::assertSame([], $this->reader()->readFields($post, ['author.name']));
	}

	public function testReaderWithoutGatewayUsesTheCurrentDefault(): void
	{
		$default = Mapping::getDefaultGateway();
		$source = (object) ['displayName' => 'Ada', 'self' => null];
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(ReaderBagMapper::class);

		Mapping::setDefaultGateway($gateway);

		try {
			$reader = new RepresentationReader();
			self::assertSame('Ada', $reader->readPath($source, 'name'));
		} finally {
			Mapping::setDefaultGateway($default);
		}

		self::assertSame('Ada', $reader->readPath(clone $source, 'name'));
		self::assertSame([], (new RepresentationReader())->readFields($source, ['name']));
	}

	public function testReadFieldsDistinguishesPresentNullMissingAndInvalidPaths(): void
	{
		$row = new stdClass();
		$row->author = new stdClass();
		$row->author->name = null;

		self::assertSame(
			['author.name' => null],
			$this->reader()->readFields($row, ['author.name', 'author.email', 'author.name'])
		);

		$row->author = 'Ada';
		self::assertSame([], $this->reader()->readFields($row, ['author.name'], throwOnInvalid: false));

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('author.name');
		$this->reader()->readFields($row, ['author.name'], throwOnInvalid: true);
	}

	public function testReadPathPreservesLiteralDottedPropertyPrecedenceAndArrayPathRules(): void
	{
		$row = new stdClass();
		$row->{'author.name'} = 'Literal';
		$row->author = ['name' => 'Nested'];

		self::assertSame('Literal', $this->reader()->readPath($row, 'author.name'));

		$row = new stdClass();
		$row->posts = [new stdClass()];
		$row->posts[0]->title = 'Hello';
		self::assertSame(
			['posts.0.title' => 'Hello'],
			$this->reader()->readFields($row, ['posts.0.title', 'posts.first.title', 'posts.1.title'], throwOnInvalid: false)
		);

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('not an array offset');
		$this->reader()->readPath($row, 'posts.first.title');
	}

	public function testRejectsMissingPathSegment(): void
	{
		$this->expectException(SyncException::class);
		$this->expectExceptionMessage("segment 'name' is missing");

		$this->reader()->readPath(new stdClass(), 'name');
	}

	public function testRejectsMissingNestedPathSegment(): void
	{
		$row = new stdClass();
		$row->author = new stdClass();

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('author.name');

		$this->reader()->readPath($row, 'author.name');
	}

	public function testRejectsIntermediateNonObjectPathSegment(): void
	{
		$row = new stdClass();
		$row->author = 'Ada';

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('author.name');

		$this->reader()->readPath($row, 'author.name');
	}

	public function testReadsManyRelationItems(): void
	{
		$item = new stdClass();
		$representation = $this->representation(['posts' => new ArrayIterator([$item])]);

		self::assertSame([$item], $this->reader()->readItems($representation, $this->postsRelationSchema(), $this->syncError(...)));
	}

	public function testTreatsNullManyRelationAsEmptyList(): void
	{
		$representation = $this->representation(['posts' => null]);

		self::assertSame([], $this->reader()->readItems($representation, $this->postsRelationSchema(), $this->syncError(...)));
	}

	public function testRejectsNonIterableManyRelationValue(): void
	{
		$representation = $this->representation(['posts' => 'bad']);

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('posts');
		$this->expectExceptionMessage('iterable');

		$this->reader()->readItems($representation, $this->postsRelationSchema(), $this->syncError(...));
	}

	public function testRejectsNonObjectManyRelationItem(): void
	{
		$representation = $this->representation(['posts' => ['bad']]);

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('posts');
		$this->expectExceptionMessage('only contain objects');

		$this->reader()->readItems($representation, $this->postsRelationSchema(), $this->syncError(...));
	}

	public function testReadsSingleRelationTargetAndRelatedObjects(): void
	{
		$target = new stdClass();
		$representation = $this->representation(['profile' => $target]);

		self::assertSame($target, $this->reader()->readTarget($representation, $this->profileRelationSchema(), $this->syncError(...)));
		self::assertSame([$target], $this->reader()->readRelatedObjects($representation, $this->profileRelationSchema(), $this->syncError(...)));

		$empty = $this->representation(['profile' => null]);
		self::assertSame([], $this->reader()->readRelatedObjects($empty, $this->profileRelationSchema(), $this->syncError(...)));
	}

	public function testRelationTargetPreservesLiveObjectIdentityOnDto(): void
	{
		$target = new PublicPropertyUser();
		$target->name = 'Ada';
		$dto = new PublicPropertyUserWithProfile();
		$dto->profile = $target;

		self::assertSame(
			$target,
			$this->reader()->readTarget($dto, $this->profileRelationSchema(), $this->syncError(...))
		);
	}

	public function testHiddenRelationsThrowMissingSyncException(): void
	{
		$representation = new class () {
			#[Hidden]
			public string $name = 'Owner';

			#[Hidden]
			public stdClass $profile;

			#[Hidden]
			public array $posts;
		};
		$representation->profile = new stdClass();
		$representation->posts = [new stdClass()];

		$reader = $this->reader();
		self::assertSame([], $reader->readFields($representation, ['name']));

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage("segment 'profile' is missing");
		$reader->readTarget($representation, $this->profileRelationSchema(), $this->syncError(...));
	}

	public function testMapperResolvesRenamedRelationPathSegments(): void
	{
		$container = new class (new stdClass()) {
			public function __construct(#[MapTo('profile')] public stdClass $details)
			{
			}
		};
		$representation = $this->representation(['relations' => $container]);
		$schema = new RepresentationRelationSchema('relations.profile', $this->users(), 'profile', $this->profileSchema());

		self::assertSame($container->details, $this->reader()->readTarget($representation, $schema, $this->syncError(...)));
	}

	public function testScalarAndRelationReadsKeepLiveValuesInACyclicGraph(): void
	{
		$dto = new class () {
			public string $name = 'Owner';
			public stdClass $profile;
			/** @var list<PublicPropertyPost|stdClass> */
			public array $posts;
			public DateTimeImmutable $date;
			public ExampleStatus $status = ExampleStatus::Ready;
		};
		$profile = (object) ['owner' => $dto];
		$profile->self = $profile;
		$dto->profile = $profile;
		$dto->posts = [$profile, new PublicPropertyPost()];
		$dto->date = new DateTimeImmutable();

		$reader = $this->reader();
		self::assertSame('Owner', $reader->readPath($dto, 'profile.self.owner.name'));
		self::assertSame($dto->posts, $reader->readPath($dto, 'posts'));
		self::assertSame($dto->date, $reader->readPath($dto, 'date'));
		self::assertSame(ExampleStatus::Ready, $reader->readPath($dto, 'status'));
		self::assertSame($profile, $reader->readTarget($dto, $this->profileRelationSchema(), $this->syncError(...)));
		self::assertSame($dto->posts, $reader->readItems($dto, $this->postsRelationSchema(), $this->syncError(...)));
	}

	public function testTreatsNullSingleRelationAsNull(): void
	{
		$representation = $this->representation(['profile' => null]);

		self::assertNull($this->reader()->readTarget($representation, $this->profileRelationSchema(), $this->syncError(...)));
	}

	public function testRejectsInvalidSingleRelationTarget(): void
	{
		$schema = $this->profileRelationSchema();

		foreach ([
			['profile' => 123],
			['profile' => []],
			['profile' => ['bad']],
		] as $values) {
			try {
				$this->reader()->readTarget($this->representation($values), $schema, $this->syncError(...));
				self::fail('Expected SyncException for invalid single relation target.');
			} catch (SyncException $exception) {
				self::assertStringContainsString('profile', $exception->getMessage());
				self::assertStringContainsString('object value or null', $exception->getMessage());
			}
		}
	}

	public function testDoesNotMutateRepresentation(): void
	{
		$row = new stdClass();
		$row->name = 'Ada';
		$before = clone $row;

		$this->reader()->readPath($row, 'name');

		self::assertEquals($before, $row);
	}

	public function testCallerCanTransformRelationErrorForGraphAdoption(): void
	{
		$representation = $this->representation(['posts' => 'bad']);

		$this->expectException(UnexpectedValueException::class);
		$this->expectExceptionMessage('posts');
		$this->expectExceptionMessage('iterable');
		$this->expectExceptionMessage('during graph adoption');

		$this->reader()->readItems($representation, $this->postsRelationSchema(), $this->adoptionError(...));
	}

	/** @param array<string, mixed> $properties */
	private function representation(array $properties): stdClass
	{
		return (object) $properties;
	}

	private function registry(): Registry
	{
		if ($this->registry !== null) {
			return $this->registry;
		}

		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id')
			->field('id', 'int')->end()->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id');
		$definitions->collection('posts')->primaryKey('id')
			->field('id', 'int')->end()->field('user_id', 'int')->end()->field('title', 'string');
		$definitions->collection('profiles')->primaryKey('id')
			->field('id', 'int')->end()->field('user_id', 'int')->end()->field('label', 'string');

		return $this->registry = $definitions->build();
	}

	private function users(): CollectionInterface
	{
		return $this->registry()->getCollection('users');
	}

	private function postSchema(): RepresentationSchema
	{
		$posts = $this->registry()->getCollection('posts');
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));

		return $schema;
	}

	private function profileSchema(): RepresentationSchema
	{
		$profiles = $this->registry()->getCollection('profiles');
		$schema = new RepresentationSchema($profiles);
		$schema->addField(new RepresentationFieldSchema('label', $profiles, 'label'));

		return $schema;
	}

	private function reader(): RepresentationReader
	{
		return new RepresentationReader();
	}

	/**
	 * @param non-empty-string $message
	 */
	private function syncError(string $message): SyncException
	{
		return new SyncException($message);
	}

	/**
	 * @param non-empty-string $message
	 */
	private function adoptionError(string $message): UnexpectedValueException
	{
		return new UnexpectedValueException(rtrim($message, '.') . ' during graph adoption.');
	}

	private function postsRelationSchema(): RepresentationRelationSchema
	{
		return new RepresentationRelationSchema(
			'posts',
			$this->users(),
			'posts',
			$this->postSchema()
		);
	}

	private function profileRelationSchema(): RepresentationRelationSchema
	{
		return new RepresentationRelationSchema(
			'profile',
			$this->users(),
			'profile',
			$this->profileSchema()
		);
	}
}

final class PublicPropertyUser
{
	public ?string $name = null;
}

final class PublicPropertyUserWithProfile
{
	public ?string $name = null;
	public ?PublicPropertyUser $profile = null;
}

final class PublicPropertyPost
{
	public PublicPropertyUser $author;
}

enum ExampleStatus: string
{
	case Ready = 'ready';
}

final class ReaderBagMapper implements MapperInterface
{
	public int $reads = 0;

	public static function canMap(mixed $source, MappingOptions $options): bool
	{
		return $source instanceof stdClass && isset($source->displayName);
	}

	public function map(MappingBranch $context): mixed
	{
		/** @var stdClass $source */
		$source = $context->getSource();
		++$this->reads;
		$context->write('name', $source->displayName);
		$context->write('self', $source->self);

		return $context->getResult();
	}
}
