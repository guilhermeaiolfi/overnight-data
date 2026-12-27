<?php

declare(strict_types=1);

namespace Tests\ON\Data\Mapper;

use AllowDynamicProperties;
use DateTimeImmutable;
use InvalidArgumentException;
use ON\Data\Mapper\Attribute\MapFrom;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Exception\InvalidMapTargetException;
use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\Exception\NoMapperFoundException;
use ON\Data\Mapper\Exception\NoWriterFoundException;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Mapper\ObjectMapper;
use ON\Data\Mapper\Mapper\ObjectMapperOptions;
use ON\Data\Mapper\MappingBranch;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\MappingOptions;
use ON\Data\Mapper\MappingRuntime;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\WireRepresentation;
use ON\Data\Mapper\Writer\ArrayWriter;
use ON\Data\Mapper\Writer\ObjectWriter;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\AbstractUserDto;
use Tests\ON\Data\Fixture\AliasSourcePost;
use Tests\ON\Data\Fixture\AliasTargetPost;
use Tests\ON\Data\Fixture\CtorSpyDto;
use Tests\ON\Data\Fixture\MixedValueObject;
use Tests\ON\Data\Fixture\PrependingContractWriter;
use Tests\ON\Data\Fixture\ReadonlyPromotedUserDto;
use Tests\ON\Data\Fixture\ReadonlyUserDto;
use Tests\ON\Data\Fixture\StatusEnum;
use Tests\ON\Data\Fixture\UserContract;
use Tests\ON\Data\Fixture\UserInputDto;
use Tests\ON\Data\Fixture\UserOutputDto;

final class ObjectMappingTest extends TestCase
{
	protected function setUp(): void
	{
		CtorSpyDto::$constructorCalls = 0;
	}

	public function testArrayMapsToTypedObject(): void
	{
		$result = map([
			'id' => 10,
			'name' => 'Ada',
			'age' => 42,
			'active' => true,
			'user_score' => 3.5,
		])->to(UserInputDto::class);

		self::assertInstanceOf(UserInputDto::class, $result);
		self::assertSame(10, $result->id);
		self::assertSame('Ada', $result->name);
		self::assertSame(42, $result->age);
		self::assertTrue($result->active);
		self::assertSame(3.5, $result->score);
		self::assertNull($result->nickname);
	}

	public function testInstanceUpdatesOnlySuppliedPropertiesWithoutCallingTheConstructor(): void
	{
		$user = new class (10) extends UserInputDto {
			public function __construct(int $id)
			{
				$this->id = $id;
			}
		};
		$user->nickname = 'Ada';

		$result = map(['nickname' => null, 'user_score' => 4.5])->to($user);

		self::assertSame($user, $result);
		self::assertSame(10, $user->id);
		self::assertNull($user->nickname);
		self::assertSame(4.5, $user->score);
		self::assertNotSame($user, map(['id' => 11])->to($user::class));
	}

	public function testDottedPathsReuseChildrenAndExplicitValuesReplaceThem(): void
	{
		$child = new UserInputDto();
		$child->id = 7;
		$user = new class ($child) {
			#[MapFrom('details'), MapTo('details')]
			public array $data = ['address' => ['city' => 'Rome', 'unit' => 2], 'tags' => ['a', 'b']];

			public function __construct(public UserInputDto $child)
			{
			}
		};
		map(['details.address.city' => 'Lima', 'details.tags' => ['c'], 'child.name' => 'Ada'])->to($user);

		self::assertSame($child, $user->child);
		self::assertSame('Ada', $child->name);
		self::assertSame(7, $child->id);
		self::assertSame(['address' => ['city' => 'Lima', 'unit' => 2], 'tags' => ['c']], $user->data);
		map(['details.address' => ['city' => 'Paris']])->to($user);
		self::assertSame(['address' => ['city' => 'Paris'], 'tags' => ['c']], $user->data);

		map(['details' => ['tags' => []], 'child' => ['name' => 'Grace']])->to($user);
		self::assertSame(['tags' => []], $user->data);
		self::assertNotSame($child, $user->child);
		self::assertSame('Grace', $user->child->name);
		self::assertSame('Ada', $child->name);
	}

	public function testStdClassInstanceIsUpdatedInPlace(): void
	{
		$user = (object) ['id' => 10, 'name' => 'Ada'];

		self::assertSame($user, map(['name' => 'Grace'])->to($user));
		self::assertSame(['id' => 10, 'name' => 'Grace'], (array) $user);
	}

