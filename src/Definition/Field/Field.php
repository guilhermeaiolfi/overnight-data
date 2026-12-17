<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Exception\FieldException;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MetadataTrait;
use ON\Data\Support\DefinitionNode;

/**
 * Structurally read-only runtime field definition owned by {@see Collection}.
 *
 * Authoring fields extend this class via {@see MutableField}.
 */
class Field extends DefinitionNode implements FieldInterface
{
	use SchemaTrait;
	use MetadataTrait;

	protected ?string $column = null;

	protected ?string $type = null;

	protected ?string $alias = null;

	protected bool $required = false;

	protected ?bool $searchable = null;

	protected bool $sensible = false;

	protected ?string $generatedFromRelation = null;

	protected ?string $validation = null;

	/** @var array<string, string> */
	protected array $validationMessages = [];

	protected ?string $description = null;

	/** @var array<mixed>|string|null */
	protected array|string|null $typecast = null;

	protected function exportState(): array
	{
		return [
			'column' => $this->column,
			'type' => $this->type,
			'alias' => $this->alias,
			'required' => $this->required,
			'searchable' => $this->searchable,
			'sensible' => $this->sensible,
			'generatedFromRelation' => $this->generatedFromRelation,
			'validation' => $this->validation,
			'validationMessages' => $this->validationMessages,
			'description' => $this->description,
			'typecast' => $this->typecast,
			'metadata' => $this->exportMetadata(),
		] + $this->exportSchemaState();
	}

	protected function hydrateState(array $state): void
	{
		$this->column = isset($state['column']) && is_string($state['column']) ? $state['column'] : null;
		$this->type = isset($state['type']) && is_string($state['type']) ? $state['type'] : null;
		$this->alias = isset($state['alias']) && is_string($state['alias']) ? $state['alias'] : null;
		$this->required = (bool) ($state['required'] ?? false);
		$this->searchable = isset($state['searchable']) && is_bool($state['searchable']) ? $state['searchable'] : null;
		$this->sensible = (bool) ($state['sensible'] ?? false);
		$this->generatedFromRelation = isset($state['generatedFromRelation']) && is_string($state['generatedFromRelation'])
			? $state['generatedFromRelation']
			: null;
		$this->validation = isset($state['validation']) && is_string($state['validation']) ? $state['validation'] : null;
		if (isset($state['validationMessages']) && is_array($state['validationMessages'])) {
			/** @var array<string, string> $messages */
			$messages = PlainData::sanitizeArray($state['validationMessages'], sprintf('field.%s.validationMessages', $this->getName()));
			$this->validationMessages = $messages;
		} else {
			$this->validationMessages = [];
		}
		$this->description = isset($state['description']) && is_string($state['description']) ? $state['description'] : null;

		$typecast = $state['typecast'] ?? null;
		if (is_array($typecast)) {
			$this->typecast = PlainData::sanitizeArray($typecast, sprintf('field.%s.typecast', $this->getName()));
		} elseif (is_string($typecast)) {
			$this->typecast = $typecast;
		} else {
			$this->typecast = null;
		}

		$this->hydrateMetadata($state);
		$this->hydrateSchemaState($state);
	}

	public function getGeneratedFromRelation(): ?string
	{
		return $this->generatedFromRelation;
	}

	public function getAlias(): string
	{
		return $this->alias ?? $this->getName();
	}

	public function getType(): string
	{
		if ($this->type === null || $this->type === '') {
			$owner = $this->owner();
			$ownerName = $owner instanceof DefinitionNode ? $owner->getName() : '(unknown)';

			throw new FieldException('Field(' . $this->getName() . ') type must be set in definition: ' . $ownerName);
		}

		return $this->type;
	}

	public function getSensible(): bool
	{
		return $this->sensible;
	}

	public function getColumn(): string
	{
		return $this->column ?? $this->getName();
	}

	public function isRequired(): bool
	{
		return $this->required;
	}

	public function isSearchable(): ?bool
	{
		return $this->searchable;
	}

	public function hasTypecast(): bool
	{
		return $this->typecast !== null;
	}

	public function getTypecast(): array|string|null
	{
		return $this->typecast;
	}

	public function getValidation(): ?string
	{
		return $this->validation;
	}

	public function getValidationMessages(): array
	{
		return $this->validationMessages;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function getParent(): DefinitionInterface
	{
		$owner = $this->owner();

		if (! $owner instanceof DefinitionInterface) {
			throw new FieldException(sprintf("Field '%s' does not belong to a collection.", $this->getName()));
		}

		return $owner;
	}
}
