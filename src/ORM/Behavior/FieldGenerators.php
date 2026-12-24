<?php

declare(strict_types=1);

namespace ON\Data\ORM\Behavior;

use Closure;
use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Field\Generator\FieldGeneratorFactory;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Planning\Attempt;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Planning\ValueRef;
use ON\Data\ORM\Support\FieldValues;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\Origin;
use RuntimeException;

/** Field generator work attached to one command, using the ordinary hook dispatcher. */
final class FieldGenerators
{
	/** @var array<string, FieldInterface> */
	private array $pending = [];

	/** @var array<string, PhpFieldGeneratorInterface> */
	private array $generators = [];

	/** @var array<string, array<string, bool>> true means an execution-time reference */
	private array $blocked = [];

	/** @var array<string, string> */
	private array $columns = [];

	/** @var array<string, string> Logical names to physical columns. */
	private array $databaseFields = [];

	private readonly int $when;
	private readonly CollectionInterface $collection;
	private ?FieldGeneratorFactory $factory = null;

	public function __construct(Command $command)
	{
		$this->collection = $command->collection();
		$this->when = match ($command->kind) {
			ChangeOperation::Create => When::INSERT,
			ChangeOperation::Update => When::UPDATE,
			ChangeOperation::Delete => 0,
		};
		if ($this->when === 0) {
			return;
		}

		foreach ($this->collection->getFields() as $field) {
			$name = $field->getName();
			$this->columns[$name] = $field->getColumn();
			if (! $field->isGeneratedWhen($this->when)) {
				continue;
			}
			if ($field->isDatabaseGenerated()) {
				$this->databaseFields[$name] = $field->getColumn();

				continue;
			}
			$config = $field->getGenerator();
			if (! $command->isFrozen() && $config !== null && is_a($config['class'], PhpFieldGeneratorInterface::class, true)) {
				$this->pending[$name] = $field;
			}
		}
	}

	/** @return list<string> */
	public function databaseColumns(): array
	{
		return array_values($this->databaseFields);
	}

	/**
	 * @param array<int, array<string, mixed>> $workingValues
	 * @return list<Closure>
	 */
	public function handlers(array $workingValues, ?FieldValues $executionValues = null): array
	{
		$handlers = [];
		foreach ($this->pending as $name => $field) {
			$handlers[] = $this->handler($name, $field, $workingValues, $executionValues);
		}

		return $handlers;
	}

	/** @param array<int, array<string, mixed>> $workingValues */
	private function handler(string $name, FieldInterface $field, array $workingValues, ?FieldValues $executionValues): Closure
	{
		return function (Command $cmd, Enrichment $scope) use ($name, $field, $workingValues, $executionValues): ?Closure {
			$values = $executionValues ?? $cmd->values;

			return $this->apply($name, $field, $values, $cmd, $scope, $workingValues)
				? null
				: $this->handler($name, $field, $workingValues, $executionValues);
		};
	}

	/**
	 * At a stable planning impasse, only a chain waiting on execution-time references may cross the boundary.
	 * An absent field or a dependency cycle fails before execution begins.
	 */
	public function hasDeferredWork(): bool
	{
		foreach ($this->pending as $name => $field) {
			if (! $this->canDefer($name, [])) {
				throw $this->unresolved($name);
			}
		}

		return $this->pending !== [];
	}

	/**
	 * @param array<string, mixed> $physical
	 * @param array<int, array<string, mixed>> $workingValues
	 * @return array<string, mixed>
	 */
	public function finish(Command $cmd, Attempt $attempt, array $physical, array $workingValues): array
	{
		if ($this->pending === []) {
			return $physical;
		}
		$values = new FieldValues();
		$values->set($physical);
		Enrichment::dispatch($this->handlers($workingValues, $values), $cmd, $attempt);
		$this->assertComplete();

		return $values->all();
	}

	private function assertComplete(): void
	{
		if ($this->pending !== []) {
			throw $this->unresolved(array_key_first($this->pending));
		}
	}

