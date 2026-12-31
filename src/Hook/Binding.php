<?php

declare(strict_types=1);

namespace ON\Data\Hook;

use Closure;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;

/** @internal Invocation context for a single behavior registration. */
final readonly class Binding
{
	/**
	 * @param array<string, mixed> $options
	 * @param ?Closure(): DataRuntime $runtime
	 */
	public function __construct(
		public ?CollectionInterface $collection,
		public array $options,
		public mixed $user,
		public ?Closure $runtime = null,
	) {
	}

	/** Retain the registration on every continuation, even across stalled rounds. */
	public function wrap(Closure $handler): Closure
	{
		return function (mixed $subject, HookScope $scope) use ($handler): ?Closure {
			$scope->setBinding($this);

			try {
				$result = $handler($subject, $scope);

				return $result instanceof Closure ? $this->wrap($result) : null;
			} finally {
				$scope->setBinding(null);
			}
		};
	}
}
