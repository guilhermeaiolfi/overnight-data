<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\FieldGeneratorFactory;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;
use ON\Data\Definition\Field\Generator\When;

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
		$generatedValues = [];
		$currentValues = $values;

		foreach ($collection->getFields() as $field) {
			if (! $field->isGeneratedWhen($when) || $field->isDatabaseGenerated()) {
				continue;
			}

			$config = $field->getGenerator();
			if ($config === null) {
				continue;
			}

			$fieldName = $field->getName();
			if (
				$when === When::INSERT
				&& array_key_exists($fieldName, $currentValues)
				&& $currentValues[$fieldName] !== null
			) {
				continue;
			}

			$generator = $this->factory->create($config['class'], $config['arg']);
			if (! $generator instanceof PhpFieldGeneratorInterface) {
				continue;
			}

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
}
