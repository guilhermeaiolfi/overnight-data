<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support;

use InvalidArgumentException;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class SimpleServiceResolverTest extends TestCase
{
	public function testResolvesExplicitInstancesTransientFactoriesAndDependencyFreeConstructors(): void
	{
		$shared = new ResolverDependency('shared');
		$factoryCalls = 0;

		$resolver = new SimpleServiceResolver([
			ResolverDependency::class => $shared,
			ResolverWithDependency::class => static function (ServiceResolverInterface $services) use (&$factoryCalls): ResolverWithDependency {
				$factoryCalls++;

				return new ResolverWithDependency($services->resolve(ResolverDependency::class));
			},
		]);

		self::assertTrue($resolver->has(ResolverDependency::class));
		self::assertTrue($resolver->has(ResolverWithDependency::class));
		self::assertTrue($resolver->has(ResolverZeroArgService::class));
		self::assertTrue($resolver->has(ResolverOptionalArgService::class));
		self::assertFalse($resolver->has(ResolverContract::class));
		self::assertFalse($resolver->has(ResolverAbstractService::class));

		self::assertSame($shared, $resolver->resolve(ResolverDependency::class));
		self::assertSame($shared, $resolver->resolve(ResolverDependency::class));

		// Transient factory returns a distinct instance on every resolve().
		$first = $resolver->resolve(ResolverWithDependency::class);
		$second = $resolver->resolve(ResolverWithDependency::class);
		self::assertNotSame($first, $second);
		self::assertSame($shared, $first->dependency);
		self::assertSame($shared, $second->dependency);
		self::assertSame(2, $factoryCalls);

		// Dependency-free constructors instantiate cleanly without shared state.
		$zeroA = $resolver->resolve(ResolverZeroArgService::class);
		$zeroB = $resolver->resolve(ResolverZeroArgService::class);
		self::assertInstanceOf(ResolverZeroArgService::class, $zeroA);
		self::assertNotSame($zeroA, $zeroB);

		$opt = $resolver->resolve(ResolverOptionalArgService::class);
		self::assertSame('default', $opt->label);
	}

	public function testInstanceAndFactoryReplaceEachOtherAndBindInterfaces(): void
	{
		$resolver = new SimpleServiceResolver();
		$implA = new ResolverContractImpl('a');
		$implB = new ResolverContractImpl('b');

		$resolver->instance(ResolverContract::class, $implA);
		self::assertSame($implA, $resolver->resolve(ResolverContract::class));

		$resolver->factory(ResolverContract::class, static fn (): ResolverContract => new ResolverContractImpl('factory'));
		$fromFactory = $resolver->resolve(ResolverContract::class);
		self::assertInstanceOf(ResolverContractImpl::class, $fromFactory);
		self::assertSame('factory', $fromFactory->name);

		$resolver->instance(ResolverContract::class, $implB);
		self::assertSame($implB, $resolver->resolve(ResolverContract::class));
	}

	public function testRejectsInvalidRegistrationsAndUnresolvableServices(): void
	{
		$resolver = new SimpleServiceResolver();

		try {
			$resolver->instance('', new stdClass());
			self::fail('Expected empty service id to fail.');
		} catch (InvalidArgumentException) {
		}

		try {
			$resolver->instance(ResolverContract::class, new stdClass());
			self::fail('Expected mismatched instance type to fail.');
		} catch (InvalidArgumentException) {
		}

		try {
			$resolver->instance(stdClass::class, static fn (): stdClass => new stdClass());
			self::fail('Expected Closure passed to instance() to fail.');
		} catch (InvalidArgumentException) {
		}

		try {
			$resolver->resolve(ResolverWithDependency::class);
			self::fail('Expected constructor with required params to fail without registration.');
		} catch (RuntimeException) {
		}

		try {
			$resolver->resolve(ResolverAbstractService::class);
			self::fail('Expected abstract class to fail without registration.');
		} catch (RuntimeException) {
		}

		try {
			$resolver->resolve('Tests\\ON\\Data\\Support\\NonExistentServiceClass');
			self::fail('Expected unknown class to fail.');
		} catch (RuntimeException) {
		}

		$resolver->factory(ResolverContract::class, static fn (): object => new stdClass());

		try {
			$resolver->resolve(ResolverContract::class);
			self::fail('Expected factory returning wrong type to fail.');
		} catch (RuntimeException) {
		}

		$resolver->factory(ResolverDependency::class, static fn (ServiceResolverInterface $s): object => $s->resolve(ResolverDependency::class));
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Circular service factory resolution');
		$resolver->resolve(ResolverDependency::class);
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
