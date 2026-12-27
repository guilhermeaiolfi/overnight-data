<?php

declare(strict_types=1);

namespace ON\Data\Mapper\Writer;

use LogicException;
use ON\Data\Mapper\Exception\InvalidMapTargetException;
use ON\Data\Mapper\Exception\MappingException;
use ON\Data\Mapper\MappingNode;
use ON\Data\Mapper\MappingOptions;
use ON\Data\Mapper\Metadata\ObjectProperties;
use ON\Data\Mapper\Policy\UnknownKeyPolicyInterface;
use ON\Data\Mapper\Representation\RepresentationInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;
use stdClass;
use Throwable;

final class ObjectWriter implements WriterInterface
{
	public static function canWrite(
		mixed $target,
		MappingOptions $options,
	): bool {
		if (is_object($target)) {
			$target = $target::class;
		}

		if (! is_string($target)) {
			return false;
		}

		if ($target === stdClass::class) {
			return true;
		}

		if (! class_exists($target)) {
			return false;
		}

		$reflection = $options->getGateway()->getMapperManager()->properties($target)->reflection;

		return self::unsupportedKind($reflection) === null;
	}

	public function createState(
		MappingNode $node,
	): WriterStateInterface {
		$state = new ObjectWriterState();
		$target = $node->getTarget();

		if (is_object($target)) {
			if ($node->getParent()?->isCollection()) {
				throw new InvalidMapTargetException('Use a class name to create a separate object for each collection item.');
			}
			$state->target = $target;

			return $state;
		}

		if ($target === stdClass::class) {
			$state->target = new stdClass();

			return $state;
		}

		$properties = $node->getOptions()->getGateway()->getMapperManager()->properties($target);
		$reflection = $properties->reflection;

		$kind = self::unsupportedKind($reflection);
		if ($kind !== null) {
			throw new MappingException("Cannot map to {$kind} target '{$target}'.");
		}
		if ($this->shouldDelayTargetCreation($properties)) {
			return $state;
		}

		try {
			$state->target = $reflection->newInstanceWithoutConstructor();

			return $state;
		} catch (Throwable $exception) {
			throw new MappingException(
				sprintf("Unable to instantiate '%s' without calling its constructor.", $reflection->getName()),
				0,
				$exception,
			);
		}
	}

	public function write(
		WriterStateInterface $state,
		string|int $name,
		mixed $value,
		MappingNode $node,
	): void {
		$objectState = $this->requireState($state);
		if ($objectState->target !== null) {
			$this->applyWrite($objectState->target, $name, $value, $node, $node->getOptions()->getUnknownKeyPolicy());

			return;
		}

		$objectState->values[$name] = $value;
		$objectState->writes[] = [
			'name' => $name,
			'value' => $value,
			'node' => $node,
		];
	}

	public function getResult(
		WriterStateInterface $state,
		MappingNode $node,
	): object {
		$objectState = $this->requireState($state);
		if ($objectState->target !== null) {
			return $objectState->target;
		}

		$target = $node->getTarget();
		if (! is_string($target) || $target === stdClass::class) {
			throw new MappingException('Unable to resolve object result for the requested target.');
		}

		$properties = $node->getOptions()->getGateway()->getMapperManager()->properties($target);
		$reflection = $properties->reflection;
		$unknownKeyPolicy = $node->getOptions()->getUnknownKeyPolicy();
		if ($unknownKeyPolicy !== null) {
			$this->handleUnknownBufferedKeys($objectState, $properties, $unknownKeyPolicy);
		}
		[$object, $consumed] = $this->instantiateUsingResolvedValues($reflection, $objectState->values);

		// The policy has already seen any unknown keys in these buffered writes.
		foreach ($objectState->writes as $write) {
			if (isset($consumed[(string) $write['name']])) {
				continue;
			}

			$this->applyWrite(
				target: $object,
				name: $write['name'],
				value: $write['value'],
				node: $write['node'],
			);
		}

		$objectState->target = $object;

		return $object;
	}

	private function requireState(WriterStateInterface $state): ObjectWriterState
	{
		if ($state instanceof ObjectWriterState) {
			return $state;
		}

		throw new LogicException('ObjectWriter requires ObjectWriterState.');
	}

	/** @param ReflectionClass<object> $reflection */
	private static function unsupportedKind(ReflectionClass $reflection): ?string
	{
		return match (true) {
			$reflection->isInterface() => 'interface',
			$reflection->isAbstract() => 'abstract',
			$reflection->isEnum() => 'enum',
			$reflection->implementsInterface(RepresentationInterface::class) => 'representation',
			default => null,
		};
	}

