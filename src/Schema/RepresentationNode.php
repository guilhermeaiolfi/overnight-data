<?php

declare(strict_types=1);

namespace ON\Data\Schema;

/** One named child in a representation. Paths are local to their parent. */
interface RepresentationNode
{
	public function getPath(): string;
}
