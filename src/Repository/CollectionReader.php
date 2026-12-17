<?php

declare(strict_types=1);

namespace ON\Data\Repository;

use Closure;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Key;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\SelectQuery;

/**
 * Shared read lifecycle runner: PolicyGate -> AuthorizedSelection -> BehaviorResolver::run()
 * -> source-aware QueryScopePlanner -> scoped SelectQuery.
 */
final readonly class CollectionReader
{
	public function __construct(
		private DataRuntime $runtime,
		private PolicyGate $authorization,
		private PolicyResolver $policies,
		private BehaviorResolver $behaviors,
		private QueryScopePlanner $scopes,
	) {
	}

	/**
	 * Execute an authorized read operation with a recursive {@see AuthorizedSelection}
	 * and source-aware scoped {@see SelectQuery}.
	 *
	 * @template T
	 * @param Closure(SelectQuery, AuthorizedSelection): T $execute
	 * @param (Closure(AuthorizedSelection, list<string>): void)|null $afterAuthorize
	 * @param iterable<CollectionInterface> $additionalCollections Sources referenced only in filters or ordering.
	 * @return T
	 */
	public function run(
		OperationContext $context,
		Closure $execute,
		bool $authorize = true,
		?Closure $afterAuthorize = null,
		iterable $additionalCollections = [],
	): mixed {
		if ($authorize) {
			$this->authorization->authorize($context);
		}

		$selection = new AuthorizedSelection($context, $this->authorization, $this->policies, $authorize);
		if ($afterAuthorize !== null) {
			$readable = $authorize
				? $this->policies->readableFields($context)
				: $context->collection->getVisibleFields();
			$afterAuthorize($selection, $readable);
		}

		return $this->behaviors->run($context, function () use ($context, $selection, $authorize, $execute, $additionalCollections): mixed {
			$scopeContext = $this->scopes->plan(
				$this->runtime->getScopeContext(),
				[...$selection->collections(), ...$additionalCollections],
				$context->user,
				$context,
				$authorize,
			);

			$query = $this->runtime->withScopeContext($scopeContext)->query($context->collection);

			return $execute($query, $selection);
		});
	}

	/**
	 * Reload a single record through a fresh ordinary {@see Action::Get} scope after a write.
	 * Returns null when the caller lacks {@see Action::Get} permission or the record is out of scope.
	 * Explicit unreadable fields still throw AccessDeniedException when {@see Action::Get} is granted.
	 *
	 * @param array<int|string, mixed> $fields
	 * @param (Closure(CollectionInterface, array<string, mixed>): array<string, mixed>)|null $mapScalars
	 * @param (Closure(object, OperationContext): void)|null $onObject
	 * @param (Closure(AuthorizedSelection, list<string>): void)|null $afterAuthorize
	 * @return array<string, mixed>|object|null
	 */
	public function reload(
		CollectionInterface $collection,
		Key $key,
		mixed $user,
		array $fields = ['*'],
		bool $authorize = true,
		?Closure $mapScalars = null,
		bool $asObject = false,
		?Closure $onObject = null,
		?Closure $afterAuthorize = null,
	): array|object|null {
		if ($authorize && ! $this->authorization->can(new OperationContext($collection, Action::Get, $user, $key))) {
			return null;
		}

		$getContext = new OperationContext($collection, Action::Get, $user, $key, fields: $fields);

		return $this->run(
			$getContext,
			static function (SelectQuery $query, AuthorizedSelection $selection) use ($key, $mapScalars, $asObject, $onObject): array|object|null {
				$selection->select($query);
				$row = $query->fetchOne($key);

				return is_array($row) ? $selection->export($row, $mapScalars, $asObject, $onObject) : null;
			},
			$authorize,
			$afterAuthorize,
		);
	}
}
