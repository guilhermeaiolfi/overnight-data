<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use LogicException;
use ON\Data\Definition\Collection\MutableCollection;
use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\Internal\RuntimeClassTrait;
use ON\Data\Definition\MutableMetadataTrait;
use ON\Data\Definition\MutablePluginHostTrait;
use ON\Data\Support\DefinitionNode;

/**
 * Fluent authoring mutators shared by {@see MutableField} and custom mutable field subclasses.
 */
trait MutableFieldTrait
{
	use MutableSchemaTrait;
	use MutableMetadataTrait;
	use MutablePluginHostTrait;

	/** @use RuntimeClassTrait<FieldInterface> */
	use RuntimeClassTrait;

	private const string RUNTIME_TYPE = FieldInterface::class;

	private const string RUNTIME_KIND = 'field';

	public function setGeneratedFromRelation(?string $relation_name): static
	{
		$this->generatedFromRelation = $relation_name;

		return $this;
	}

	public function alias(string $alias): static
	{
		$this->alias = $alias;

		return $this;
	}

	public function type(string $type): static
	{
		$this->type = $type;

		return $this;
	}

	public function sensible(bool $sensible): static
	{
		$this->sensible = $sensible;
		if ($sensible) {
			$this->hidden(true);
		}

		return $this;
	}

	public function column(string $column): static
	{
		$this->column = $column;

		return $this;
	}

	public function required(bool $required): static
	{
		$this->required = $required;

		return $this;
	}

	public function searchable(bool $searchable = true): static
	{
		$this->searchable = $searchable;

		return $this;
	}

	/**
	 * @param array<mixed>|string|null $typecast
	 */
	public function typecast(array|string|null $typecast): static
	{
		$this->typecast = is_array($typecast)
			? PlainData::sanitizeArray($typecast, sprintf('field.%s.typecast', $this->getName()))
			: $typecast;

		return $this;
	}

	/**
	 * Set validation rules (pipe-delimited string, e.g. 'required|email|max:255').
	 *
	 * @param array<string, string> $messages Custom messages keyed by rule shorthand
	 *                                        (e.g. 'required'), field name, field:rule, or rule.*
	 */
	public function validation(?string $rules, array $messages = []): static
	{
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

	public function description(?string $description): static
	{
		$this->description = $description;

		return $this;
	}

	public function end(): MutableCollection
	{
		$owner = $this->owner();

		if (! $owner instanceof MutableCollection) {
			throw new LogicException(sprintf("Field '%s' cannot navigate with end() outside authoring.", $this->getName()));
		}

		return $owner;
	}

	/**
	 * @return class-string<FieldInterface&DefinitionNode>
	 */
	protected function defaultRuntimeClass(): string
	{
		return Field::class;
	}
}
