<?php

declare(strict_types=1);

namespace ON\Data\Hook;

/** @internal */
enum DispatchMode
{
	/** Stop on the first thrown error. */
	case FailFast;
	/** Let observers cooperate in rounds, collecting their errors in order. */
	case CollectErrors;
	/** Run each handler and its continuations independently, even after a failure. */
	case Independent;
}
