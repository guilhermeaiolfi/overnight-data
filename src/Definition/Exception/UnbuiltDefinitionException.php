<?php

declare(strict_types=1);

namespace ON\Data\Definition\Exception;

use LogicException;

/**
 * Thrown when an unbuilt authoring definition (such as a MutableCollection)
 * is passed to a runtime API that requires a built Registry definition.
 */
final class UnbuiltDefinitionException extends LogicException
{
}
