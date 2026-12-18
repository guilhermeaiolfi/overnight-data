<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

/**
 * Custom permissions owned by {@see SoftDeletes} for inspecting, restoring,
 * and permanently purging soft-deleted rows.
 */
enum SoftDeletePermission
{
	case ViewTrashed;
	case Restore;
	case ForceDelete;
}
