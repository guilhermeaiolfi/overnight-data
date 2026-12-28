<?php

declare(strict_types=1);

namespace ON\Data\ORM\Behavior;

use ON\Data\Definition\Field\Generator\PhpFieldGeneratorInterface;

interface DependentFieldGeneratorInterface extends PhpFieldGeneratorInterface
{
	/** @return list<string> Required logical field names. An available null counts as a value. */
	public function dependencies(): array;
}
