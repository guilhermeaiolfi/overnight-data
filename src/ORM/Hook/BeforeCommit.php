<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

/** All commands have executed. This scope cannot schedule more work. */
final class BeforeCommit extends TransactionReads
{
}
