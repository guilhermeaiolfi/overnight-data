<?php

declare(strict_types=1);

namespace ON\Data\ORM\Reconciliation;

use ON\Data\Record\Record;

/**
 * Explicit reason why a DTO path could not be fully reconciled after a confirmed COMMIT.
 */
enum ReconciliationIssueKind: string
{
	/** DTO property was edited after sync capture and preserved for the next flush(). */
	case LateLocalEdit = 'late_local_edit';

	/** Newly confirmed relation member has no DTO compatible with the projection (never leaks Record). */
	case UnrepresentableMember = 'unrepresentable_member';
}
