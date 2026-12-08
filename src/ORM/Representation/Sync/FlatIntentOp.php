<?php

declare(strict_types=1);

namespace ON\Data\ORM\Representation\Sync;

use InvalidArgumentException;
use ON\Data\Key;

/**
 * Flat related-path intent recorded by IntentBuilder until sync().
 */
final class FlatIntentOp
{
	/**
	 * @param Key|array<string, mixed>|null $key
	 */
	public function __construct(
		private readonly string $path,
		private readonly RepresentationIntentLifecycle $operation,
		private readonly Key|array|null $key = null,
	) {
		if ($path === '') {
			throw new InvalidArgumentException('Flat intent path cannot be empty.');
		}
	}

	public function getPath(): string
	{
		return $this->path;
	}

	public function getLifecycle(): RepresentationIntentLifecycle
	{
		return $this->operation;
	}

	/**
	 * @return Key|array<string, mixed>|null
	 */
	public function getKey(): Key|array|null
	{
		return $this->key;
	}

	public function isCreate(): bool
	{
		return $this->operation === RepresentationIntentLifecycle::Create;
	}

	public function isUpdate(): bool
	{
		return $this->operation === RepresentationIntentLifecycle::Update;
	}
}
