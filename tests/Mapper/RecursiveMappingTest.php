<?php

declare(strict_types=1);

namespace Tests\ON\Data\Mapper;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\Attribute\MapCollection;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Exception\MappingException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Mapper\ArrayMapperOptions;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\Metadata\MapCollectionAttributeExtractor;
use ON\Data\Mapper\Metadata\PhpDocListItemTypeExtractor;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Fixture\AuthorDto;
use Tests\ON\Data\Fixture\ParentAwareWriter;
use Tests\ON\Data\Fixture\PostDto;
use Tests\ON\Data\Fixture\ReadonlyPromotedAuthorDto;
use Tests\ON\Data\Fixture\ReadonlyPromotedPostDto;
use Tests\ON\Data\Fixture\RecordingArrayMapper;
use Tests\ON\Data\Fixture\RecursiveNode;
use Tests\ON\Data\Fixture\RuntimeInvariantWriter;
use Tests\ON\Data\Fixture\ScalarRelationPostDto;
use Tests\ON\Data\Fixture\SourceAuthorDto;
use Tests\ON\Data\Fixture\SourcePostNestedDto;
use Tests\ON\Data\Fixture\SpyArrayMapper;
use Tests\ON\Data\Fixture\TargetAuthorDto;
use Tests\ON\Data\Fixture\TargetPostNestedDto;

final class RecursiveMappingTest extends TestCase
{
	protected function setUp(): void
	{
		ParentAwareWriter::reset();
		RecordingArrayMapper::reset();
		RuntimeInvariantWriter::reset();
	}

	public function testNestedArrayMapsToNestedDtoAndTypedList(): void
	{
		$result = map([
			'id' => 10,
			'author' => ['id' => 2, 'name' => 'Ada'],
			'authors' => [
				['id' => 3, 'name' => 'Linus'],
				['id' => 4, 'name' => 'Grace'],
			],
		])->to(PostDto::class);

		self::assertSame(10, $result->id);
		self::assertInstanceOf(AuthorDto::class, $result->author);
		self::assertSame('Ada', $result->author->name);
		self::assertCount(2, $result->authors);
		self::assertContainsOnlyInstancesOf(AuthorDto::class, $result->authors);
		self::assertSame('Grace', $result->authors[1]->name);
	}

	public function testRecursiveMappingStillWorksForNestedConstructorDtos(): void
	{
		$result = map([
			'id' => 10,
			'author' => ['id' => 2, 'name' => 'Ada'],
			'authors' => [
				['id' => 3, 'name' => 'Linus'],
				['id' => 4, 'name' => 'Grace'],
			],
		])->to(ReadonlyPromotedPostDto::class);

		self::assertSame(10, $result->id);
		self::assertInstanceOf(ReadonlyPromotedAuthorDto::class, $result->author);
		self::assertSame('Ada', $result->author->name);
		self::assertContainsOnlyInstancesOf(ReadonlyPromotedAuthorDto::class, $result->authors);
		self::assertSame('Grace', $result->authors[1]->name);
	}

	public function testMapCollectionTakesPrecedenceOverPropertyAndConstructorDocblocks(): void
	{
		$row = ['authors' => [['id' => 2, 'name' => 'Ada']]];
		$optInGateway = ConversionGateway::createDefault(listItemTypeExtractors: [
			new MapCollectionAttributeExtractor(),
			new PhpDocListItemTypeExtractor(),
		]);

		foreach ([null, $optInGateway] as $gateway) {
			$mutable = map($row, gateway: $gateway)->to(AttributedPostDto::class);
			$readonly = map($row, gateway: $gateway)->to(ReadonlyAttributedPostDto::class);

			foreach ([$mutable, $readonly] as $post) {
				self::assertCount(1, $post->authors);
				self::assertInstanceOf(AuthorDto::class, $post->authors[0]);
				self::assertSame('Ada', $post->authors[0]->name);
			}
		}
	}

	public function testCollectionItemTypeAppliesToArrayValuesInAStdClassUnion(): void
	{
		$authors = [['id' => 2, 'name' => 'Ada']];
		$bag = (object) ['primary' => $authors[0]];
		[$post, $withBag, $withoutAuthors] = map([
			['authors' => $authors, 'rawAuthors' => $authors],
			['authors' => $bag],
			['authors' => null],
		])->collection()->to(UnionAttributedPostDto::class);

		self::assertSame($bag, $withBag->authors);
		self::assertNull($withoutAuthors->authors);
		self::assertSame($authors, $post->rawAuthors);
		self::assertIsArray($post->authors);
		self::assertInstanceOf(AuthorDto::class, $post->authors[0]);
		self::assertSame('Ada', $post->authors[0]->name);
	}

