<?php

declare(strict_types=1);

namespace ON\Data\Repository;

use InvalidArgumentException;
use LogicException;
use ON\Data\Behavior\BehaviorResolver;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Registry;
use ON\Data\Key;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\FlushResult;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Data\Support\ServiceResolverInterface;
use ON\Data\Support\SimpleServiceResolver;
use UnitEnum;

/**
 * Standalone policy-, scope-, and behavior-aware collection CRUD facade backed by
 * a sealed {@see Registry} and {@see DataRuntime}.
 */
final readonly class RepositoryManager
{
	private CollectionReader $reader;
	private CollectionWriter $writer;

	public function __construct(
		private Registry $registry,
		private DataRuntime $runtime,
		private PolicyGate $authorization,
		private PolicyResolver $policies,
		private BehaviorResolver $behaviors,
		private QueryScopePlanner $scopes,
		private ?WriteValidatorInterface $validator = null,
		private bool $authorize = true,
	) {
		$this->reader = new CollectionReader($runtime, $authorization, $policies, $behaviors, $scopes);
		$this->writer = new CollectionWriter($authorization, $behaviors, $validator);
	}

	/**
	 * Convenience factory assembling default policy, behavior, and scope collaborators
	 * around a sealed {@see Registry} and {@see DataRuntime}.
	 */
	public static function fromRuntime(
		Registry $registry,
		DataRuntime $runtime,
		?ServiceResolverInterface $services = null,
		?WriteValidatorInterface $validator = null,
		?PolicyResolver $policies = null,
		?PolicyGate $authorization = null,
		?BehaviorResolver $behaviors = null,
		?QueryScopePlanner $scopes = null,
	): self {
		$services ??= new SimpleServiceResolver();
		$policies ??= new PolicyResolver($services);
		$authorization ??= new PolicyGate($policies);
		$behaviors ??= new BehaviorResolver($services);
		$scopes ??= new QueryScopePlanner($behaviors, $policies);

		return new self(
			$registry,
			$runtime,
			$authorization,
			$policies,
			$behaviors,
			$scopes,
			$validator,
		);
	}

	/** Return an immutable manager that bypasses collection policies while keeping behaviors and validation active. */
	public function withoutAuthorization(): self
	{
		if (! $this->authorize) {
			return $this;
		}

		return new self(
			$this->registry,
			$this->runtime,
			$this->authorization,
			$this->policies,
			$this->behaviors,
			$this->scopes,
			$this->validator,
			false,
		);
	}

	/**
	 * @param array<int|string, mixed> $fields
	 * @return list<array<string, mixed>>
	 */
	public function list(string $collection, array $fields = ['*'], mixed $user = null): array
	{
		$result = $this->read(new OperationContext($this->collection($collection), Action::List, $user, fields: $fields));
		assert(is_array($result));

		return $result;
	}

	/**
	 * @param Key|array<array-key, mixed>|int|string $key
	 * @param array<int|string, mixed> $fields
	 * @return array<string, mixed>|null
	 */
	public function get(string $collection, Key|array|int|string $key, array $fields = ['*'], mixed $user = null): ?array
	{
		$source = $this->collection($collection);

		return $this->read(new OperationContext($source, Action::Get, $user, $source->getKey($key), fields: $fields));
	}

	/**
	 * Reload a single record through a fresh ordinary {@see Action::Get} scope after a write.
	 * Returns null when the caller lacks {@see Action::Get} permission or the record is out of scope.
	 *
	 * @param Key|array<array-key, mixed>|int|string $key
	 * @param array<int|string, mixed> $fields
	 * @return array<string, mixed>|null
	 */
	public function reload(string $collection, Key|array|int|string $key, array $fields = ['*'], mixed $user = null): ?array
	{
		$source = $this->collection($collection);
		$reloaded = $this->reader->reload($source, $source->getKey($key), $user, $fields, $this->authorize);
		assert($reloaded === null || is_array($reloaded));

		return $reloaded;
	}

	/**
	 * @param array<string, mixed> $data
	 */
	public function create(string $collection, array $data, mixed $user = null): FlushResult
	{
		return $this->write(new OperationContext($this->collection($collection), Action::Create, $user, data: $data));
	}

	/**
	 * @param Key|array<array-key, mixed>|int|string $key
	 * @param array<string, mixed> $data
	 */
	public function update(string $collection, Key|array|int|string $key, array $data, mixed $user = null): FlushResult
	{
		$source = $this->collection($collection);

		return $this->write(new OperationContext($source, Action::Update, $user, $source->getKey($key), $data));
	}

	/**
	 * @param Key|array<array-key, mixed>|int|string $key
	 */
	public function delete(string $collection, Key|array|int|string $key, mixed $user = null): FlushResult
	{
		$source = $this->collection($collection);

		return $this->write(new OperationContext($source, Action::Delete, $user, $source->getKey($key)));
	}

	/**
	 * Translate a behavior-owned permission without accepting caller-supplied write values.
	 *
	 * @param Key|array<array-key, mixed>|int|string|null $key
	 * @param array<int|string, mixed>|null $fields
	 * @return array<array-key, mixed>|FlushResult|null
	 */
	public function perform(
		string $collection,
		UnitEnum $permission,
		mixed $user = null,
		Key|array|int|string|null $key = null,
		?array $fields = null,
	): array|FlushResult|null {
		$source = $this->collection($collection);
		$operation = $this->behaviors->operationFor($source, $permission) ?? throw AccessDeniedException::forUser($user);

		$read = $operation === Action::List || $operation === Action::Get;
		$needsKey = $operation !== Action::List && $operation !== Action::Create;
		if ($needsKey !== ($key !== null) || (! $read && $fields !== null)) {
			throw new InvalidArgumentException("Invalid key or selection for permission '$permission->name'.");
		}

		$context = new OperationContext(
			$source,
			$operation,
			$user,
			$key === null ? null : $source->getKey($key),
			fields: $fields ?? ($read ? ['*'] : []),
			permission: $permission,
		);

		return $read ? $this->read($context) : $this->write($context);
	}

	public function getReader(): CollectionReader
	{
		return $this->reader;
	}

	public function getWriter(): CollectionWriter
	{
		return $this->writer;
	}

	/**
	 * @return array<array-key, mixed>|null
	 */
	private function read(OperationContext $context): ?array
	{
		return $this->reader->run(
			$context,
			static function (SelectQuery $query, AuthorizedSelection $selection) use ($context): ?array {
				$selection->select($query);
				if ($context->key === null) {
					return array_map(
						static function (array $row) use ($selection): array {
							$exported = $selection->export($row);
							assert(is_array($exported));

							return $exported;
						},
						$query->fetchAll(),
					);
				}

				$row = $query->fetchOne($context->key);
				if ($row === null) {
					return null;
				}
				$exported = $selection->export($row);
				assert(is_array($exported));

				return $exported;
			},
			$this->authorize,
		);
	}

	private function write(OperationContext $context): FlushResult
	{
		return $this->writer->run($context, function (OperationContext $authorized) use ($context): FlushResult {
			$collection = $context->collection;
			$scopes = $this->scopes->planForWrite(
				$this->runtime->getScopeContext(),
				$collection,
				$context->data,
				$context,
				$this->authorize,
			);

			if ($context->key !== null) {
				// Also check owners with relation-only patches, which may emit no owner UPDATE.
				$query = $this->runtime->withScopeContext($scopes)->query($collection);
				$query->select(...array_map($query->field(...), $collection->getPrimaryKey()));
				if ($query->fetchOne($context->key) === null) {
					throw AccessDeniedException::forUser($context->user);
				}
			}

			$session = $this->runtime->session();
			if ($context->operation === Action::Delete) {
				$session->remove($session->identify($collection, $context->key));
			} else {
				if ($context->permission !== $context->operation && $context->operation === Action::Update && $context->data === []) {
					throw new LogicException("Behavior permission '{$context->permission->name}' must supply write data.");
				}
				$graph = new WriteGraph(
					$session,
					$this->authorization,
					$this->authorize,
					baselineRuntime: $this->runtime->withScopes(ScopeSet::empty()),
				);
				// Pending representation intents are weakly held until admitted.
				$root = $graph->stage($context, $authorized);
				$session->sync();
				$graph->populateRecordParents($context);
				unset($root);
			}

			return $this->writer->flush($session, $context, $scopes, validateDraft: false);
		}, $this->authorize);
	}

	private function collection(string $name): CollectionInterface
	{
		return $this->registry->getCollection($name) ?? throw new InvalidArgumentException("Unknown collection '$name'.");
	}
}
