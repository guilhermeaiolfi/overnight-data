<?php

declare(strict_types=1);

namespace ON\Data\ORM\Hook;

use Closure;
use ON\Data\ORM\Execution\Outcome;

/** @implements HookPointInterface<Closure(list<Outcome>): (Closure|null|void)> */
enum ReportHook implements HookPointInterface
{
	/** Após esgotar todo trabalho (inclusive agendado em After), antes do COMMIT. */
	case BeforeCommit;

	/** Após COMMIT confirmado, antes de publicar na sessão. */
	case BeforeReconciliation;

	/** Após reconciliar RecordStore e representações rastreadas. */
	case AfterReconciliation;

	/** Após confirmação e reconciliação bem-sucedida. */
	case Committed;
}
