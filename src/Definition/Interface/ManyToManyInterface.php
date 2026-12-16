<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class ManyToManyInterface extends AbstractInterface
{
	private string $type = 'list';

	private ?string $template = null;

	/** @var array<array-key, mixed>|null */
	private ?array $columns = null;

	private bool $allowCreation = false;

	private bool $allowSelection = false;

	private bool $allowDuplication = false;

	private bool $allowSearch = false;

	private bool $showLink = false;

	private int $itemsPerPage = 15;

	protected function exportState(): array
	{
		return [
			'type' => $this->type,
			'template' => $this->template,
			'columns' => $this->columns,
			'allow_creation' => $this->allowCreation,
			'allow_selection' => $this->allowSelection,
			'allow_duplication' => $this->allowDuplication,
			'allow_search' => $this->allowSearch,
			'show_link' => $this->showLink,
			'items_per_page' => $this->itemsPerPage,
		];
	}

	protected function hydrateState(array $state): void
	{
		if (array_key_exists('type', $state)) {
			$this->type = PlainData::requireString($state, 'type', static::class);
		}
		if (array_key_exists('template', $state)) {
			$this->template = PlainData::requireNullableString($state, 'template', static::class);
		}
		if (array_key_exists('columns', $state)) {
			$this->columns = PlainData::requireNullableArray($state, 'columns', static::class);
		}
		if (array_key_exists('allow_creation', $state)) {
			$this->allowCreation = PlainData::requireBool($state, 'allow_creation', static::class);
		}
		if (array_key_exists('allow_selection', $state)) {
			$this->allowSelection = PlainData::requireBool($state, 'allow_selection', static::class);
		}
		if (array_key_exists('allow_duplication', $state)) {
			$this->allowDuplication = PlainData::requireBool($state, 'allow_duplication', static::class);
		}
		if (array_key_exists('allow_search', $state)) {
			$this->allowSearch = PlainData::requireBool($state, 'allow_search', static::class);
		}
		if (array_key_exists('show_link', $state)) {
			$this->showLink = PlainData::requireBool($state, 'show_link', static::class);
		}
		if (array_key_exists('items_per_page', $state)) {
			$this->itemsPerPage = PlainData::requireInt($state, 'items_per_page', static::class);
		}
	}

	public function allowDuplication(bool $allowDuplication): static
	{
		$this->assertMutable('allowDuplication');
		$this->allowDuplication = $allowDuplication;

		return $this;
	}

	public function isAllowDuplication(): bool
	{
		return $this->allowDuplication;
	}

	public function showLink(bool $showLink): static
	{
		$this->assertMutable('showLink');
		$this->showLink = $showLink;

		return $this;
	}

	public function shouldShowLink(): bool
	{
		return $this->showLink;
	}

	public function allowCreation(bool $allowCreation): static
	{
		$this->assertMutable('allowCreation');
		$this->allowCreation = $allowCreation;

		return $this;
	}

	public function isAllowCreation(): bool
	{
		return $this->allowCreation;
	}

	public function allowSelection(bool $allowSelection): static
	{
		$this->assertMutable('allowSelection');
		$this->allowSelection = $allowSelection;

		return $this;
	}

	public function isAllowSelection(): bool
	{
		return $this->allowSelection;
	}

	public function allowSearch(bool $allowSearch): static
	{
		$this->assertMutable('allowSearch');
		$this->allowSearch = $allowSearch;

		return $this;
	}

	public function isAllowSearch(): bool
	{
		return $this->allowSearch;
	}

	public function itemsPerPage(int $itemsPerPage): static
	{
		$this->assertMutable('itemsPerPage');
		$this->itemsPerPage = $itemsPerPage;

		return $this;
	}

	public function getItemsPerPage(): int
	{
		return $this->itemsPerPage;
	}

	public function type(string $type): static
	{
		$this->assertMutable('type');
		$this->type = $type;

		return $this;
	}

	public function getType(): string
	{
		return $this->type;
	}

	public function template(?string $template): static
	{
		$this->assertMutable('template');
		$this->template = $template;

		return $this;
	}

	public function getTemplate(): ?string
	{
		return $this->template;
	}

	/**
	 * @param array<array-key, mixed>|null $columns
	 */
	public function columns(?array $columns): static
	{
		$this->assertMutable('columns');
		$this->columns = $columns !== null
			? PlainData::sanitizeArray($columns, static::class . '.columns')
			: null;

		return $this;
	}

	/**
	 * @return array<array-key, mixed>|null
	 */
	public function getColumns(): ?array
	{
		return $this->columns;
	}
}
