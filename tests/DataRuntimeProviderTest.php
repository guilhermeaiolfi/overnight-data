<?php

declare(strict_types=1);

namespace Tests\ON\Data;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\DataRuntime;
use ON\Data\DataRuntimeProvider;
use ON\Data\Query\SelectQuery;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tests\ON\Data\Support\RecordingCommandExecutor;
use UnexpectedValueException;

final class DataRuntimeProviderTest extends TestCase
{
	public function testReturnsEagerRuntimeDirectly(): void
	{
		$runtime = $this->createRuntime();
		$provider = new DataRuntimeProvider($runtime);

		self::assertSame($runtime, $provider->get());
		self::assertSame($runtime, $provider->get());
	}

	public function testDefersAndMemoizesClosureFactory(): void
	{
		$calls = 0;
		$runtime = $this->createRuntime();

		$provider = new DataRuntimeProvider(static function () use (&$calls, $runtime): DataRuntime {
			$calls++;

			return $runtime;
		});

		self::assertSame(0, $calls);
		self::assertSame($runtime, $provider->get());
		self::assertSame(1, $calls);
		self::assertSame($runtime, $provider->get());
		self::assertSame(1, $calls);
	}

	public function testRejectsNonRuntimeReturnAndPreservesFactoryOnFailure(): void
	{
		$invalidProvider = new DataRuntimeProvider(static fn () => new stdClass());

		try {
			$invalidProvider->get();
			self::fail('Expected invalid factory return type to throw UnexpectedValueException.');
		} catch (UnexpectedValueException) {
		}

		$attempts = 0;
		$runtime = $this->createRuntime();
		$flaky = new DataRuntimeProvider(static function () use (&$attempts, $runtime): DataRuntime {
			$attempts++;
			if ($attempts === 1) {
				throw new RuntimeException('Transient boot failure');
			}

			return $runtime;
		});

		try {
			$flaky->get();
			self::fail('Expected first attempt to fail.');
		} catch (RuntimeException) {
		}

		self::assertSame($runtime, $flaky->get());
		self::assertSame(2, $attempts);
		self::assertSame($runtime, $flaky->get());
		self::assertSame(2, $attempts);
	}

	private function createRuntime(): DataRuntime
	{
		$queryExecutor = new class () implements QueryExecutorInterface {
			public function fetchAll(SelectQuery $query): array
			{
				return [];
			}

			public function fetchOne(SelectQuery $query): ?array
			{
				return null;
			}

			public function iterate(SelectQuery $query): iterable
			{
				return [];
			}
		};

		return new DataRuntime($queryExecutor, new RecordingCommandExecutor());
	}
}
