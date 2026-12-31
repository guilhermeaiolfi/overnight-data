<?php

declare(strict_types=1);

namespace Tests\ON\Data\Mapper;

use AllowDynamicProperties;
use ON\Data\Mapper\Attribute\Hidden;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\Mapper\MapperInterface;
use ON\Data\Mapper\Mapping;
use ON\Data\Mapper\MappingBranch;
use ON\Data\Mapper\MappingOptions;
use ON\Data\Mapper\PropertySnapshot;
use PHPUnit\Framework\TestCase;
use stdClass;

final class PropertySnapshotTest extends TestCase
{
	public function testTypedPropertiesRespectVisibilityAliasesAndDynamicOutputs(): void
	{
		$dto = new #[AllowDynamicProperties] class () {
			#[MapTo('code')]
			public ?string $label = null;
			#[Hidden]
			public string $secret = 'private';
			public int $uninitialized;
			public object $child;
		};
		$dto->child = new stdClass();
		$dto->extra = 7;
		self::assertSame(['code' => null, 'child' => $dto->child, 'extra' => 7], (new PropertySnapshot())->read($dto));

		$dto->code = 'conflict';
		$this->expectException(MappingException::class);
		$this->expectExceptionMessage("Dynamic property 'code' conflicts with a declared output");
		(new PropertySnapshot())->read($dto);
	}

	public function testRejectsDuplicateOutputsEvenWhenTheFirstPropertyIsUninitialized(): void
	{
		$dto = new class () {
			public string $manager;

			#[MapTo('manager')]
			public string $label = '2';
		};

		$this->expectException(MappingException::class);
		$this->expectExceptionMessage("Ambiguous output 'manager'");
		(new PropertySnapshot())->read($dto);
	}

	public function testDottedPathsTraverseMappedPropertiesAndRespectVisibility(): void
	{
		$info = new class () {
			#[MapTo('name')]
			public ?string $displayName = null;

			#[Hidden]
			public string $email = 'private@example.test';
		};
		$dto = (object) ['info' => $info];
		$reader = new PropertySnapshot();

		$values = $reader->read($dto, ['info.name', 'info.email']);
		self::assertArrayHasKey('info.name', $values);
		self::assertNull($values['info.name']);
		self::assertArrayNotHasKey('info.email', $values);
		self::assertSame($info, $values['info']);
	}

	public function testShallowReadsKeepIdentityAndSnapshotEachObjectOncePerOperation(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(ReaderBagMapper::class);
		$reader = new PropertySnapshot($gateway);
		$author = (object) ['displayName' => 'Ada'];
		$author->self = $author;
		$post = (object) ['author' => $author, 'reviewers' => [$author]];
		$values = $reader->read($post);

		self::assertSame($author, $values['author']);
		self::assertSame([$author], $values['reviewers']);
		self::assertSame(['name' => 'Ada', 'self' => $author], $reader->read($values['author']));
		$author->displayName = 'Grace';
		self::assertSame('Ada', $reader->read($values['reviewers'][0])['name']);
		$mapper = $gateway->getMapperManager()->getMapper(ReaderBagMapper::class);
		self::assertInstanceOf(ReaderBagMapper::class, $mapper);
		self::assertSame(1, $mapper->reads);
		self::assertSame('Grace', (new PropertySnapshot($gateway))->read($author)['name']);
	}

	public function testReaderWithoutGatewayUsesTheCurrentDefault(): void
	{
		$default = Mapping::getDefaultGateway();
		$source = (object) ['displayName' => 'Ada', 'self' => null];
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(ReaderBagMapper::class);

		Mapping::setDefaultGateway($gateway);

		try {
			$reader = new PropertySnapshot();
			self::assertSame('Ada', $reader->read($source)['name']);
		} finally {
			Mapping::setDefaultGateway($default);
		}

		self::assertSame('Ada', $reader->read(clone $source)['name']);
		self::assertArrayNotHasKey('name', (new PropertySnapshot())->read($source));
	}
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
