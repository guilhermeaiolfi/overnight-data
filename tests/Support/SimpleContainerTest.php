<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use InvalidArgumentException;
use ON\Data\Support\SimpleContainer;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerExceptionInterface;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use stdClass;

final class SimpleContainerTest extends TestCase
{
	public function testSharedFactoriesAreLazyAndRefreshOnReconfiguration(): void
	{
		$calls = 0;
		$container = new SimpleContainer([ResolverDependency::class => new ResolverDependency('first')]);
		$container->shared(ResolverWithDependency::class, static function (ContainerInterface $services) use (&$calls): ResolverWithDependency {
			$calls++;

			return new ResolverWithDependency($services->get(ResolverDependency::class));
		});
		self::assertSame(0, $calls);
		$first = $container->get(ResolverWithDependency::class);
		self::assertSame($first, $container->get(ResolverWithDependency::class));
		self::assertSame(1, $calls);
		$replacement = new ResolverDependency('second');
		$container->instance(ResolverDependency::class, $replacement);
		self::assertSame($replacement, $container->get(ResolverWithDependency::class)->dependency);
		self::assertSame(2, $calls);
	}

	public function testResolvesExplicitInstancesTransientFactoriesAndDependencyFreeConstructors(): void
	{
		$shared = new ResolverDependency('shared');
		$factoryCalls = 0;

		$container = new SimpleContainer([
			ResolverDependency::class => $shared,
			ResolverWithDependency::class => static function (ContainerInterface $container) use (&$factoryCalls): ResolverWithDependency {
				$factoryCalls++;

				return new ResolverWithDependency($container->get(ResolverDependency::class));
			},
		]);

		self::assertTrue($container->has(ResolverDependency::class));
		self::assertTrue($container->has(ResolverWithDependency::class));
		self::assertTrue($container->has(ResolverZeroArgService::class));
		self::assertTrue($container->has(ResolverOptionalArgService::class));
		self::assertFalse($container->has(ResolverContract::class));
		self::assertFalse($container->has(ResolverAbstractService::class));

		self::assertSame($shared, $container->get(ResolverDependency::class));
		self::assertSame($shared, $container->get(ResolverDependency::class));

		// Transient factory returns a distinct instance on every resolve().
		$first = $container->get(ResolverWithDependency::class);
		$second = $container->get(ResolverWithDependency::class);
		self::assertNotSame($first, $second);
		self::assertSame($shared, $first->dependency);
		self::assertSame($shared, $second->dependency);
		self::assertSame(2, $factoryCalls);

		// Dependency-free constructors instantiate cleanly without shared state.
		$zeroA = $container->get(ResolverZeroArgService::class);
		$zeroB = $container->get(ResolverZeroArgService::class);
		self::assertInstanceOf(ResolverZeroArgService::class, $zeroA);
		self::assertNotSame($zeroA, $zeroB);

		$opt = $container->get(ResolverOptionalArgService::class);
		self::assertSame('default', $opt->label);
	}

	public function testInstanceAndFactoryReplaceEachOtherAndBindInterfaces(): void
	{
		$container = new SimpleContainer();
		$implA = new ResolverContractImpl('a');
		$implB = new ResolverContractImpl('b');

		$container->instance(ResolverContract::class, $implA);
		self::assertSame($implA, $container->get(ResolverContract::class));

		$container->factory(ResolverContract::class, static fn (): ResolverContract => new ResolverContractImpl('factory'));
		$fromFactory = $container->get(ResolverContract::class);
		self::assertInstanceOf(ResolverContractImpl::class, $fromFactory);
		self::assertSame('factory', $fromFactory->name);

		$container->instance(ResolverContract::class, $implB);
		self::assertSame($implB, $container->get(ResolverContract::class));
	}

	public function testMissingDependencyDoesNotMarkTheRegisteredEntryAsMissing(): void
	{
		$container = new SimpleContainer([
			'entry' => static fn (ContainerInterface $c) => $c->get('dependency'),
		]);
		self::assertTrue($container->has('entry'));
		self::assertFalse($container->has('dependency'));

		try {
			$container->get('entry');
			self::fail('Expected the missing dependency to prevent creation.');
		} catch (ContainerExceptionInterface $error) {
			self::assertNotInstanceOf(NotFoundExceptionInterface::class, $error);
			self::assertInstanceOf(NotFoundExceptionInterface::class, $error->getPrevious());
		}

		$dependency = new stdClass();
		$container->instance('dependency', $dependency);
		self::assertSame($dependency, $container->get('entry'));
	}

	public function testRejectsInvalidRegistrationsAndUnresolvableServices(): void
	{
		$container = new SimpleContainer();

		try {
			$container->instance('', new stdClass());
			self::fail('Expected empty service id to fail.');
		} catch (InvalidArgumentException) {
		}

		try {
			$container->instance(ResolverContract::class, new stdClass());
			self::fail('Expected mismatched instance type to fail.');
		} catch (InvalidArgumentException) {
		}

		try {
			$container->instance(stdClass::class, static fn (): stdClass => new stdClass());
			self::fail('Expected Closure passed to instance() to fail.');
		} catch (InvalidArgumentException) {
		}

		try {
			$container->get(ResolverWithDependency::class);
			self::fail('Expected constructor with required params to fail without registration.');
		} catch (NotFoundExceptionInterface) {
		}

		try {
			$container->get(ResolverAbstractService::class);
			self::fail('Expected abstract class to fail without registration.');
		} catch (NotFoundExceptionInterface) {
		}

		try {
			$container->get('Tests\\ON\\Data\\Support\\NonExistentServiceClass');
			self::fail('Expected unknown class to fail.');
		} catch (NotFoundExceptionInterface) {
		}

		$container->factory(ResolverContract::class, static fn (): object => new stdClass());

		try {
			$container->get(ResolverContract::class);
			self::fail('Expected factory returning wrong type to fail.');
		} catch (ContainerExceptionInterface) {
		}

		$container->factory(ResolverDependency::class, static fn (ContainerInterface $s): object => $s->get(ResolverDependency::class));
		$this->expectException(ContainerExceptionInterface::class);
		$this->expectExceptionMessage('Circular service factory resolution');
		$container->get(ResolverDependency::class);
	}
}

interface ResolverContract
{
}

final class ResolverContractImpl implements ResolverContract
{
	public function __construct(public readonly string $name)
	{
	}
}

final class ResolverDependency
{
	public function __construct(public readonly string $name)
	{
	}
}

final class ResolverWithDependency
{
	public function __construct(public readonly ResolverDependency $dependency)
	{
	}
}

final class ResolverZeroArgService
{
}

final class ResolverOptionalArgService
{
	public function __construct(public readonly string $label = 'default')
	{
	}
}

abstract class ResolverAbstractService
{
}
