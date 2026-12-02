<?php

declare(strict_types=1);

namespace ON\Data\ORM;

use Closure;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\Sync\RepresentationIntent;
use ReflectionClass;
use ReflectionProperty;
use Throwable;

/**
 * In-memory savepoint capturing all session stores and tracked state objects in-place.
 *
 * @internal
 */
final class SessionCheckpoint
{
	/** @var array<class-string, array<string, ReflectionProperty>> */
	private static array $mutableProperties = [];

	/**
	 * @param list<array{0: RecordState, 1: array<string, mixed>}> $records
	 * @param list<array{0: object, 1: RepresentationState, 2: array<string, mixed>}> $representations
	 * @param list<array{0: RelationStateInterface, 1: array<string, mixed>}> $relations
	 * @param list<array{0: object, 1: RepresentationIntent, 2: array<string, mixed>}> $intents
	 * @param (Closure(): void)|null $restoreAssignments
	 */
	private function __construct(
		private readonly SessionContext $context,
		private readonly array $records,
		private readonly array $representations,
		private readonly array $relations,
		private readonly array $intents,
		private readonly ?Closure $restoreAssignments,
	) {
	}

	public static function capture(SessionContext $context): self
	{
		$records = [];
		foreach ($context->getRecords()->getAll() as $record) {
			$records[] = [$record, self::captureObject($record)];
		}

		$representations = [];
		foreach ($context->getRepresentations()->getAll() as $representation => $state) {
			$representations[] = [$representation, $state, self::captureObject($state)];
		}

		$relations = [];
		foreach ($context->getRelations()->getAll() as $relation) {
			$relations[] = [$relation, self::captureObject($relation)];
		}

		$intents = [];
		foreach ($context->getIntents()->getAll() as $representation => $intent) {
			$intents[] = [$representation, $intent, self::captureObject($intent)];
		}

		return new self($context, $records, $representations, $relations, $intents, $context->getRecords()->getAssignmentLog()?->checkpoint());
	}

	/**
	 * @template T
	 * @param Closure(): T $operation
	 * @return T
	 */
	public static function atomic(SessionContext $context, Closure $operation): mixed
	{
		$checkpoint = self::capture($context);

		try {
			return $operation();
		} catch (Throwable $exception) {
			$checkpoint->restore();

			throw $exception;
		}
	}

	public function restore(): void
	{
		$records = $this->context->getRecords();
		$records->clear();
		foreach ($this->records as [$record, $properties]) {
			self::restoreObject($record, $properties);
			$records->add($record);
		}

		$representations = $this->context->getRepresentations();
		$representations->clear();
		foreach ($this->representations as [$representation, $state, $properties]) {
			self::restoreObject($state, $properties);
			$representations->add($representation, $state);
		}

		$relations = $this->context->getRelations();
		$relations->clear();
		foreach ($this->relations as [$relation, $properties]) {
			self::restoreObject($relation, $properties);
			$relations->add($relation);
		}

		$intents = $this->context->getIntents();
		$intents->clear();
		foreach ($this->intents as [$representation, $intent, $properties]) {
			self::restoreObject($intent, $properties);
			$intents->set($representation, $intent);
		}

		($this->restoreAssignments)?->__invoke();
	}

	/** @return array<string, mixed> */
	private static function captureObject(object $object): array
	{
		$values = [];
		foreach (self::mutableProperties($object) as $key => $property) {
			if ($property->isInitialized($object)) {
				$values[$key] = $property->getValue($object);
			}
		}

		return $values;
	}

	/** @param array<string, mixed> $values */
	private static function restoreObject(object $object, array $values): void
	{
		foreach (self::mutableProperties($object) as $key => $property) {
			if (array_key_exists($key, $values)) {
				$property->setValue($object, $values[$key]);
			}
		}
	}

	/** @return array<string, ReflectionProperty> */
	private static function mutableProperties(object $object): array
	{
		$class = $object::class;
		if (isset(self::$mutableProperties[$class])) {
			return self::$mutableProperties[$class];
		}

		$properties = [];
		$reflection = new ReflectionClass($object);
		while ($reflection !== false) {
			foreach ($reflection->getProperties() as $property) {
				if (! $property->isStatic() && ! $property->isReadOnly()) {
					$properties[$property->getDeclaringClass()->getName() . '::' . $property->getName()] = $property;
				}
			}

			$reflection = $reflection->getParentClass();
		}

		return self::$mutableProperties[$class] = $properties;
	}
}
