<?php

declare(strict_types=1);

namespace ON\Data;

use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Persistence\CommandExecutorInterface;
use ON\Data\ORM\Persistence\FlushObserverInterface;
use ON\Data\ORM\Session;
use ON\Data\Query\DerivedSelectQuery;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationSchema;

final class DataRuntime
{
	private readonly ConversionGateway $gateway;

	private readonly ScopeContext $scopeContext;

	public function __construct(
		private readonly QueryExecutorInterface $queryExecutor,
		private readonly CommandExecutorInterface $commandExecutor,
		?ConversionGateway $gateway = null,
		ScopeSet|ScopeContext|null $scopes = null,
	) {
		$this->gateway = $gateway ?? ConversionGateway::createDefault();
		$this->scopeContext = $scopes instanceof ScopeContext
			? $scopes
			: ScopeContext::fromSet($scopes);
	}

	public function query(CollectionInterface|DerivedSelectQuery|RepresentationSchema $source): SelectQuery
	{
		if ($source instanceof RepresentationSchema) {
			return SelectQuery::fromSchema($source, $this->queryExecutor, $this->gateway, $this->scopeContext);
		}

		return new SelectQuery($source, $this->queryExecutor, $this->gateway, $this->scopeContext);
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
		return new self(
			$this->queryExecutor,
			$this->commandExecutor,
			$this->gateway,
			$scopes,
		);
	}

	public function withScopeContext(ScopeContext $scopeContext): self
	{
		return new self(
			$this->queryExecutor,
			$this->commandExecutor,
			$this->gateway,
			$scopeContext,
		);
	}

	public function getGateway(): ConversionGateway
	{
		return $this->gateway;
	}

	public function session(?FlushObserverInterface $observer = null): Session
	{
		return new Session($this->commandExecutor, observer: $observer, gateway: $this->gateway);
	}

	public function getCommandExecutor(): CommandExecutorInterface
	{
		return $this->commandExecutor;
	}
}
