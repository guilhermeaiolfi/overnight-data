<?php

declare(strict_types=1);

namespace ON\Data\Definition\Relation;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Mapper\Mapping;

final class RelationKeyPairing
{
	private ?self $reversed = null;

	/**
	 * @var list<array{left: string, right: string}>
	 */
	private array $pairs;

	/**
	 * @param list<string> $leftFields
	 * @param list<string> $rightFields
	 */
	private function __construct(
		private readonly array $leftFields,
		private readonly array $rightFields,
	) {
		$this->pairs = array_map(
			static fn (string $left, string $right): array => ['left' => $left, 'right' => $right],
			$this->leftFields,
			$this->rightFields,
		);
	}

	/**
	 * @param list<string> $leftFields
	 * @param list<string> $rightFields
	 */
	public static function from(array $leftFields, array $rightFields): self
	{
		$leftFields = array_values($leftFields);
		$rightFields = array_values($rightFields);

		if ($leftFields === []) {
			throw new InvalidArgumentException('Relation key pairing requires at least one left field.');
		}

		if ($rightFields === []) {
			throw new InvalidArgumentException('Relation key pairing requires at least one right field.');
		}

		if (count($leftFields) !== count($rightFields)) {
			throw new InvalidArgumentException(sprintf(
				'Relation key pairing count mismatch: left has %d fields and right has %d.',
				count($leftFields),
				count($rightFields),
			));
		}

		return new self($leftFields, $rightFields);
	}

	public static function normalizeFields(string|array $fieldNames, string $context): array
	{
		$keys = is_array($fieldNames) ? array_values($fieldNames) : [$fieldNames];
		if ($keys === []) {
			throw new InvalidArgumentException("{$context} cannot be empty.");
		}

		$normalized = [];
		foreach ($keys as $fieldName) {
			$fieldName = (string) $fieldName;
			if ($fieldName === '') {
				throw new InvalidArgumentException("{$context} cannot contain empty key names.");
			}
			if (in_array($fieldName, $normalized, true)) {
				throw new InvalidArgumentException("{$context} cannot contain duplicate key '{$fieldName}'.");
			}
			$normalized[] = $fieldName;
		}

		return $normalized;
	}

	/**
	 * @return list<string>
	 */
	public function getLeftFields(): array
	{
		return $this->leftFields;
	}

	/**
	 * @return list<string>
	 */
	public function getRightFields(): array
	{
		return $this->rightFields;
	}

	/**
	 * @return list<array{left: string, right: string}>
	 */
	public function getPairs(): array
	{
		return $this->pairs;
	}

	/** @return array<string, string> Left field to right field. */
	public function getMap(): array
	{
		return array_combine($this->leftFields, $this->rightFields);
	}

	public function assertCompatible(CollectionInterface $source, CollectionInterface $target, ?string $relation = null): void
	{
		foreach ($this->pairs as ['left' => $left, 'right' => $right]) {
			$from = $source->getField($left);
			$to = $target->getField($right);
			if ($from === null || $to === null) {
				throw new RelationException("Unknown field in relation key '{$source->getName()}.{$left}' to '{$target->getName()}.{$right}'.");
			}
			if ($from->getType() === $to->getType()) {
				continue;
			}

			$mapper = Mapping::getDefaultGateway()->getMapperManager();
			$scalar = $mapper->getStorageScalarType($from);
			if ($scalar === null || $scalar !== $mapper->getStorageScalarType($to)) {
				throw new InvalidArgumentException(sprintf(
					'Relation%s expects %s.%s (%s) to match %s.%s (%s).',
					$relation === null ? '' : " {$source->getName()}.{$relation}",
					$source->getName(),
					$left,
					$from->getType(),
					$target->getName(),
					$right,
					$to->getType(),
				));
			}
		}
	}

	public function count(): int
	{
		return count($this->pairs);
	}

	public function isComposite(): bool
	{
		return $this->count() > 1;
	}

	public function reverse(): self
	{
		if ($this->reversed !== null) {
			return $this->reversed;
		}

		$reversed = new self($this->rightFields, $this->leftFields);
		$reversed->reversed = $this;

		return $this->reversed = $reversed;
	}
}
