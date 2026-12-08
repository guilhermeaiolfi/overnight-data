<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use ON\Data\Mapper\Attribute\MapCollection;

final class TargetPostNestedDto
{
	public TargetAuthorDto $author;

	#[MapCollection(TargetAuthorDto::class)]
	public array $authors = [];

	public bool $active = true;
}
