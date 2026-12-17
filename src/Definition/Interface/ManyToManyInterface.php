<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

class ManyToManyInterface extends AbstractInterface
{
	protected static function optionSchema(): array
	{
		return [
			'type' => ['string', 'list'],
			'template' => ['?string', null],
			'columns' => ['?array', null],
			'allow_creation' => ['bool', false],
			'allow_selection' => ['bool', false],
			'allow_duplication' => ['bool', false],
			'allow_search' => ['bool', false],
			'show_link' => ['bool', false],
			'items_per_page' => ['int', 15],
		];
	}

	public function allowDuplication(bool $allowDuplication): static
	{
		return $this->set('allow_duplication', $allowDuplication);
	}

	public function isAllowDuplication(): bool
	{
		return $this->getBool('allow_duplication');
	}

	public function showLink(bool $showLink): static
	{
		return $this->set('show_link', $showLink);
	}

	public function shouldShowLink(): bool
	{
		return $this->getBool('show_link');
	}

	public function allowCreation(bool $allowCreation): static
	{
		return $this->set('allow_creation', $allowCreation);
	}

	public function isAllowCreation(): bool
	{
		return $this->getBool('allow_creation');
	}

	public function allowSelection(bool $allowSelection): static
	{
		return $this->set('allow_selection', $allowSelection);
	}

	public function isAllowSelection(): bool
	{
		return $this->getBool('allow_selection');
	}

	public function allowSearch(bool $allowSearch): static
	{
		return $this->set('allow_search', $allowSearch);
	}

	public function isAllowSearch(): bool
	{
		return $this->getBool('allow_search');
	}

	public function itemsPerPage(int $itemsPerPage): static
	{
		return $this->set('items_per_page', $itemsPerPage);
	}

	public function getItemsPerPage(): int
	{
		return $this->getInt('items_per_page', 15);
	}

	public function type(string $type): static
	{
		return $this->set('type', $type);
	}

	public function getType(): string
	{
		return $this->getString('type', 'list');
	}

	public function template(?string $template): static
	{
		return $this->set('template', $template);
	}

	public function getTemplate(): ?string
	{
		return $this->getNullableString('template');
	}

	/**
	 * @param array<array-key, mixed>|null $columns
	 */
	public function columns(?array $columns): static
	{
		return $this->set('columns', $columns);
	}

	/**
	 * @return array<array-key, mixed>|null
	 */
	public function getColumns(): ?array
	{
		$value = $this->get('columns');

		return is_array($value) ? $value : null;
	}
}