	public function testOnlyIntermediatePathsReuseExistingArrayEntries(): void
	{
		$old = ['details' => ['phone' => '123', 'address' => ['city' => 'Rome', 'unit' => 2]]];
		foreach ([null, [], ['city' => 'Lima'], [1, 2]] as $value) {
			$result = map(['details.address' => $value])->to($old);
			self::assertSame(['details' => ['phone' => '123', 'address' => $value]], $result);
		}
		self::assertSame($old, map([])->to($old));
		foreach ([['details' => ['id' => 1], 'details.name' => 'Ada'], ['details.name' => 'Ada', 'details' => ['id' => 1]]] as $input) {
			$result = map($input)->to($old);
			self::assertEquals(['details' => ['name' => 'Ada', 'id' => 1]], $result);
		}
		$result = map(['details' => ['address.city' => 'Lima']])->to($old);
		self::assertSame(['details' => ['address' => ['city' => 'Lima']]], $result);
	}

	public function testDottedUpdatesReuseDefinitionAndCollectionTargets(): void
	{
		$post = map(['author' => ['id' => 1], 'authors' => [['id' => 2], ['id' => 3]]])->to(PostDto::class);
		$author = $post->author;
		$authors = $post->authors;
		map(['author.name' => 'Ada'])->args($this->postsDefinition())->to($post);
		map(['authors.1.name' => 'Grace'])->to($post);
		self::assertSame($author, $post->author);
		self::assertSame('Ada', $author->name);
		self::assertSame($authors, $post->authors);
		self::assertSame('Grace', $authors[1]->name);
		self::assertSame(3, $authors[1]->id);

		map(['authors' => [['id' => 4]]])->to($post);
		self::assertCount(1, $post->authors);
		self::assertSame(4, $post->authors[0]->id);
		self::assertNotSame($authors[0], $post->authors[0]);
	}

	public function testDottedCollectionUpdatesResolveEachItemIndependently(): void
	{
		$object = map(['authors.0.name' => 'Ada', 'authors.1.name' => 'Grace'])->to(stdClass::class);
		self::assertIsArray($object->authors);
		self::assertSame('Grace', $object->authors[1]->name);

		$post = new PostDto();
		$post->authors = [['id' => 1], 42];
		map(['authors.0.name' => 'Ada', 'authors.1.name' => 'Grace'])->to($post);
		self::assertSame(['id' => 1, 'name' => 'Ada'], $post->authors[0]);
		self::assertInstanceOf(AuthorDto::class, $post->authors[1]);
		self::assertSame('Grace', $post->authors[1]->name);

		$grace = $post->authors[1];
		$ada = new AuthorDto();
		map(['authors.0' => $ada])->shallow()->to($post);
		self::assertSame([$ada, $grace], $post->authors);
		map(['authors.0' => null])->to($post);
		self::assertSame([null, $grace], $post->authors);
	}

	public function testDottedKeysExpandByDefaultForArrayDtoAndStdClassTargets(): void
	{
		$row = [
			'id' => '10',
			'author.id' => '2',
			'author.active' => '0',
			'writer.name' => 'Guilherme',
		];

		$arrayResult = map($row)
			->from(StorageRepresentation::class)
			->args($this->postsDefinition())
			->to([]);

		$dtoResult = map($row)
			->from(StorageRepresentation::class)
			->args($this->postsDefinition())
			->to(PostDto::class);

		$stdResult = map($row)
			->from(StorageRepresentation::class)
			->args($this->postsDefinition())
			->to(stdClass::class);

		self::assertSame(['id' => 2, 'active' => false], $arrayResult['author']);
		self::assertSame('Guilherme', $arrayResult['writer']['name']);
		self::assertSame(2, $dtoResult->author->id);
		self::assertFalse($dtoResult->author->active);
		self::assertSame('Guilherme', $dtoResult->writer?->name);
		self::assertSame(2, $stdResult->author->id);
	}

	public function testArrayMapperOptionsCanDisableExpansion(): void
	{
		$result = map([
			'metadata.version' => '1.0',
		])->args(new ArrayMapperOptions(false))->to([]);

		self::assertSame(['metadata.version' => '1.0'], $result);
	}

