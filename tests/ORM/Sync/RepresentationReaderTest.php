<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Sync;

use ON\Data\Definition\Definitions;
use ON\Data\Mapper\Attribute\Hidden;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapper\MapperInterface;
use ON\Data\Mapper\Mapping;
use ON\Data\Mapper\MappingBranch;
use ON\Data\Mapper\MappingOptions;
use ON\Data\ORM\Representation\Sync\RepresentationReader;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use stdClass;

final class RepresentationReaderTest extends TestCase
{
	public function testOnlyDeclaredGroupsTraverseNestedProperties(): void
	{
		$definitions = new Definitions();
		$definitions->collection('users')->primaryKey('id')
			->field('id', 'int')->end()->field('name', 'string')->end()->field('email', 'string');
		$users = $definitions->build()->getCollection('users');
		$schema = new RepresentationSchema($users, [new ObjectSelection('info', 'name', 'email')]);
		$info = new class () {
			#[MapTo('name')]
			public ?string $displayName = null;

			#[Hidden]
			public string $email = 'private@example.test';
		};
		$dto = (object) ['info' => $info, 'info.name' => 'literal', 'info.email' => 'other'];
		$reader = new RepresentationReader();

		self::assertSame('literal', $reader->projectionValues($dto, null)['info.name']);
		$values = $reader->projectionValues($dto, $schema);
		self::assertArrayHasKey('info.name', $values);
		self::assertNull($values['info.name']);
		self::assertArrayNotHasKey('info.email', $values);
		self::assertSame($info, $values['info']);
		self::assertSame('literal', $dto->{'info.name'});
	}

	public function testShallowReadsKeepIdentityAndSnapshotEachObjectOncePerOperation(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(ReaderBagMapper::class);
		$reader = new RepresentationReader($gateway);
		$author = (object) ['displayName' => 'Ada'];
		$author->self = $author;
		$post = (object) ['author' => $author, 'reviewers' => [$author]];
		$values = $reader->propertiesOf($post);

		self::assertSame($author, $values['author']);
		self::assertSame([$author], $values['reviewers']);
		self::assertSame(['name' => 'Ada', 'self' => $author], $reader->propertiesOf($values['author']));
		$author->displayName = 'Grace';
		self::assertSame('Ada', $reader->propertiesOf($values['reviewers'][0])['name']);
		$mapper = $gateway->getMapperManager()->getMapper(ReaderBagMapper::class);
		self::assertInstanceOf(ReaderBagMapper::class, $mapper);
		self::assertSame(1, $mapper->reads);
		self::assertSame('Grace', (new RepresentationReader($gateway))->propertiesOf($author)['name']);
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
			self::assertSame('Ada', $reader->propertiesOf($source)['name']);
		} finally {
			Mapping::setDefaultGateway($default);
		}

		self::assertSame('Ada', $reader->propertiesOf(clone $source)['name']);
		self::assertArrayNotHasKey('name', (new RepresentationReader())->propertiesOf($source));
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
