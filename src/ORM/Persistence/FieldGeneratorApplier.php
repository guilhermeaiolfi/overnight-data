<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\FieldInterface;
use ON\Data\Definition\Field\Generator\FieldGeneratorFactory;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\RuntimeDefinition;

/**
 * Applies PHP field generators onto row write payloads before command execution.
 */
final class FieldGeneratorApplier
{
	public function __construct(
		private readonly FieldGeneratorFactory $factory = new FieldGeneratorFactory(),
	) {
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, mixed> $existingValues
	 * @param array<string, mixed> $originalValues
	 * @return array<string, mixed> Newly generated field values only.
	 */
	public function generate(
		CollectionInterface $collection,
		array $values,
		int $when,
		array $existingValues = [],
		array $originalValues = [],
	): array {
		RuntimeDefinition::assertBuilt($collection, 'FieldGeneratorApplier::generate()');
		$generatedValues = [];
		$currentValues = $values;

		foreach ($collection->getFields() as $field) {
			$config = $this->eligiblePhpGeneratorConfig($field, $currentValues, $when);
			if ($config === null) {
				continue;
			}

			$generator = $this->factory->create($config['class'], $config['arg']);
			if (! $generator instanceof PhpFieldGeneratorInterface) {
				continue;
			}

			$fieldName = $field->getName();
			$generated = $generator->generate(new GenerationContext(
				$collection,
				$field,
				array_replace($existingValues, $currentValues),
				$when,
				$config['arg'],
				$originalValues,
			));

			$generatedValues[$fieldName] = $generated;
			$currentValues[$fieldName] = $generated;
		}

		return $generatedValues;
	}

	/**
	 * Returns field names whose values will be supplied by PHP or database generators
	 * when the write executes.
	 *
	 * @param array<string, mixed> $values
	 * @return list<string>
	 */
	public function pendingFieldNames(CollectionInterface $collection, array $values, int $when): array
	{
		RuntimeDefinition::assertBuilt($collection, 'FieldGeneratorApplier::pendingFieldNames()');
		$pending = [];

		foreach ($collection->getFields() as $field) {
			if (! $field->isGeneratedWhen($when)) {
				continue;
			}

			$fieldName = $field->getName();
			if ($field->isDatabaseGenerated()) {
				if ($when !== When::INSERT || ! $this->hasExplicitValue($values, $fieldName)) {
					$pending[] = $fieldName;
				}

				continue;
			}

			if ($this->eligiblePhpGeneratorConfig($field, $values, $when) !== null) {
				$pending[] = $fieldName;
			}
		}

		return $pending;
	}

	/**
	 * @param array<string, mixed> $values
	 * @return array{class: class-string<PhpFieldGeneratorInterface>, arg: mixed, when: int}|null
	 */
	private function eligiblePhpGeneratorConfig(FieldInterface $field, array $values, int $when): ?array
	{
		if (! $field->isGeneratedWhen($when) || $field->isDatabaseGenerated()) {
			return null;
		}

		$config = $field->getGenerator();
		if ($config === null || ! is_a($config['class'], PhpFieldGeneratorInterface::class, true)) {
			return null;
		}

		if ($when === When::INSERT && $this->hasExplicitValue($values, $field->getName())) {
			return null;
		}

		return $config;
	}

	/**
	 * @param array<string, mixed> $values
	 */
	private function hasExplicitValue(array $values, string $fieldName): bool
	{
		return array_key_exists($fieldName, $values) && $values[$fieldName] !== null;
	}
}
