<?php

declare(strict_types=1);

namespace ON\Data\Behavior;

use InvalidArgumentException;

class ActorId
{
	public function resolve(mixed $user): int|string|null
	{
		if ($user === null || is_int($user) || is_string($user)) {
			return $user;
		}

		if (is_object($user) && is_callable([$user, 'getId'])) {
			$id = $user->getId();
			if ($id === null || is_int($id) || is_string($id)) {
				return $id;
			}

			throw new InvalidArgumentException(sprintf(
				'ActorId::resolve() expects getId() to return int, string, or null; %s returned.',
				get_debug_type($id),
			));
		}

		throw new InvalidArgumentException('Bind an ActorId resolver for this identity type.');
	}
}
