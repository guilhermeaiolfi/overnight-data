<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\Database\QueryExecutorInterface;
use ON\Data\Query\SelectQuery;

/** @internal A retained query must not execute outside the hook that created it. */
final readonly class TransactionQueryExecutor implements QueryExecutorInterface
{
	public function __construct(private QueryExecutorInterface $executor, private Closure $check)
	{
	}

	public function fetchAll(SelectQuery $query): array
	{
		($this->check)();

		return $this->executor->fetchAll($query);
	}

	public function fetchOne(SelectQuery $query): ?array
	{
		($this->check)();

		return $this->executor->fetchOne($query);
	}

	public function iterate(SelectQuery $query): iterable
	{
		($this->check)();
		foreach ($this->executor->iterate($query) as $row) {
			($this->check)();
			yield $row;
		}
	}
}
