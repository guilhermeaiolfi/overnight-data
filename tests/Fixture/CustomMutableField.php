<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use ON\Data\Definition\Field\MutableFieldTrait;
use ON\Data\Definition\MutableDefinitionInterface;

final class CustomMutableField extends CustomField implements MutableDefinitionInterface
{
	use MutableFieldTrait;

	protected function defaultRuntimeClass(): string
	{
		return CustomField::class;
	}
}
