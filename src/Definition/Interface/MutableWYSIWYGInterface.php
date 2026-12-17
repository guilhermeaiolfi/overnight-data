<?php

declare(strict_types=1);

namespace ON\Data\Definition\Interface;

use ON\Data\Definition\Internal\PlainData;
use ON\Data\Definition\MutableDefinitionInterface;

class MutableWYSIWYGInterface extends WYSIWYGInterface implements MutableDefinitionInterface
{
	use MutableInterfaceTrait;

	/**
	 * @param array<array-key, mixed> $toolbar
	 */
	public function toolbar(array $toolbar): static
	{
		$this->toolbar = PlainData::sanitizeArray($toolbar, static::class . '.toolbar');

		return $this;
	}

	public function folder(string $folder): static
	{
		$this->folder = $folder;

		return $this;
	}

	public function limit(int $limit): static
	{
		$this->limit = $limit;

		return $this;
	}

	protected function defaultRuntimeClass(): string
	{
		return WYSIWYGInterface::class;
	}
}