	public function testDottedUpdateCanTraverseAReadonlyReferenceToAMutableChild(): void
	{
		$user = new class () {
			public readonly UserInputDto $child;

			public function __construct()
			{
				$this->child = new UserInputDto();
			}
		};

		map(['child.name' => 'Ada'])->to($user);
		self::assertSame('Ada', $user->child->name);
	}

	public function testExistingReadonlyPropertyCannotBeOverwritten(): void
	{
		$user = new ReadonlyPromotedUserDto(10);
		$this->expectException(MappingException::class);
		$this->expectExceptionMessage('::$id');
		map(['id' => 11])->to($user);
	}

	public function testCollectionCannotReuseOneInstanceForEveryItem(): void
	{
		$this->expectException(InvalidMapTargetException::class);
		map([['id' => 1], ['id' => 2]])->collection()->to(new UserInputDto());
	}

	public function testObjectMapsToArray(): void
	{
		$source = new UserOutputDto();
		$source->id = 10;
		$source->name = 'Ada';
		$source->nickname = null;
		$source->age = 42;
		$source->active = true;
		$source->score = 3.5;
		$source->profile = new MixedValueObject('admin');

		$result = map($source)->to([]);

		self::assertSame(10, $result['id']);
		self::assertSame('Ada', $result['full_name']);
		self::assertNull($result['nickname']);
		self::assertSame(42, $result['age']);
		self::assertTrue($result['active']);
		self::assertSame(3.5, $result['score']);
		self::assertSame(['label' => 'admin'], $result['profile']);
		self::assertArrayNotHasKey('password', $result);
	}

	public function testObjectMapsToObject(): void
	{
		$source = new UserInputDto();
		$source->id = 10;
		$source->name = 'Ada';
		$source->age = 42;
		$source->score = 9.5;

		$result = map($source)->to(UserInputDto::class);

		self::assertSame(10, $result->id);
		self::assertSame('Ada', $result->name);
		self::assertSame(42, $result->age);
		self::assertSame(9.5, $result->score);
	}

	public function testConstructorIsNotCalled(): void
	{
		$result = map(['id' => 10])->to(CtorSpyDto::class);

		self::assertInstanceOf(CtorSpyDto::class, $result);
		self::assertSame(0, CtorSpyDto::$constructorCalls);
		self::assertSame(10, $result->id);
		self::assertSame('Anonymous', $result->name);
	}

	public function testArrayMapsToReadonlyPromotedDto(): void
	{
		$result = map([
			'id' => 10,
			'name' => 'Ada',
			'user_score' => 3.5,
		])->to(ReadonlyPromotedUserDto::class);

		self::assertInstanceOf(ReadonlyPromotedUserDto::class, $result);
		self::assertSame(10, $result->id);
		self::assertSame('Ada', $result->name);
		self::assertSame(3.5, $result->score);
		self::assertSame(0, $result->age);
	}

	public function testObjectMapsToReadonlyPromotedDto(): void
	{
		$source = new UserInputDto();
		$source->id = 10;
		$source->name = 'Ada';
		$source->age = 42;
		$source->score = 7.25;

		$result = map($source)->to(ReadonlyPromotedUserDto::class);

		self::assertSame(10, $result->id);
		self::assertSame('Ada', $result->name);
		self::assertSame(42, $result->age);
		self::assertSame(7.25, $result->score);
	}

	public function testConstructorDefaultsArePreservedWhenSourceOmitsOptionalParameters(): void
	{
		$result = map(['id' => 10])->to(ReadonlyPromotedUserDto::class);

		self::assertSame('Anonymous', $result->name);
		self::assertNull($result->nickname);
		self::assertSame(0, $result->age);
		self::assertSame(0.0, $result->score);
	}

	public function testMissingRequiredConstructorParameterFailsClearly(): void
	{
		$this->expectException(MappingException::class);
		$this->expectExceptionMessage(ReadonlyPromotedUserDto::class . '::__construct($id)');

		map(['name' => 'Ada'])->to(ReadonlyPromotedUserDto::class);
	}

	public function testInheritedAndVisiblePropertyRulesAreApplied(): void
	{
		$result = map([
			'id' => 10,
			'name' => 'Ada',
			'age' => 42,
			'table' => 'admins',
			'privateNote' => 'leak',
			'protectedNote' => 'leak',
		])->to(UserInputDto::class);

		$mapped = map($result)->to([]);

		self::assertSame('users', UserInputDto::$table);
		self::assertSame(10, $mapped['id']);
		self::assertSame('Ada', $mapped['name']);
		self::assertNull($mapped['nickname']);
		self::assertSame(42, $mapped['age']);
	}

