<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use Closure;
use InvalidArgumentException;
use ON\Data\DataRuntime;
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
use ON\Data\ORM\Behavior\DependentFieldGeneratorInterface;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\Enrichment;
use ON\Data\ORM\Hook\HooksInterface;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Support\FieldValues;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\Origin;
use ON\Data\Record\ValueRef;
use RuntimeException;

/** Runs PHP generators after ordinary assignments, before the command is frozen. */
final class FieldGenerators extends Behavior implements WriteBehaviorInterface
{
	public function register(HooksInterface $hooks, CollectionInterface $collection, array $options, mixed $user, DataRuntime $runtime): void
	{
		$fields = [];
		foreach ($collection->getFields() as $name => $field) {
			$config = $field->getGenerator();
			if ($config !== null && is_a($config['class'], PhpFieldGeneratorInterface::class, true)) {
				$fields[$name] = $field;
			}
		}
		if ($fields === []) {
			return;
		}

		$gateway = $runtime->getGateway();
		$hooks->on(CommandHook::Enrich, function (Command $command, Enrichment $scope) use ($fields, $gateway): ?Closure {
			$when = match ($command->kind) {
				ChangeOperation::Create => When::INSERT,
				ChangeOperation::Update => When::UPDATE,
				ChangeOperation::Delete => null,
			};
			if ($when === null) {
				return null;
			}
			$pending = array_filter($fields, static fn (FieldInterface $field): bool => $field->isGeneratedWhen($when));
			if ($pending === []) {
				return null;
			}

			// Let collection and session hooks supply explicit inputs before applying defaults.
			$scope->reportProgress();

			return fn (): ?Closure => $this->generate($command, $scope, $gateway, $when, $pending);
		});
	}

	/**
	 * @param array<string, FieldInterface> $pending
	 * @param array<string, PhpFieldGeneratorInterface> $generators
	 */
	private function generate(Command $command, Enrichment $scope, ConversionGateway $gateway, int $when, array $pending, array $generators = []): ?Closure
	{
		$collection = $command->getCollection();
		$record = $command->getRecord();
		$original = $record === null ? [] : $scope->getCurrent($record)->getFields();
		$changes = $command->values->getAll();
		$current = array_replace($original, $changes);
		$references = [];
		foreach ($current as $name => $value) {
			if ($value instanceof ValueRef) {
				$current[$name] = $scope->resolve($value);
				if ($current[$name] instanceof ValueRef) {
					unset($current[$name]);
					$references[] = $name;
				}
			}
		}

		$factory = new FieldGeneratorFactory();
		do {
			$count = count($pending);
			$reason = null;
			foreach ($pending as $name => $field) {
				if ($when === When::INSERT && (isset($changes[$name]) || isset($command->getAuthorizedValues()[$name]))) {
					unset($pending[$name]);

					continue;
				}

				$config = $field->getGenerator();
				$generator = $generators[$name] ??= $factory->create($config['class'], $config['arg']);
				if (! $generator instanceof PhpFieldGeneratorInterface) {
					throw new InvalidArgumentException("Expected a PHP generator for '{$collection->getName()}.{$name}'.");
				}

				$blocked = $references;
				if ($generator instanceof DependentFieldGeneratorInterface) {
					$blocked = [];
					foreach ($generator->dependencies() as $dependency) {
						$input = $collection->getField($dependency)
							?? throw new InvalidArgumentException("Unknown dependency '{$collection->getName()}.{$dependency}' of generator '{$name}'.");
						$database = $input->isDatabaseGenerated() && $input->isGeneratedWhen($when)
							&& ($when === When::UPDATE || ! isset($changes[$dependency]));
						if ($database || isset($pending[$dependency]) || ! array_key_exists($dependency, $current)) {
							$blocked[] = $dependency;
						}
					}
				}
				if ($blocked !== []) {
					$reason ??= "Unresolved field generator dependencies for '{$collection->getName()}.{$name}': " . implode(', ', $blocked) . '.';

					continue;
				}

				$value = $generator->generate(new GenerationContext(
					$collection,
					$field,
					FieldValues::toPhp($collection, $current, $gateway),
					$when,
					$config['arg'],
					FieldValues::toPhp($collection, $original, $gateway),
				));
				$current[$name] = $gateway->to(PhpRepresentation::class, $value, StorageRepresentation::class, LeafNodeResolution::fromField($field));
				$command->values->set($name, $current[$name], Origin::Behavior);
				unset($pending[$name], $generators[$name]);
			}
		} while ($pending !== [] && count($pending) < $count);

		return $reason === null ? null : $scope->retry(
			fn (): ?Closure => $this->generate($command, $scope, $gateway, $when, $pending, $generators),
			new RuntimeException($reason),
		);
	}
}
