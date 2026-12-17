<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;

class ManyToManyInterface extends AbstractInterface
{
	protected string $type = 'list';

	protected ?string $template = null;

	/** @var array<array-key, mixed>|null */
	protected ?array $columns = null;

	protected bool $allowCreation = false;

	protected bool $allowSelection = false;

	protected bool $allowDuplication = false;

	protected bool $allowSearch = false;

	protected bool $showLink = false;

	protected int $itemsPerPage = 15;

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

	public function isAllowDuplication(): bool
	{
		return $this->allowDuplication;
	}

	public function shouldShowLink(): bool
	{
		return $this->showLink;
	}

	public function isAllowCreation(): bool
	{
		return $this->allowCreation;
	}

	public function isAllowSelection(): bool
	{
		return $this->allowSelection;
	}

	public function isAllowSearch(): bool
	{
		return $this->allowSearch;
	}

	public function getItemsPerPage(): int
	{
		return $this->itemsPerPage;
	}

	public function getType(): string
	{
		return $this->type;
	}

	public function getTemplate(): ?string
	{
		return $this->template;
	}

	/**
	 * @return array<array-key, mixed>|null
	 */
	public function getColumns(): ?array
	{
		return $this->columns;
	}
}
