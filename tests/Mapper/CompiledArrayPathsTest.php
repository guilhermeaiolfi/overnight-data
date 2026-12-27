<?php

declare(strict_types=1);

namespace Tests\ON\Data\Mapper;

use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\Support\ArrayPathExpander;
use ON\Data\Mapper\Support\CompiledArrayPaths;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class CompiledArrayPathsTest extends TestCase
{
	public function testFlatProjectionKeepsNullAndLiteralDotsAcrossSparseRows(): void
	{
		$plan = new CompiledArrayPaths(['c0' => ['line.units'], 'c1' => ['00'], 'c2' => [0]]);
		self::assertSame(['line.units' => null, '00' => 4, 0 => 7], $plan->expand(['c2' => 7, 'c0' => null, 'c1' => 4]));
		self::assertSame(['00' => 1], $plan->expand(['c1' => 1, 'c3' => 8]));
	}

	public function testRepeatedFlatDestinationUsesMergeRules(): void
	{
		$plan = new CompiledArrayPaths(['a' => ['item'], 'b' => ['item']]);
		self::assertSame(['item' => ['id' => 7, 'name' => 'Tea']], $plan->expand(['a' => ['id' => 7], 'b' => ['name' => 'Tea']]));
		$this->expectException(MappingException::class);
		$plan->expand(['a' => 2, 'b' => 3]);
	}

	public function testReusesDeclaredOrderWithoutLeakingOtherColumnsOrPriorValues(): void
	{
		$plan = ArrayPathExpander::compile(['post.id', 'user.name', 'post.title']);
		self::assertSame(
			['post' => ['id' => 7, 'title' => null], 'user' => ['name' => 'Ada']],
			$plan->expand(['user.name' => 'Ada', 'post.title' => null, 'hidden' => 1, 'post.id' => 7]),
		);
		self::assertSame(['post' => ['id' => 8]], $plan->expand(['post.id' => 8]));
		self::assertSame([], $plan->expand([]));
		self::assertSame([], ArrayPathExpander::compile([])->expand(['anything' => 1]));
	}

	public function testMixedPathsMergeWithoutWritingThroughReferences(): void
	{
		$child = ['id' => 2];
		$row = [0 => 'zero', 'items' => [&$child], 'items.0.name' => 'A', 'items.00.name' => 'B', 'meta.x' => 3, 'meta' => ['y' => 4]];
		$plan = ArrayPathExpander::compile(array_keys($row));
		self::assertSame(ArrayPathExpander::expand($row), $plan->expand($row));
		self::assertSame(['id' => 2], $child);
	}

	public function testExplicitSegmentsAreLiteralAndCopiedAtCompilation(): void
	{
		$key = 'line.units';
		$plan = new CompiledArrayPaths(['c1' => ['item', &$key], 'c2' => ['product', 'name']]);
		$key = 'changed';
		self::assertSame(['item' => ['line.units' => 2], 'product' => ['name' => 'Tea']], $plan->expand(['c1' => 2, 'c2' => 'Tea']));
	}

	public function testOverlappingPathsMergeOrConflictAccordingToEachRow(): void
	{
		$plan = ArrayPathExpander::compile(['author', 'author.name']);
		self::assertSame(['author' => ['id' => 1, 'name' => 'Ada']], $plan->expand(['author' => ['id' => 1], 'author.name' => 'Ada']));
		$this->expectException(MappingException::class);
		$this->expectExceptionMessage("Conflicting dotted-key path 'author'");
		$plan->expand(['author' => null, 'author.name' => 'Ada']);
	}

	public function testEquivalentNumericDestinationsCannotSilentlyOverwrite(): void
	{
		$plan = new CompiledArrayPaths(['a' => ['items', 0], 'b' => ['items', '0']]);
		$this->expectException(MappingException::class);
		$this->expectExceptionMessage("Conflicting dotted-key path 'items.0'");
		$plan->expand(['a' => null, 'b' => 1]);
	}

	#[TestWith(['.a'])]
	#[TestWith(['a.'])]
	#[TestWith(['a..b'])]
	public function testMalformedPathsFailBeforeAnyRowIsRead(string $key): void
	{
		$this->expectException(MappingException::class);
		ArrayPathExpander::compile([$key]);
	}

	public function testDepthLimitIsSharedWithOneShotExpansion(): void
	{
		$key = str_repeat('a.', MappingNode::MAX_DEPTH - 1) . 'b';
		self::assertSame(ArrayPathExpander::expand([$key => 1]), ArrayPathExpander::compile([$key])->expand([$key => 1]));
		$this->expectException(MappingException::class);
		ArrayPathExpander::compile([$key . '.c']);
	}

	public function testRecursiveMergesAreBounded(): void
	{
		$branch = [];
		$branch['self'] = &$branch;
		$this->expectException(MappingException::class);
		$this->expectExceptionMessage('Maximum dotted-key merge depth');
		ArrayPathExpander::compile(['tree.self', 'tree'])->expand(['tree.self' => $branch, 'tree' => $branch]);
	}
}