	/** @param array<int, array<string, mixed>> $workingValues */
	private function apply(
		string $name,
		FieldInterface $field,
		FieldValues $payload,
		Command $cmd,
		Enrichment $scope,
		array $workingValues,
	): bool {
		$changes = $this->logicalValues($payload->all());
		$column = $field->getColumn();
		if ($this->when === When::INSERT && (isset($changes[$name]) || isset($cmd->authorizedValues()[$column]))) {
			unset($this->pending[$name]);

			return true;
		}

		$config = $field->getGenerator();
		$generator = $this->generators[$name] ?? null;
		if ($generator === null) {
			$this->factory ??= new FieldGeneratorFactory();
			$generator = $this->factory->create($config['class'], $config['arg']);
			if (! $generator instanceof PhpFieldGeneratorInterface) {
				throw new InvalidArgumentException("Expected a PHP generator for '{$this->collection->getName()}.{$name}'.");
			}
			$this->generators[$name] = $generator;
		}
		$record = $cmd->record();
		$original = $this->logicalValues($record?->fields() ?? []);
		$provisional = $record === null ? [] : ($workingValues[spl_object_id($record)] ?? []);
		$current = array_replace($original, $this->logicalValues($provisional), $changes);
		$references = [];
		foreach ($current as $logical => $value) {
			if ($value instanceof ValueRef) {
				$found = false;
				$resolved = $value->read($workingValues[spl_object_id($value->record)] ?? [], $found);
				if ($found) {
					$current[$logical] = $resolved;
				} else {
					unset($current[$logical]);
					$references[$logical] = $scope->isCreating($value->record);
				}
			}
		}

		$blocked = $generator instanceof DependentFieldGenerator ? [] : $references;
		if ($generator instanceof DependentFieldGenerator) {
			foreach ($generator->dependencies() as $dependency) {
				if (! isset($this->columns[$dependency])) {
					throw new InvalidArgumentException("Unknown dependency '{$this->collection->getName()}.{$dependency}' of generator '{$name}'.");
				}
				$waitingOnThisWrite = isset($this->databaseFields[$dependency])
					&& ($this->when === When::UPDATE || ! isset($changes[$dependency]));
				if ($waitingOnThisWrite || isset($this->pending[$dependency])) {
					$blocked[$dependency] = false;
				} elseif (! array_key_exists($dependency, $current)) {
					$blocked[$dependency] = $references[$dependency] ?? false;
				}
			}
		}
		if ($blocked !== []) {
			$this->blocked[$name] = $blocked;

			return false;
		}

		$generated = $generator->generate(new GenerationContext(
			$this->collection,
			$field,
			$current,
			$this->when,
			$config['arg'],
			$original,
		));
		if ($payload->has($name)) {
			$payload->set($name, $generated, Origin::Behavior);
		}
		if (! $payload->has($name) || $payload->has($column)) {
			$payload->set($column, $generated, Origin::Behavior);
		}
		unset($this->pending[$name], $this->blocked[$name], $this->generators[$name]);

		return true;
	}

	/** @param array<string, true> $visiting */
	private function canDefer(string $name, array $visiting): bool
	{
		if (isset($visiting[$name])) {
			return false;
		}
		$visiting[$name] = true;
		foreach ($this->blocked[$name] as $dependency => $reference) {
			if (! $reference && (! isset($this->pending[$dependency]) || ! $this->canDefer($dependency, $visiting))) {
				return false;
			}
		}

		return true;
	}

	private function unresolved(string $name): RuntimeException
	{
		$dependencies = implode(', ', array_keys($this->blocked[$name]));

		return new RuntimeException("Unresolved field generator dependencies for '{$this->collection->getName()}.{$name}': {$dependencies}.");
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array<string, mixed>
	 */
	private function logicalValues(array $values): array
	{
		$logicalByColumn = array_flip($this->columns);
		$logicalValues = [];
		foreach ($values as $name => $value) {
			$logicalValues[isset($this->columns[$name]) ? $name : ($logicalByColumn[$name] ?? $name)] = $value;
		}

		return $logicalValues;
	}
}
