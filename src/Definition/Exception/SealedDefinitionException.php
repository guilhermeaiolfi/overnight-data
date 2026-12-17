<?php

declare(strict_types=1);

namespace ON\Data\Definition\Exception;

use LogicException;

/**
 * Thrown when attempting to mutate a definition that belongs to a built Registry.
 */
final class SealedDefinitionException extends LogicException
{
}
