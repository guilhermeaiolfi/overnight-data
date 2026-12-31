<?php

declare(strict_types=1);

namespace Tests\ON\Data\Hook;

use Closure;
use LogicException;
use ON\Data\Hook\DispatchMode;
use ON\Data\Hook\HookDispatcher;
use ON\Data\Hook\HookScope;
use ON\Data\Hook\Metadata;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class HookDispatcherTest extends TestCase
{
	#[TestWith([DispatchMode::FailFast, ['first', 'failure']])]
	#[TestWith([DispatchMode::CollectErrors, ['first', 'failure', 'last', 'continuation']])]
	#[TestWith([DispatchMode::Independent, ['first', 'continuation', 'failure', 'last']])]
	public function testHandlerFailuresAndContinuationsFollowTheDeliveryMode(DispatchMode $mode, array $expected): void
	{
		$scope = new HookScope(new Metadata());
		$failure = new RuntimeException('failed');
		$events = [];
		$handlers = [
			static function () use (&$events): Closure {
				$events[] = 'first';

				return static function () use (&$events): void {
					$events[] = 'continuation';
				};
			},
			static function () use (&$events, $failure): never {
				$events[] = 'failure';

				throw $failure;
			},
			static function () use (&$events): void {
				$events[] = 'last';
			},
		];

		try {
			$errors = HookDispatcher::dispatch($handlers, null, $scope, mode: $mode);
			self::assertNotSame(DispatchMode::FailFast, $mode);
			self::assertSame([$failure], $errors);
		} catch (RuntimeException $error) {
			self::assertSame(DispatchMode::FailFast, $mode);
			self::assertSame($failure, $error);
		}

		self::assertSame($expected, $events);
		$this->expectException(LogicException::class);
		$scope->getMetadata('expired');
	}

	public function testNestedDeliveryCannotReuseOrExpireTheOuterScope(): void
	{
		$metadata = new Metadata();
		$scope = new HookScope($metadata);
		HookDispatcher::dispatch([static function (string $subject, HookScope $outer) use ($metadata): void {
			try {
				HookDispatcher::dispatch([], null, $outer);
				self::fail('A scope cannot be dispatched twice.');
			} catch (LogicException $error) {
				self::assertStringContainsString('only be dispatched once', $error->getMessage());
			}

			HookDispatcher::dispatch([static function (string $value, HookScope $inner): void {
				$inner->metadata('value', $value);
			}], $subject, new HookScope($metadata));
			self::assertSame($subject, $outer->getMetadata('value'));
		}], 'shared', $scope);

		$this->expectException(LogicException::class);
		HookDispatcher::dispatch([], null, $scope);
	}

	public function testProgressSignalsAndObservedChangesBothDeferAStall(): void
	{
		$state = 'initial';
		$rounds = [];
		$handler = static function (mixed $subject, HookScope $scope) use (&$rounds, &$state, &$handler): ?Closure {
			$rounds[] = $scope->isStalled();
			if (count($rounds) === 1) {
				$scope->reportProgress();
			} elseif (count($rounds) === 2) {
				$state = 'changed';
			}

			return count($rounds) < 5 ? $handler : null;
		};
		HookDispatcher::dispatch([$handler], null, new HookScope(new Metadata()), static function () use (&$state): string {
			return $state;
		});

		self::assertSame([false, false, false, true], $rounds);
	}
}
