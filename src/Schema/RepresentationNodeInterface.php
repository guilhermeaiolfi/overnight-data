<?php

declare(strict_types=1);

namespace ON\Data\Schema;

/** Paths are local to their parent. The root has the empty path. */
interface RepresentationNodeInterface
{
	public function getPath(): string;
}
