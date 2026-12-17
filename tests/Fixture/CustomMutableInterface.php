<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use ON\Data\Definition\Interface\MutableTextareaInterface;

final class CustomMutableInterface extends MutableTextareaInterface
{
	protected function defaultRuntimeClass(): string
	{
		return CustomInterface::class;
	}
}
