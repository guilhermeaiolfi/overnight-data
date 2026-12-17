<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MutableDefinitionInterface;

class MutableManyToManyInterface extends ManyToManyInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	public function allowDuplication(bool $allowDuplication): static
	{
		$this->allowDuplication = $allowDuplication;

		return $this;
	}

	public function showLink(bool $showLink): static
	{
		$this->showLink = $showLink;

		return $this;
	}

	public function allowCreation(bool $allowCreation): static
	{
		$this->allowCreation = $allowCreation;

		return $this;
	}

	public function allowSelection(bool $allowSelection): static
	{
		$this->allowSelection = $allowSelection;

		return $this;
	}

	public function allowSearch(bool $allowSearch): static
	{
		$this->allowSearch = $allowSearch;

		return $this;
	}

	public function itemsPerPage(int $itemsPerPage): static
	{
		$this->itemsPerPage = $itemsPerPage;

		return $this;
	}

	public function type(string $type): static
	{
		$this->type = $type;

		return $this;
	}

	public function template(?string $template): static
	{
		$this->template = $template;

		return $this;
	}

	/**
	 * @param array<array-key, mixed>|null $columns
	 */
	public function columns(?array $columns): static
	{
		$this->columns = $columns !== null
			? PlainData::sanitizeArray($columns, static::class . '.columns')
			: null;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return ManyToManyInterface::class;
	}
}
