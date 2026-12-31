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
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Support\FieldValues;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\Origin;
use ON\Data\Record\ValueRef;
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

	/** @var array<string, string> Database-generated fields. */
	private array $databaseFields = [];

	private readonly int $when;
	private readonly CollectionInterface $collection;
	private ?FieldGeneratorFactory $factory = null;

	public function __construct(Command $command, private readonly ConversionGateway $gateway)
	{
		$this->collection = $command->getCollection();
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
			if (! $field->isGeneratedWhen($this->when)) {
				continue;
			}
			if ($field->isDatabaseGenerated()) {
				$this->databaseFields[$name] = $name;

				continue;
			}
			$config = $field->getGenerator();
			if (! $command->isFrozen() && $config !== null && is_a($config['class'], PhpFieldGeneratorInterface::class, true)) {
				$this->pending[$name] = $field;
			}
		}
	}

	/** @return list<string> */
	public function databaseFields(): array
	{
		return array_values($this->databaseFields);
	}

	/** @return list<Closure> */
	public function handlers(): array
	{
		$handlers = [];
		foreach ($this->pending as $name => $field) {
			$handlers[] = $this->handler($name, $field);
		}

		return $handlers;
	}

	private function handler(string $name, FieldInterface $field): Closure
	{
		return function (Command $cmd, Enrichment $scope) use ($name, $field): ?Closure {
			return $this->apply($name, $field, $cmd->values, $cmd, $scope) ? null : $this->handler($name, $field);
		};
	}

	public function assertComplete(): void
	{
		if ($this->pending !== []) {
			throw $this->unresolved(array_key_first($this->pending));
		}
	}

	private function apply(
		string $name,
		FieldInterface $field,
		FieldValues $payload,
		Command $cmd,
		Enrichment $scope,
	): bool {
		$changes = $payload->getAll();
		if ($this->when === When::INSERT && (isset($changes[$name]) || isset($cmd->getAuthorizedValues()[$name]))) {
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
		$record = $cmd->getRecord();
		$record = $record === null ? null : $scope->getCurrent($record);
		$original = $record?->getFields() ?? [];
		$current = array_replace($original, $changes);
		$references = [];
		foreach ($current as $logical => $value) {
			if ($value instanceof ValueRef) {
				$resolved = $scope->resolve($value);
				if (! $resolved instanceof ValueRef) {
					$current[$logical] = $resolved;
				} else {
					unset($current[$logical]);
					$references[$logical] = $scope->isCreating($value->record);
				}
			}
		}

		$blocked = $generator instanceof DependentFieldGeneratorInterface ? [] : $references;
		if ($generator instanceof DependentFieldGeneratorInterface) {
			foreach ($generator->dependencies() as $dependency) {
				if (! $this->collection->hasField($dependency)) {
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
			FieldValues::toPhp($this->collection, $current, $this->gateway),
			$this->when,
			$config['arg'],
			FieldValues::toPhp($this->collection, $original, $this->gateway),
		));
		$payload->set($name, $this->gateway->to(
			PhpRepresentation::class,
			$generated,
			StorageRepresentation::class,
			LeafNodeResolution::fromField($field),
		), Origin::Behavior);
		unset($this->pending[$name], $this->blocked[$name], $this->generators[$name]);

		return true;
	}

	private function unresolved(string $name): RuntimeException
	{
		$dependencies = implode(', ', array_keys($this->blocked[$name]));

		return new RuntimeException("Unresolved field generator dependencies for '{$this->collection->getName()}.{$name}': {$dependencies}.");
	}
}