	public function testMissingKeysPreserveDefaultsAndUninitializedState(): void
	{
		$result = map(['id' => 10])->to(UserInputDto::class);

		self::assertSame('Anonymous', $result->name);
		self::assertNull($result->nickname);
		self::assertFalse($result->active);
		self::assertSame(0.0, $result->score);
		self::assertFalse(isset($result->age));
	}

	public function testUnknownInputKeysAreIgnoredAndNullableNullIsPreserved(): void
	{
		$result = map(['id' => 10, 'nickname' => null, 'unknown' => 'ignored'])->to(UserInputDto::class);

		self::assertNull($result->nickname);
		self::assertFalse(property_exists($result, 'unknown'));
	}

	public function testInvalidNonNullableAssignmentProducesMappingException(): void
	{
		$this->expectException(MappingException::class);
		$this->expectExceptionMessage(UserInputDto::class . '::$id');
		$this->expectExceptionMessage("path 'id'");

		map(['id' => null])->to(UserInputDto::class);
	}

	public function testMapFromAndMapToAttributesAreUsed(): void
	{
		$inbound = map(['id' => 10, 'age' => 42, 'user_score' => 7.25])->to(UserInputDto::class);
		$outboundSource = new UserOutputDto();
		$outboundSource->id = 10;
		$outboundSource->name = 'Ada';
		$outboundSource->age = 42;
		$outboundSource->profile = new MixedValueObject('admin');

		$outbound = map($outboundSource)->to([]);

		self::assertSame(7.25, $inbound->score);
		self::assertSame('Ada', $outbound['full_name']);
		self::assertArrayNotHasKey('name', $outbound);
	}

	public function testCombinedMapToAndMapFromBehaviorWorksAcrossObjectToObjectMapping(): void
	{
		$source = new AliasSourcePost();
		$source->title = 'Hello';

		$result = map($source)->to(AliasTargetPost::class);

		self::assertSame('Hello', $result->heading);
	}

	public function testHiddenAndUninitializedOutboundPropertiesAreHandled(): void
	{
		$source = new UserOutputDto();
		$source->id = 10;
		$source->name = 'Ada';
		$source->active = true;
		$source->score = 3.5;
		$source->profile = new MixedValueObject('admin');

		$result = map($source)->to([]);

		self::assertArrayNotHasKey('password', $result);
		self::assertArrayNotHasKey('age', $result);
	}

	public function testDynamicPropertiesBelongOnlyToTheInstanceThatExposesThem(): void
	{
		$first = new #[AllowDynamicProperties] class () {
			public string $name = 'Ada';
		};
		$second = clone $first;
		$first->extra = null;
		map(['extra' => 42])->to($first);
		map(['extra' => 99])->to($second);

