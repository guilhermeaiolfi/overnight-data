<?php

declare(strict_types=1);

namespace ON\Data;

use LogicException;
use ON\Data\Behavior\BehaviorBundleInterface;
use ON\Data\Behavior\BehaviorSet;
use ON\Data\Database\Query\SelectExecutor;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Operation\Execution;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Query\DerivedSelectQuery;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use UnitEnum;

final class DataRuntime
{
	private ScopeContext $scopeContext;
	private Execution $execution;

	private function __construct(
		private readonly QueryExecutorInterface $queryExecutor,
		private readonly Database $database,
		private readonly ConversionGateway $gateway,
		ScopeSet|ScopeContext|null $scopes = null,
		?ServiceResolverInterface $services = null,
		BehaviorSet|BehaviorBundleInterface|null $behaviors = null,
	) {
		$this->execution = new Execution($services ?? new SimpleServiceResolver(), behaviors: $behaviors);
		$this->scopeContext = $scopes instanceof ScopeContext
			? $scopes
			: ScopeContext::fromSet($scopes);
	}

	public static function fromDatabase(
		Database $database,
		?ConversionGateway $gateway = null,
		ScopeSet|ScopeContext|null $scopes = null,
		?ServiceResolverInterface $services = null,
		BehaviorSet|BehaviorBundleInterface|null $behaviors = null,
	): self {
		$gateway ??= ConversionGateway::createDefault();

		return new self(new SelectExecutor($database, $gateway), $database, $gateway, $scopes, $services, $behaviors);
	}

	public function query(CollectionInterface|DerivedSelectQuery|RepresentationSchema $source, ?UnitEnum $permission = null): SelectQuery
	{
		if ($source instanceof RepresentationSchema) {
			return SelectQuery::fromSchema($source, $this->queryExecutor, $this->gateway, $this->scopeContext, $this->execution, $permission);
		}

		return new SelectQuery($source, $this->queryExecutor, $this->gateway, $this->scopeContext, $this->execution, $permission);
	}

	public function getScopes(): ScopeSet
	{
		return $this->scopeContext->getScopes();
	}

	public function getScopeContext(): ScopeContext
	{
		return $this->scopeContext;
	}

	public function withScopes(?ScopeSet $scopes): self
	{
		return $this->withScopeContext(ScopeContext::fromSet($scopes));
	}

	public function withScopeContext(ScopeContext $scopeContext): self
	{
		$runtime = clone $this;
		$runtime->scopeContext = $scopeContext;

		return $runtime;
	}

	public function getBehaviors(): BehaviorSet
	{
		return $this->execution->behaviors->getBehaviors();
	}

	public function withBehaviors(BehaviorSet|BehaviorBundleInterface $behaviors): self
	{
		$e = $this->execution;
		$current = $this->getBehaviors();
		$set = $behaviors instanceof BehaviorSet ? $behaviors : $current->with($behaviors);
		if ($e->authorize && ! $set->includes($current)) {
			throw new LogicException('Authorized runtimes can only add behaviors.');
		}

		return $this->configured(new Execution($e->services, $e->user, $e->authorize, $e->disabled, $set));
	}

	public function withServices(ServiceResolverInterface $services): self
	{
		$e = $this->execution;

		return $this->configured(new Execution($services, $e->user, $e->authorize, $e->disabled, $this->getBehaviors()));
	}

	/** Null represents an anonymous caller, with policy checks enabled. */
	public function forUser(mixed $user): self
	{
		$e = $this->execution;

		return $this->configured(new Execution($e->services, $user, true, [], $this->getBehaviors()));
	}

	public function withoutAuthorization(): self
	{
		if (! $this->execution->authorize) {
			return $this;
		}
		$e = $this->execution;

		return $this->configured(new Execution($e->services, $e->user, false, $e->disabled, $this->getBehaviors()));
	}

	/** @param class-string ...$classes Omit the list to disable all runtime behaviors for maintenance. */
	public function withoutBehaviors(string ...$classes): self
	{
		$e = $this->execution;
		if ($e->authorize) {
			throw new LogicException('Only trusted runtimes can disable behaviors.');
		}
		$disabled = $classes === [] || $e->disabled === null ? null : [...$e->disabled, ...$classes];

		return $this->configured(new Execution($e->services, $e->user, false, $disabled, $this->getBehaviors()));
	}

	private function configured(Execution $execution): self
	{
		$runtime = clone $this;
		$runtime->execution = $execution;

		return $runtime;
	}

	public function getGateway(): ConversionGateway
	{
		return $this->gateway;
	}

	/** @internal Physical connection for session composition and trusted behavior writes. */
	public function database(): Database
	{
		return $this->database;
	}

	public function session(?Registry $registry = null, BehaviorSet|BehaviorBundleInterface|null $behaviors = null): Session
	{
		$execution = $behaviors === null ? $this->execution : $this->withBehaviors($behaviors)->execution;

		return new Session(
			$this->database(),
			registry: $registry,
			services: $execution->services,
			queryExecutor: $this->queryExecutor,
			scopeContext: $this->scopeContext,
			execution: $execution,
			gateway: $this->gateway,
		);
	}
}
