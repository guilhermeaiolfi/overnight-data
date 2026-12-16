<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use LogicException;
use ON\Data\Definition\Collection\CollectionDraft;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\Exception\FieldException;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MetadataTrait;
use ON\Data\Support\DefinitionNode;

class Field extends DefinitionNode implements FieldInterface
{
	use SchemaTrait;
	use MetadataTrait;

	private ?string $column = null;

	private ?string $type = null;

	private ?string $alias = null;

	private bool $required = false;

	private ?bool $searchable = null;

	private bool $sensible = false;

	private ?string $generatedFromRelation = null;

	private ?string $validation = null;

	/** @var array<string, string> */
	private array $validationMessages = [];

	private ?string $description = null;

	/** @var array<mixed>|string|null */
	private array|string|null $typecast = null;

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

	public function setGeneratedFromRelation(?string $relation_name): static
	{
		$this->assertMutable('setGeneratedFromRelation');
		$this->generatedFromRelation = $relation_name;

		return $this;
	}

	public function getGeneratedFromRelation(): ?string
	{
		return $this->generatedFromRelation;
	}

	public function alias(string $alias): static
	{
		$this->assertMutable('alias');
		$this->alias = $alias;

		return $this;
	}

	public function getAlias(): string
	{
		return $this->alias ?? $this->getName();
	}

	public function type(string $type): static
	{
		$this->assertMutable('type');
		$this->type = $type;

		return $this;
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

	public function sensible(bool $sensible): static
	{
		$this->assertMutable('sensible');
		$this->sensible = $sensible;
		if ($sensible) {
			$this->hidden(true);
		}

		return $this;
	}

	public function getSensible(): bool
	{
		return $this->sensible;
	}

	public function column(string $column): static
	{
		$this->assertMutable('column');
		$this->column = $column;

		return $this;
	}

	public function getColumn(): string
	{
		return $this->column ?? $this->getName();
	}

	public function required(bool $required): static
	{
		$this->assertMutable('required');
		$this->required = $required;

		return $this;
	}

	public function isRequired(): bool
	{
		return $this->required;
	}

	public function searchable(bool $searchable = true): static
	{
		$this->assertMutable('searchable');
		$this->searchable = $searchable;

		return $this;
	}

	public function isSearchable(): ?bool
	{
		return $this->searchable;
	}

	public function hasTypecast(): bool
	{
		return $this->typecast !== null;
	}

	/**
	 * @param array<mixed>|string|null $typecast
	 */
	public function typecast(array|string|null $typecast): static
	{
		$this->assertMutable('typecast');
		$this->typecast = is_array($typecast)
			? PlainData::sanitizeArray($typecast, sprintf('field.%s.typecast', $this->getName()))
			: $typecast;

		return $this;
	}

	public function getTypecast(): array|string|null
	{
		return $this->typecast;
	}

	/**
	 * Set validation rules (pipe-delimited string, e.g. 'required|email|max:255').
	 *
	 * @param array<string, string> $messages Custom messages keyed by rule shorthand
	 *                                        (e.g. 'required'), field name, field:rule, or rule.*
	 */
	public function validation(?string $rules, array $messages = []): static
	{
		$this->assertMutable('validation');
		if ($rules === null) {
			$this->validationMessages = [];
		} else {
			/** @var array<string, string> $sanitized */
			$sanitized = PlainData::sanitizeArray($messages, sprintf('field.%s.validationMessages', $this->getName()));
			$this->validationMessages = $sanitized;
		}
		$this->validation = $rules;

		return $this;
	}

	public function getValidation(): ?string
	{
		return $this->validation;
	}

	public function getValidationMessages(): array
	{
		return $this->validationMessages;
	}

	public function description(?string $description): static
	{
		$this->assertMutable('description');
		$this->description = $description;

		return $this;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function getParent(): DefinitionInterface
	{
		$owner = $this->owner();

		if (! $owner instanceof DefinitionInterface) {
			throw new FieldException(sprintf("Field '%s' does not belong to a built runtime collection.", $this->getName()));
		}

		return $owner;
	}

	public function end(): CollectionDraft
	{
		$owner = $this->owner();

		if (! $owner instanceof CollectionDraft) {
			throw new LogicException(sprintf("Field '%s' cannot navigate with end() outside authoring.", $this->getName()));
		}

		return $owner;
	}
}