	public function testDottedKeyCollisionsFailClearly(): void
	{
		$this->expectException(MappingException::class);
		$this->expectExceptionMessage('author');

		map([
			'author' => 'Ada',
			'author.id' => 2,
		])->to([]);
	}

	public function testRootMapperOverrideDoesNotLeakIntoNestedAutomaticSelection(): void
	{
		$result = map(['author' => (object) ['id' => 2]])
			->mapper(SpyArrayMapper::class)
			->to([]);

		self::assertSame(['author' => ['id' => 2]], $result);
	}

	public function testCycleProtectionUsesCurrentPath(): void
	{
		$source = new stdClass();
		$source->self = $source;

		$this->expectException(MappingException::class);
		$this->expectExceptionMessage("Detected object cycle at path 'self'.");

		map($source)->to([]);
	}

	public function testRecursiveArrayReferencesAreBounded(): void
	{
		$source = [];
		$source['self'] = &$source;

		$this->expectException(MappingException::class);
		$this->expectExceptionMessage('recursive array reference');

		map($source)->to([]);
	}

	public function testRecursiveListReferencesAreBoundedInCollectionMapping(): void
	{
		$source = [];
		$source[] = &$source;

		$this->expectException(MappingException::class);
		$this->expectExceptionMessage("exceeded at path '0.0.");

		map($source)->collection()->to(stdClass::class);
	}

	public function testExcessivelyDeepAcyclicBranchesAreBounded(): void
	{
		$source = ['id' => 1];
		for ($level = 0; $level < MappingNode::MAX_DEPTH; $level++) {
			$source = ['next' => (object) $source];
		}

		self::assertIsArray(map($source)->to([]));

		$this->expectException(MappingException::class);
		$this->expectExceptionMessage('Maximum mapping depth');

		map(['next' => $source])->to([]);
	}

	public function testRecursiveArrayReferencesAreBoundedInDottedKeyMerges(): void
	{
		$branch = [];
		$branch['self'] = &$branch;

		$this->expectException(MappingException::class);
		$this->expectExceptionMessage('Maximum dotted-key merge depth');

		map(['tree.self' => $branch, 'tree' => $branch])->to([]);
	}

	public function testExcessivelyDeepDottedKeysAreBounded(): void
	{
		$key = str_repeat('nested.', MappingNode::MAX_DEPTH) . 'leaf';

		$this->expectException(MappingException::class);
		$this->expectExceptionMessage('Maximum dotted-key depth');

		map([$key => true])->to([]);
	}

	public function testDottedKeyExpansionLeavesReferencedSourceBranchesIntact(): void
	{
		$nested = ['original' => true];
		$source = [
			'branch' => ['nested' => &$nested],
			'branch.nested.added' => true,
		];

		self::assertSame(
			['branch' => ['nested' => ['original' => true, 'added' => true]]],
			map($source)->shallow()->to([]),
		);
		self::assertSame(['original' => true], $nested);
	}

	public function testDottedListIndexesDetachReferencesAndPreserveLeadingZeros(): void
	{
		$first = ['id' => 11];
		$source = [
			'children' => [&$first],
			'children.0.name' => 'Ada',
			'children.00.name' => 'Grace',
		];

		self::assertSame(
			['children' => [0 => ['id' => 11, 'name' => 'Ada'], '00' => ['name' => 'Grace']]],
			map($source)->shallow()->to([]),
		);
		self::assertSame(['id' => 11], $first);
	}

	public function testCycleProtectionCoversCollectionItems(): void
	{
		$source = new RecursiveNode();
		$source->children[] = $source;

		$this->expectException(MappingException::class);
		$this->expectExceptionMessage("path 'children.0'");

		map($source)->to([]);
	}

	public function testWriterReceivesCompletedNestedValuesAndParentContexts(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(ParentAwareWriter::class);

		$result = map(
			['author' => ['id' => 2, 'name' => 'Ada']],
			null,
			$gateway,
		)->to([]);

		self::assertSame(['author' => ['id' => 2, 'name' => 'Ada']], $result);
		self::assertSame([
			[
				'path' => 'author.id',
				'hasParentSource' => true,
				'hasParentTarget' => true,
				'valueType' => 'int',
			],
			[
				'path' => 'author.name',
				'hasParentSource' => true,
				'hasParentTarget' => true,
				'valueType' => 'string',
			],
			[
				'path' => 'author',
				'hasParentSource' => true,
				'hasParentTarget' => true,
				'valueType' => 'array',
			],
		], ParentAwareWriter::$writes);
	}

