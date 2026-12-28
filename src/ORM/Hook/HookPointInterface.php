<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use UnitEnum;

/**
 * Contrato mínimo de ponto de extensão tipado.
 * Terceiros podem declarar seus próprios enums implementando HookPointInterface sem alterar HooksInterface::on().
 *
 * @template-covariant THandler of Closure
 */
interface HookPointInterface extends UnitEnum
{
}
