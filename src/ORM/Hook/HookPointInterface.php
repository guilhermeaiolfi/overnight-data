<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use UnitEnum;

/**
 * Minimal contract for a typed extension point.
 * Third parties can declare their own enums implementing HookPointInterface without changing HooksInterface::on().
 *
 * @template-covariant THandler of Closure
 */
interface HookPointInterface extends UnitEnum
{
}