		self::assertSame(['name' => 'Ada', 'extra' => 42], map($first)->to([]));
		self::assertSame(['name' => 'Ada'], map($second)->to([]));
	}

	public function testRepeatedMappingUsesEachObjectsValuesAndOmitsHiddenFields(): void
	{
		$gateway = ConversionGateway::createDefault();
		$mapper = new ObjectMapper();

		$first = new UserOutputDto();
		$first->id = 10;
		$first->name = 'Ada';
		$first->active = true;
		$first->score = 3.5;
		$first->profile = new MixedValueObject('admin');

		$second = new UserOutputDto();
		$second->id = 11;
		$second->name = 'Linus';
		$second->active = true;
		$second->score = 4.5;
		$second->profile = new MixedValueObject('editor');

		foreach ([$first, $second] as $dto) {
			$result = $mapper->map($this->contextFor($gateway, $dto));
			self::assertSame($dto->id, $result['id']);
			self::assertArrayNotHasKey('password', $result);
		}
	}

	public function testPrimitiveConversionFromWireRepresentation(): void
	{
		$result = map([
			'id' => '10',
			'name' => 123,
			'age' => '42',
			'active' => 'true',
			'user_score' => '3.5',
		])->from(WireRepresentation::class)->to(UserInputDto::class);

		self::assertSame(10, $result->id);
		self::assertSame('123', $result->name);
		self::assertSame(42, $result->age);
		self::assertTrue($result->active);
		self::assertSame(3.5, $result->score);
	}

	public function testPrimitiveConversionToWireRepresentation(): void
	{
		$source = new UserOutputDto();
		$source->id = 10;
		$source->name = 'Ada';
		$source->nickname = null;
		$source->age = 42;
		$source->active = true;
		$source->score = 3.5;
		$source->profile = new MixedValueObject('admin');

		$result = map($source)->as(WireRepresentation::class)->to([]);

		self::assertSame(10, $result['id']);
		self::assertSame('Ada', $result['full_name']);
		self::assertNull($result['nickname']);
		self::assertSame(42, $result['age']);
		self::assertTrue($result['active']);
		self::assertSame(3.5, $result['score']);
		self::assertSame(['label' => 'admin'], $result['profile']);
	}

	public function testConversionFailureIncludesCollectionItemPath(): void
	{
		$this->expectException(MappingException::class);
		$this->expectExceptionMessage(UserInputDto::class . '::$id');
		$this->expectExceptionMessage("path '0.id'");

		map([['id' => 'abc', 'age' => 42]])
			->from(WireRepresentation::class)
			->collection()
			->to(UserInputDto::class);
	}

	public function testBuiltInCombinationsWork(): void
	{
		$array = ['id' => 10, 'name' => 'Ada', 'age' => 42];
		$std = map($array)->to(stdClass::class);
		$dto = map($array)->to(UserInputDto::class);
		$stdToStd = map($std)->to(stdClass::class);
		$stdToDto = map($std)->to(UserInputDto::class);
		$dtoToArray = map($dto)->to([]);
		$dtoToStd = map($dto)->to(stdClass::class);
		$dtoToDto = map($dto)->to(UserInputDto::class);

		self::assertSame($array['id'], $std->id);
		self::assertSame($array['id'], $dto->id);
		self::assertSame($array['id'], $stdToStd->id);
		self::assertSame($array['id'], $stdToDto->id);
		self::assertSame($array['id'], $dtoToArray['id']);
		self::assertSame($array['id'], $dtoToStd->id);
		self::assertSame($array['id'], $dtoToDto->id);
	}

	public function testCollectionMappingToAndFromDtos(): void
	{
		$result = map([['id' => 1, 'age' => 30], ['id' => 2, 'age' => 31]])
			->collection()
			->to(UserInputDto::class);

		$first = new UserOutputDto();
		$first->id = 1;
		$first->name = 'Ada';
		$first->age = 30;
		$first->profile = new MixedValueObject('admin');

		$second = new UserOutputDto();
		$second->id = 2;
		$second->name = 'Linus';
		$second->age = 31;
		$second->profile = new MixedValueObject('editor');

		$arrays = map([$first, $second])->collection()->to([]);

		self::assertCount(2, $result);
		self::assertSame(1, $result[0]->id);
		self::assertSame('Ada', $arrays[0]['full_name']);
		self::assertSame(2, $arrays[1]['id']);
	}

	public function testExplicitStdClassMappingsRemainShallow(): void
	{
		$stdClass = map(['id' => 10])->to(stdClass::class);

		self::assertInstanceOf(stdClass::class, $stdClass);
		self::assertSame(['id' => 10], map($stdClass)->to([]));
	}

	public function testStdClassNestedListsPreserveArrayShape(): void
	{
		$object = map([
			'id' => 1,
			'tags' => ['php', 'orm'],
			'posts' => [
				['id' => 10, 'title' => 'Hello'],
			],
			'profile' => [
				'bio' => 'Hi',
			],
		])->to(stdClass::class);

		self::assertSame(['php', 'orm'], $object->tags);
		self::assertIsArray($object->posts);
		self::assertInstanceOf(stdClass::class, $object->posts[0]);
		self::assertSame(10, $object->posts[0]->id);
		self::assertInstanceOf(stdClass::class, $object->profile);
		self::assertSame('Hi', $object->profile->bio);
	}

	public function testStdClassKeepsNestedConcreteObjectsByDefault(): void
	{
		$file = new MixedValueObject('cover.png');

		$object = map([
			'id' => 1,
			'file' => $file,
			'cover' => [
				'alt' => 'Hero',
				'file' => $file,
			],
			'files' => [$file],
		])->to(stdClass::class);

		self::assertSame($file, $object->file);
		self::assertInstanceOf(stdClass::class, $object->cover);
		self::assertSame('Hero', $object->cover->alt);
		self::assertSame($file, $object->cover->file);
		self::assertSame([$file], $object->files);
	}

	public function testObjectMapperOptionsCanConvertNestedConcreteObjectsUnderStdClass(): void
	{
		$file = new MixedValueObject('cover.png');

		$object = map([
			'id' => 1,
			'file' => $file,
			'files' => [$file],
		])
			->args(new ObjectMapperOptions(convertNestedObjects: true))
			->to(stdClass::class);

		self::assertInstanceOf(stdClass::class, $object->file);
		self::assertSame('cover.png', $object->file->label);
		self::assertNotSame($file, $object->file);
		self::assertIsArray($object->files);
		self::assertInstanceOf(stdClass::class, $object->files[0]);
		self::assertSame('cover.png', $object->files[0]->label);
	}

	public function testRootDtoStillConvertsToStdClassWithoutNestedObjectConversion(): void
	{
		$dto = new UserOutputDto();
		$dto->id = 10;
		$dto->name = 'Ada';
		$dto->age = 42;
		$dto->profile = new MixedValueObject('admin');

		$result = map($dto)->to(stdClass::class);

		self::assertInstanceOf(stdClass::class, $result);
		self::assertSame(10, $result->id);
		self::assertSame('Ada', $result->full_name);
		self::assertInstanceOf(MixedValueObject::class, $result->profile);
		self::assertSame('admin', $result->profile->label);
	}

	public function testUnsupportedTargetsFailClearly(): void
	{
		$gateway = ConversionGateway::createDefault();

		foreach (
			[
				AbstractUserDto::class,
				UserContract::class,
				StatusEnum::class,
				PhpRepresentation::class,
			] as $target
		) {
			try {
				$gateway->getMapperManager()->map(
					['id' => 10],
					$target,
					new MappingOptions($gateway),
				);
				self::fail('Expected no-writer exception was not thrown.');
			} catch (NoWriterFoundException $exception) {
				self::assertStringContainsString($target, $exception->getMessage());
			}
		}
	}

	public function testObjectWriterCapabilityChecksDoNotClaimUnsupportedTargets(): void
	{
		$context = new MappingOptions(ConversionGateway::createDefault());

		self::assertFalse(ObjectWriter::canWrite(UserContract::class, $context));
		self::assertFalse(ObjectWriter::canWrite(AbstractUserDto::class, $context));
		self::assertFalse(ObjectWriter::canWrite(StatusEnum::class, $context));
		self::assertTrue(ObjectWriter::canWrite(ReadonlyUserDto::class, $context));
		self::assertFalse(ObjectWriter::canWrite(PhpRepresentation::class, $context));
		self::assertFalse(ObjectWriter::canWrite('Missing\\ClassName', $context));
		self::assertTrue(ObjectWriter::canWrite(stdClass::class, $context));
		self::assertTrue(ObjectWriter::canWrite(UserInputDto::class, $context));
	}

	public function testPrependedSpecializedWriterCanHandleTargetRejectedByObjectWriter(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(PrependingContractWriter::class);

		$result = $gateway->getMapperManager()->map(['specialized' => 'writer'], UserContract::class, new MappingOptions($gateway));

		self::assertSame('writer', $result->specialized);
	}

	public function testDateTimeAndBackedEnumsAreExcludedFromObjectWalking(): void
	{
		$this->expectException(NoMapperFoundException::class);
		map(new DateTimeImmutable('2024-01-01T00:00:00+00:00'))->to([]);
	}

	public function testBackedEnumsAreExcludedFromObjectWalking(): void
	{
		$this->expectException(NoMapperFoundException::class);
		map(StatusEnum::Active)->to([]);
	}

	public function testNoWriterFoundForUnsupportedScalarTarget(): void
	{
		try {
			map(['id' => 10])->to('not-a-class');
			self::fail('Expected no-writer exception was not thrown.');
		} catch (NoWriterFoundException $exception) {
			self::assertStringContainsString('not-a-class', $exception->getMessage());
		}
	}

	public function testEmptyAttributeNamesAreRejected(): void
	{
		$this->expectException(InvalidArgumentException::class);
		new MapFrom('');
	}

	public function testEmptyMapToNamesAreRejected(): void
	{
		$this->expectException(InvalidArgumentException::class);
		new MapTo('');
	}

	private function contextFor(ConversionGateway $gateway, object $source): MappingBranch
	{
		$runtime = new MappingRuntime($gateway->getMapperManager());

		return new MappingBranch(
			runtime: $runtime,
			node: MappingNode::root($source, [], new MappingOptions($gateway)),
			writer: new ArrayWriter(),
			resolvers: [],
			conversionEnabled: false,
		);
	}
}
