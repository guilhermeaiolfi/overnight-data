<?php

declare(strict_types=1);

namespace Tests\ON\Data\Fixture;

use ON\Data\Definition\Collection\CollectionDraft;

final class CustomCollectionDraft extends CollectionDraft
{
	protected function defaultRuntimeClass(): string
	{
		return CustomCollection::class;
	}
}
