<?php

declare(strict_types=1);

namespace ON\Data;

use LogicException;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Operation\Execution;
use ON\Data\Operation\WriteValidatorInterface;
use ON\Data\ORM\Persistence\CommandExecutorInterface;
use ON\Data\ORM\Persistence\FlushObserverInterface;
use ON\Data\ORM\Session;
use ON\Data\Query\DerivedSelectQuery;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use UnitEnum;

final class DataRuntime
{
	private readonly ConversionGateway $gateway;

	private ScopeContext $scopeContext;
	private Execution $execution;
	private bool $hasServices;

	public function __construct(
		private readonly QueryExecutorInterface $queryExecutor,
		private readonly CommandExecutorInterface $commandExecutor,
		?ConversionGateway $gateway = null,
		ScopeSet|ScopeContext|null $scopes = null,
		?ServiceResolverInterface $services = null,
		?BehaviorResolver $behaviors = null,
	) {
		$explicitServices = $services ?? $behaviors?->getExplicitServices();
		$this->hasServices = $explicitServices !== null;
		$this->execution = new Execution($explicitServices ?? new SimpleServiceResolver(), behaviors: $behaviors);
		$this->gateway = $gateway ?? ConversionGateway::createDefault();
		$this->scopeContext = $scopes instanceof ScopeContext
			? $scopes
			: ScopeContext::fromSet($scopes);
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

	public function getBehaviors(): BehaviorResolver
	{
		return $this->execution->behaviors;
	}

	public function withBehaviors(BehaviorResolver $behaviors): self
	{
		$e = $this->execution;
		$behaviorServices = $behaviors->getExplicitServices();
		$services = $this->hasServices ? $e->services : ($behaviorServices ?? $e->services);
		$runtime = $this->configured(new Execution($services, $e->user, $e->authorize, $e->disabled, $e->validator, $e->validateDraft, $behaviors));
		$runtime->hasServices = $this->hasServices || $behaviorServices !== null;

		return $runtime;
	}

	public function withServices(ServiceResolverInterface $services): self
	{
		$e = $this->execution;
		$runtime = $this->configured(new Execution($services, $e->user, $e->authorize, $e->disabled, $e->validator, $e->validateDraft, $e->behaviors));
		$runtime->hasServices = true;

		return $runtime;
	}

	/** Null represents an anonymous caller, with policy checks enabled. */
	public function forUser(mixed $user): self
	{
		$e = $this->execution;

		return $this->configured(new Execution($e->services, $user, true, [], $e->validator, $e->validateDraft, $e->behaviors));
	}

	public function withoutAuthorization(): self
	{
		if (! $this->execution->authorize) {
			return $this;
		}
		$e = $this->execution;

		return $this->configured(new Execution($e->services, $e->user, false, $e->disabled, $e->validator, $e->validateDraft, $e->behaviors));
	}

	/** @param class-string ...$classes Omit the list to disable all runtime behaviors for maintenance. */
	public function withoutBehaviors(string ...$classes): self
	{
		$e = $this->execution;
		if ($e->authorize) {
			throw new LogicException('Only trusted runtimes can disable behaviors.');
		}
		$disabled = $classes === [] || $e->disabled === null ? null : [...$e->disabled, ...$classes];

		return $this->configured(new Execution($e->services, $e->user, false, $disabled, $e->validator, $e->validateDraft, $e->behaviors));
	}

	public function withValidator(?WriteValidatorInterface $validator, bool $validateDraft = false): self
	{
		$e = $this->execution;

		return $this->configured(new Execution($e->services, $e->user, $e->authorize, $e->disabled, $validator, $validateDraft, $e->behaviors));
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

	public function session(?FlushObserverInterface $observer = null): Session
	{
		return new Session(
			$this->commandExecutor,
			observer: $observer,
			gateway: $this->gateway,
			execution: $this->execution,
			queryFactory: fn (CollectionInterface $collection, ?ScopeContext $scopes): SelectQuery => new SelectQuery($collection, $this->queryExecutor, $this->gateway, $scopes),
			scopes: $this->scopeContext,
		);
	}

	public function getCommandExecutor(): CommandExecutorInterface
	{
		return $this->commandExecutor;
	}
}
