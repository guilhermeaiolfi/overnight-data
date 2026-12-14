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

	private readonly ScopeSet $scopes;

	public function __construct(
		private readonly QueryExecutorInterface $queryExecutor,
		private readonly CommandExecutorInterface $commandExecutor,
		?ConversionGateway $gateway = null,
		?ScopeSet $scopes = null,
	) {
		$this->gateway = $gateway ?? ConversionGateway::createDefault();
		$this->scopes = $scopes ?? ScopeSet::empty();
	}

	public function query(CollectionInterface|DerivedSelectQuery|RepresentationSchema $source): SelectQuery
	{
		$scopeContext = ScopeContext::fromSet($this->scopes);

		if ($source instanceof RepresentationSchema) {
			return SelectQuery::fromSchema($source, $this->queryExecutor, $this->gateway, $scopeContext);
		}

		return new SelectQuery($source, $this->queryExecutor, $this->gateway, $scopeContext);
	}

	public function getScopes(): ScopeSet
	{
		return $this->scopes;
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
