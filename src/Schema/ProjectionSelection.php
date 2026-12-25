<?php

declare(strict_types=1);

namespace ON\Data\Schema;

/** A request relative to the collection or relation where the caller selects it. */
interface ProjectionSelection
{
	public function getPath(): string;
}
