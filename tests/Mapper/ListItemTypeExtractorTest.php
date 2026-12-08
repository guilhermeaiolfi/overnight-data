<?php

declare(strict_types=1);

namespace Tests\ON\Data\Mapper;

use InvalidArgumentException;
use ON\Data\Mapper\Attribute\MapCollection;
use ON\Data\Mapper\ConversionGateway;
use function ON\Data\Mapper\map;
use ON\Data\Mapper\Metadata\CachedListItemTypeExtractor;
use ON\Data\Mapper\Metadata\ListItemTypeExtractorInterface;
use ON\Data\Mapper\Metadata\MapCollectionAttributeExtractor;
use ON\Data\Mapper\Metadata\PhpDocListItemTypeExtractor;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Tests\ON\Data\Fixture\AuthorDto;

final class ListItemTypeExtractorTest extends TestCase
{
	public function testExplicitCollectionItemClassMustExist(): void
	{
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('MapCollection item class "" does not exist.');

		new MapCollection('');
	}

	public function testGatewayTriesConfiguredExtractorsInOrderAndCachesForOneMapping(): void
	{
		$first = $this->createMock(ListItemTypeExtractorInterface::class);
		$first->expects(self::exactly(2))->method('extract')->willReturn(null);
		$second = $this->createMock(ListItemTypeExtractorInterface::class);
		$second->expects(self::exactly(2))->method('extract')->willReturn(AuthorDto::class);
		$fallback = $this->createMock(ListItemTypeExtractorInterface::class);
		$fallback->expects(self::never())->method('extract');
		$gateway = ConversionGateway::createDefault(listItemTypeExtractors: [$first, $second, $fallback]);

		$rows = [['authors' => [['id' => 1]]], ['authors' => [['id' => 2]]]];
		$batch = map($rows, gateway: $gateway)->collection()->to(ExtractedCollectionDto::class);
		self::assertInstanceOf(AuthorDto::class, $batch[0]->authors[0]);
		self::assertSame(2, $batch[1]->authors[0]->id);

		$single = map($rows[0], gateway: $gateway)->to(ExtractedCollectionDto::class);
		self::assertSame(1, $single->authors[0]->id);
	}

	public function testExplicitDecoratorReusesATypeBetweenMappings(): void
	{
		$extractor = $this->createMock(ListItemTypeExtractorInterface::class);
		$extractor->expects(self::once())->method('extract')->willReturn(AuthorDto::class);
		$gateway = ConversionGateway::createDefault(listItemTypeExtractors: [new CachedListItemTypeExtractor($extractor)]);
		$first = map(['authors' => [['id' => 1]]], gateway: $gateway)->to(ExtractedCollectionDto::class);
		$second = map(['authors' => [['id' => 2]]], gateway: $gateway)->to(ExtractedCollectionDto::class);

		self::assertSame(1, $first->authors[0]->id);
		self::assertSame(2, $second->authors[0]->id);
	}

	public function testDecoratorRetriesMissesAndEvictsOldEntries(): void
	{
		$extractor = $this->createMock(ListItemTypeExtractorInterface::class);
		$extractor->expects(self::exactly(4))->method('extract')->willReturnOnConsecutiveCalls(
			null,
			AuthorDto::class,
			AuthorDto::class,
			AuthorDto::class,
		);
		$cache = new CachedListItemTypeExtractor($extractor, maxEntries: 1);
		$authors = new ReflectionProperty(ExtractedCollectionDto::class, 'authors');
		$editors = new ReflectionProperty(ExtractedCollectionDto::class, 'editors');

		self::assertNull($cache->extract($authors));
		self::assertSame(AuthorDto::class, $cache->extract($authors));
		self::assertSame(AuthorDto::class, $cache->extract($authors));
		self::assertSame(AuthorDto::class, $cache->extract($editors));
		self::assertSame(AuthorDto::class, $cache->extract($authors));
	}

	public function testDefaultGatewaySkipsPhpDocListItemTypeExtraction(): void
	{
		$row = ['authors' => [['id' => 1, 'name' => 'Ada']]];
		$propertyDto = map($row)->to(PhpDocPropertyOnlyCollectionDto::class);
		$promotedDto = map($row)->to(PhpDocPromotedOnlyCollectionDto::class);

		self::assertSame($row['authors'], $propertyDto->authors);
		self::assertSame($row['authors'], $promotedDto->authors);
	}

	public function testGatewaySupportsOptInPhpDocListItemTypeExtraction(): void
	{
		$gateway = ConversionGateway::createDefault(listItemTypeExtractors: [
			new MapCollectionAttributeExtractor(),
			new PhpDocListItemTypeExtractor(),
		]);
		$row = ['authors' => [['id' => 1, 'name' => 'Ada']]];

		$propertyDto = map($row, gateway: $gateway)->to(PhpDocPropertyOnlyCollectionDto::class);
		$promotedDto = map($row, gateway: $gateway)->to(PhpDocPromotedOnlyCollectionDto::class);

		self::assertCount(1, $propertyDto->authors);
		self::assertInstanceOf(AuthorDto::class, $propertyDto->authors[0]);
		self::assertSame('Ada', $propertyDto->authors[0]->name);
		self::assertCount(1, $promotedDto->authors);
		self::assertInstanceOf(AuthorDto::class, $promotedDto->authors[0]);
		self::assertSame('Ada', $promotedDto->authors[0]->name);
	}
}

final class ExtractedCollectionDto
{
	public ?array $authors = null;

	public array $editors = [];
}

final class PhpDocPropertyOnlyCollectionDto
{
	/** @var list<AuthorDto> */
	public array $authors = [];
}

final readonly class PhpDocPromotedOnlyCollectionDto
{
	/** @param list<AuthorDto> $authors */
	public function __construct(
		public array $authors = [],
	) {
	}
}
