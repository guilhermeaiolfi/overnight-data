<?php

declare(strict_types=1);

namespace ON\Data\Definition\Field;

use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\DefinitionInterface;
use ON\Data\Definition\DefinitionNode;
use ON\Data\Definition\Exception\FieldException;
use ON\Data\Definition\MetadataTrait;

/**
 * Field definition within a {@see Collection}.
 */
class Field extends DefinitionNode implements FieldInterface
{
	use SchemaTrait;
	use MetadataTrait;

	public function setGeneratedFromRelation(?string $relation_name): static
	{
		return $this->set('generatedFromRelation', $relation_name);
	}

	public function getGeneratedFromRelation(): ?string
	{
		return $this->getNullableString('generatedFromRelation');
	}

	public function alias(string $alias): static
	{
		return $this->set('alias', $alias);
	}

	public function getAlias(): string
	{
		return $this->getNullableString('alias') ?? $this->getName();
	}

	public function type(string $type): static
	{
		return $this->set('type', $type);
	}

	public function hasType(): bool
	{
		$type = $this->getNullableString('type');

		return $type !== null && $type !== '';
	}

	public function getType(): string
	{
		$type = $this->getNullableString('type');
		if ($type === null || $type === '') {
			throw new FieldException('Field(' . $this->getName() . ') type must be set in definition: ' . $this->getParent()->getName());
		}

		return $type;
	}

	public function sensible(bool $sensible): static
	{
		if ($sensible) {
			return $this->setMany([
				'sensible' => true,
				'hidden' => true,
			]);
		}

		return $this->set('sensible', false);
	}

	public function getSensible(): bool
	{
		return $this->getBool('sensible');
	}

	public function column(string $column): static
	{
		return $this->set('column', $column);
	}

	public function getColumn(): string
	{
		return $this->getNullableString('column') ?? $this->getName();
	}

	public function required(bool $required): static
	{
		return $this->set('required', $required);
	}

	public function isRequired(): bool
	{
		return $this->getBool('required');
	}

	public function searchable(bool $searchable = true): static
	{
		return $this->set('searchable', $searchable);
	}

	public function isSearchable(): ?bool
	{
		return $this->getNullableBool('searchable');
	}

	public function hasTypecast(): bool
	{
		return $this->get('typecast') !== null;
	}

	/**
	 * @param array<mixed>|string|null $typecast
	 */
	public function typecast(array|string|null $typecast): static
	{
		return $this->set('typecast', $typecast);
	}

	/**
	 * @return array<mixed>|string|null
	 */
	public function getTypecast(): array|string|null
	{
		$value = $this->get('typecast');

		return is_array($value) || is_string($value) || $value === null ? $value : null;
	}

	/**
	 * Set validation rules (pipe-delimited string, e.g. 'required|email|max:255').
	 *
	 * @param array<string, string> $messages Custom messages keyed by rule shorthand
	 *                                        (e.g. 'required'), field name, field:rule, or rule.*
	 */
	public function validation(?string $rules, array $messages = []): static
	{
		$this->assertMutable();

		if ($rules === null) {
			return $this->setMany([
				'validation' => null,
				'validationMessages' => [],
			]);
		}

		return $this->setMany([
			'validation' => $rules,
			'validationMessages' => $messages,
		]);
	}

	public function getValidation(): ?string
	{
		return $this->getNullableString('validation');
	}

	/**
	 * @return array<string, string>
	 */
	public function getValidationMessages(): array
	{
		/** @var array<string, string> $messages */
		$messages = $this->getArray('validationMessages');

		return $messages;
	}

	public function description(?string $description): static
	{
		return $this->set('description', $description);
	}

	public function getDescription(): ?string
	{
		return $this->getNullableString('description');
	}

	public function getParent(): DefinitionInterface
	{
		$owner = $this->owner();

		if (! $owner instanceof DefinitionInterface) {
			throw new FieldException(sprintf("Field '%s' parent is invalid.", $this->getName()));
		}

		return $owner;
	}

	public function end(): Collection
	{
		$owner = $this->owner();

		if (! $owner instanceof Collection) {
			throw new FieldException(sprintf("Field '%s' parent must be a %s.", $this->getName(), Collection::class));
		}

		return $owner;
	}
}
