<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\Hook\HookScope;
use ON\Data\ORM\Execution\Outcome;

/** @implements HookPointInterface<Closure(list<Outcome>, HookScope): (Closure|null|void)> */
enum ReportHook implements HookPointInterface
{
	/** After all work is exhausted (including items scheduled in After), before COMMIT. */
	case BeforeCommit;

	/** After confirmed COMMIT, before publishing to the session. */
	case BeforeReconciliation;

	/** After reconciling RecordStore and tracked representations. */
	case AfterReconciliation;

	/** After commit confirmation and successful reconciliation. */
	case Committed;
}
