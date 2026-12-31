<?php

declare(strict_types=1);

namespace Tests\ON\Data\Hook;

use Closure;
use LogicException;
use ON\Data\Hook\HookScope;
use ON\Data\Hook\Metadata;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class HookScopeTest extends TestCase
{
	public function testTwoIndependentHooksShareOnlyTheSuppliedMetadata(): void
	{
		$metadata = new Metadata();
		$request = new stdClass();
		$token = new stdClass();
		$start = new HookScope($metadata);
		$start->dispatch([static function (object $request, HookScope $scope) use ($token): void {
			$scope->metadata('trace.id', $token);
			$scope->metadata('trace.id', null, subject: $request);
		}], $request);

		$finish = new HookScope($metadata);
		$finish->dispatch([static function (int $count, HookScope $scope) use ($request, $token): void {
			self::assertSame(3, $count);
			self::assertSame($token, $scope->getMetadata('trace.id'));
			self::assertNull($scope->getMetadata('trace.id', 'missing', subject: $request));
			self::assertSame('missing', $scope->getMetadata('trace.id', 'missing', subject: new stdClass()));
		}], 3);

		$next = new HookScope(new Metadata());
		$next->dispatch([static function (object $request, HookScope $scope): void {
			self::assertNull($scope->getMetadata('trace.id'));
			self::assertSame('missing', $scope->getMetadata('trace.id', 'missing', subject: $request));
		}], $request);

		$this->expectException(LogicException::class);
		$start->getMetadata('trace.id');
	}

	public function testOnlyChangedValuesCountAsProgressAndStallsAreLocal(): void
	{
		$metadata = new Metadata();
		$rounds = [];
		$retry = static function (string $value, HookScope $scope) use (&$rounds, &$retry): ?Closure {
			$rounds[] = $scope->isStalled();
			$scope->metadata('result', $value);

			return count($rounds) < 4 ? $retry : null;
		};
		(new HookScope($metadata))->dispatch([$retry], 'done');
		self::assertSame([false, false, true], $rounds);

		(new HookScope($metadata))->dispatch([static function (bool $ok, HookScope $scope): void {
			self::assertFalse($scope->isStalled());
			self::assertSame('done', $scope->getMetadata('result'));
		}], true);
	}

	public function testFailureExpiresTheScopeWithoutDiscardingTheMessage(): void
	{
		$metadata = new Metadata();
		$scope = new HookScope($metadata);

		try {
			$scope->dispatch([static function (string $value, HookScope $scope): never {
				$scope->metadata('message', $value);

				throw new RuntimeException('failed');
			}], 'started');
			self::fail('Expected hook failure.');
		} catch (RuntimeException $failure) {
			self::assertSame('failed', $failure->getMessage());
		}

		self::assertSame('started', $metadata->get('message'));
		$this->expectException(LogicException::class);
		$scope->metadata('message', 'too late');
	}
}