	private function shouldDelayTargetCreation(ObjectProperties $properties): bool
	{
		$constructor = $properties->reflection->getConstructor();

		return $constructor !== null && ($constructor->getNumberOfParameters() > 0 || $properties->isReadonlyTarget());
	}

	private function handleUnknownBufferedKeys(
		ObjectWriterState $state,
		ObjectProperties $properties,
		UnknownKeyPolicyInterface $policy,
	): void {
		$reflection = $properties->reflection;
		$parameterNames = [];
		foreach ($reflection->getConstructor()?->getParameters() ?? [] as $parameter) {
			$parameterNames[$parameter->getName()] = true;
		}

		$class = $reflection->getName();
		foreach ($state->writes as $write) {
			$name = $write['name'];
			if (! isset($parameterNames[$name]) && ! isset($properties->inputs[$name])) {
				$policy->handle($write['node']->getPath(), $class);
			}
		}
	}

	/**
	 * @param array<string|int, mixed> $valuesByName
	 *
	 * @return array{0: object, 1: array<string, true>}
	 */
	private function instantiateUsingResolvedValues(
		ReflectionClass $reflection,
		array $valuesByName,
	): array {
		$constructor = $reflection->getConstructor();
		if (! $constructor instanceof ReflectionMethod) {
			try {
				return [$reflection->newInstanceWithoutConstructor(), []];
			} catch (Throwable $exception) {
				throw new MappingException(
					sprintf("Unable to instantiate '%s' without calling its constructor.", $reflection->getName()),
					0,
					$exception,
				);
			}
		}

		$arguments = [];
		$consumed = [];

		foreach ($constructor->getParameters() as $parameter) {
			$name = $parameter->getName();
			if (array_key_exists($name, $valuesByName)) {
				$arguments[] = $valuesByName[$name];
				$consumed[$name] = true;

				continue;
			}

			if ($parameter->isDefaultValueAvailable()) {
				$arguments[] = $parameter->getDefaultValue();

				continue;
			}

			throw $this->missingConstructorParameter($reflection, $parameter);
		}

		try {
			return [$reflection->newInstanceArgs($arguments), $consumed];
		} catch (Throwable $exception) {
			throw new MappingException(
				sprintf("Unable to instantiate '%s' using constructor hydration.", $reflection->getName()),
				0,
				$exception,
			);
		}
	}

	private function applyWrite(
		object $target,
		string|int $name,
		mixed $value,
		MappingNode $node,
		?UnknownKeyPolicyInterface $unknownKeyPolicy = null,
	): void {
		if ($target::class === stdClass::class) {
			$target->{(string) $name} = $value;

			return;
		}

		$property = $node->getTargetProperty();
		if ($property?->getName() !== $name) {
			$property = $node->getTargetProperty($name);
		}
		if ($property === null) {
			if (array_key_exists($name, get_object_vars($target)) && ! isset($node->getOptions()->getGateway()->getMapperManager()->properties($target)->declared[$name])) {
				$target->{$name} = $value;

				return;
			}
			$unknownKeyPolicy?->handle($node->getPath(), $target::class);

			return;
		}

		self::assign($target, $property, $value, $node->getPath());
	}

	/**
	 * @internal Check an ordinary typed property while a transaction can still roll back.
	 * Use the same PHP assignment as the live write, without invoking application code.
	 */
	public function checkedValue(ObjectProperties $properties, ReflectionProperty $property, mixed $value): mixed
	{
		if ($property->getType() === null) {
			return $value;
		}
		$class = $properties->reflection;
		if ($class->hasMethod('__destruct') || $class->isInternal()
			|| (method_exists($property, 'getHooks') && $property->getHooks() !== [])) {
			return $value;
		}

		$instance = $class->newInstanceWithoutConstructor();
		self::assign($instance, $property, $value, $property->getName());

		return $property->getValue($instance);
	}

	private static function assign(object $target, ReflectionProperty $property, mixed $value, string $path): void
	{
		try {
			$property->setValue($target, $value);
		} catch (Throwable $exception) {
			throw new MappingException(sprintf(
				"Failed mapping '%s::$%s' at path '%s'. Expected type %s, got %s.",
				$target::class,
				$property->getName(),
				$path,
				$property->getType() ?? 'mixed',
				get_debug_type($value),
			), 0, $exception);
		}
	}

	/**
	 * @param ReflectionClass<object> $reflection
	 */
	private function missingConstructorParameter(
		ReflectionClass $reflection,
		ReflectionParameter $parameter,
	): MappingException {
		return new MappingException(
			sprintf(
				"Unable to resolve required constructor parameter '%s::__construct($%s)'.",
				$reflection->getName(),
				$parameter->getName(),
			),
		);
	}
}