	public function testNestedCollectionFrameKeepsContextArgumentsAndCollectionModeInSync(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(RecordingArrayMapper::class);
		$definition = $this->postsDefinition();

		$result = map(
			[
				'authors' => [
					['id' => 2, 'name' => 'Ada'],
				],
			],
			null,
			$gateway,
		)
			->args($definition)
			->to(PostDto::class);

		self::assertSame('Ada', $result->authors[0]->name);
		self::assertSame([
			[
				'path' => '',
				'nodeArguments' => [$definition],
				'contextArguments' => [$definition],
				'nodeCollection' => false,
				'contextCollection' => false,
			],
			[
				'path' => 'authors.0',
				'nodeArguments' => [],
				'contextArguments' => [],
				'nodeCollection' => false,
				'contextCollection' => false,
			],
		], RecordingArrayMapper::$frames);
		self::assertNotContains([
			'arguments' => [],
			'collection' => true,
		], RecordingArrayMapper::$selections);
	}

	public function testWriterTargetSemanticsKeepEvolvingResultAndArrayParentSnapshots(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(RuntimeInvariantWriter::class);

		$result = map(
			['author' => ['id' => 2, 'name' => 'Ada']],
			null,
			$gateway,
		)->to([]);

		self::assertSame(['author' => ['id' => 2, 'name' => 'Ada']], $result);
		self::assertSame([
			[
				'path' => 'author.id',
				'state' => [],
				'parentTarget' => [],
			],
			[
				'path' => 'author.name',
				'state' => ['id' => 2],
				'parentTarget' => [],
			],
			[
				'path' => 'author',
				'state' => [],
				'parentTarget' => [],
			],
		], RuntimeInvariantWriter::$writes);
	}

	public function testWriterTargetSemanticsKeepLiveObjectParentReferences(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(RuntimeInvariantWriter::class);

		$result = map(
			['author' => ['id' => 2, 'name' => 'Ada']],
			null,
			$gateway,
		)->to(stdClass::class);

		self::assertSame('Ada', $result->author->name);
		self::assertSame([
			[
				'path' => 'author.id',
				'state' => [],
				'parentTarget' => 'stdClass',
			],
			[
				'path' => 'author.name',
				'state' => ['id' => 2],
				'parentTarget' => 'stdClass',
			],
			[
				'path' => 'author',
				'state' => [],
				'parentTarget' => 'stdClass',
			],
		], RuntimeInvariantWriter::$writes);
	}

	public function testObjectToObjectNestedMappingUsesTargetChildClass(): void
	{
		$source = new SourcePostNestedDto();
		$source->author = new SourceAuthorDto();
		$source->author->name = 'Ada';

		$result = map($source)->to(TargetPostNestedDto::class);

		self::assertInstanceOf(TargetPostNestedDto::class, $result);
		self::assertInstanceOf(TargetAuthorDto::class, $result->author);
		self::assertSame('Ada', $result->author->displayName);
	}

	public function testObjectToObjectTypedListUsesTargetElementClass(): void
	{
		$source = new SourcePostNestedDto();
		$first = new SourceAuthorDto();
		$first->name = 'Ada';
		$second = new SourceAuthorDto();
		$second->name = 'Linus';
		$source->authors = [$first, $second];

		$result = map($source)->to(TargetPostNestedDto::class);

		self::assertCount(2, $result->authors);
		self::assertContainsOnlyInstancesOf(TargetAuthorDto::class, $result->authors);
		self::assertSame('Linus', $result->authors[1]->displayName);
	}

	public function testTargetPrimitiveReflectionDrivesInboundConversion(): void
	{
		$source = new SourcePostNestedDto();
		$source->active = 'false';

		$result = map($source)
			->from(WireRepresentation::class)
			->to(TargetPostNestedDto::class);

		self::assertFalse($result->active);
	}

	public function testSourceReflectionRemainsAvailableForOutboundArrayMapping(): void
	{
		$source = new SourcePostNestedDto();
		$source->author = new SourceAuthorDto();
		$source->author->name = 'Ada';

		$result = map($source)->to([]);

		self::assertSame(['full_name' => 'Ada'], $result['author']);
	}

