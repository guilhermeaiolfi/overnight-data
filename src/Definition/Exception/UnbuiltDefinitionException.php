<?php

declare(strict_types=1);

namespace ON\Data\Definition\Exception;

use LogicException;

/**
 * Thrown when an unbuilt authoring definition is passed to a runtime API that requires a built Registry collection.
 */
final class UnbuiltDefinitionException extends LogicException
{
}