	public function testScalarRelationValueDoesNotRecurseForArrayTarget(): void
	{
		$result = map(['author' => '2'])
			->from(StorageRepresentation::class)
			->args($this->postsDefinition())
			->to([]);

		self::assertSame(['author' => '2'], $result);
	}

	public function testScalarRelationValueDoesNotRecurseForStdClassTarget(): void
	{
		$result = map(['author' => 2])
			->args($this->postsDefinition())
			->to(stdClass::class);

		self::assertSame(2, $result->author);
	}

	public function testScalarRelationValueDoesNotRecurseForTypedDtoWhenAssignmentIsValid(): void
	{
		$result = map(['author' => '2'])
			->from(StorageRepresentation::class)
			->to(ScalarRelationPostDto::class);

		self::assertSame(2, $result->author);
	}

	public function testNullRelationValueDoesNotRecurse(): void
	{
		$result = map(['author' => null])
			->args($this->postsDefinition())
			->to([]);

		self::assertSame(['author' => null], $result);
	}

	public function testExpandedRelationArrayStillRecursesAndSwitchesDefinition(): void
	{
		$result = map(['author' => ['id' => '2', 'active' => '0']])
			->from(StorageRepresentation::class)
			->args($this->postsDefinition())
			->to([]);

		self::assertSame(['author' => ['id' => 2, 'active' => false]], $result);
	}

	public function testNestedRelationUsesRelationDefinitionWhenResolverChainIsReused(): void
	{
		$result = map(['author' => ['id' => '2']])
			->from(StorageRepresentation::class)
			->args($this->conflictingPostsDefinition())
			->to([]);

		self::assertSame(['author' => ['id' => 2]], $result);
	}

	public function testCompatibleTypedCollectionItemIsStillRemapped(): void
	{
		$author = new AuthorDto();
		$author->id = 2;
		$author->name = 'Ada';

		$result = map([
			'authors' => [$author],
		])->to(PostDto::class);

		self::assertNotSame($author, $result->authors[0]);
		self::assertSame($author->id, $result->authors[0]->id);
		self::assertSame($author->name, $result->authors[0]->name);
	}

	public function testMixedTypedCollectionRemapsCompatibleInstancesAndHydratesArrays(): void
	{
		$existing = new AuthorDto();
		$existing->id = 2;
		$existing->name = 'Ada';

		$result = map([
			'authors' => [
				$existing,
				['id' => 3, 'name' => 'Linus'],
			],
		])->to(PostDto::class);

		self::assertNotSame($existing, $result->authors[0]);
		self::assertSame($existing->id, $result->authors[0]->id);
		self::assertSame($existing->name, $result->authors[0]->name);
		self::assertInstanceOf(AuthorDto::class, $result->authors[1]);
		self::assertSame('Linus', $result->authors[1]->name);
	}

	private function postsDefinition(): CollectionInterface
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('active', 'bool');

		$posts = $definitions->collection('posts');
		$posts->field('id', 'int');
		$posts->belongsTo('author', 'users')->innerKey('author_id')->outerKey('id')->end();
		$posts->belongsTo('writer', 'users')->innerKey('writer_id')->outerKey('id')->end();

		return $definitions->build()->getCollection('posts')
			?? throw new RuntimeException("Missing 'posts' collection.");
	}

	private function conflictingPostsDefinition(): CollectionInterface
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$users->field('id', 'int');

		$posts = $definitions->collection('posts');
		$posts->field('id', 'string');
		$posts->belongsTo('author', 'users')->innerKey('author_id')->outerKey('id')->end();

		return $definitions->build()->getCollection('posts')
			?? throw new RuntimeException("Missing 'posts' collection.");
	}
}

final class AttributedPostDto
{
	/** @var list<ReadonlyPromotedAuthorDto> */
	#[MapCollection(AuthorDto::class)]
	public array $authors = [];
}

final class UnionAttributedPostDto
{
	#[MapCollection(AuthorDto::class)]
	public array|stdClass|null $authors = null;

	public array|stdClass $rawAuthors = [];
}

final readonly class ReadonlyAttributedPostDto
{
	/** @param iterable<ReadonlyPromotedAuthorDto> $authors */
	public function __construct(
		#[MapCollection(AuthorDto::class)]
		public iterable $authors,
	) {
	}
}
