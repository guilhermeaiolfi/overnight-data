<?php

declare(strict_types=1);

namespace ON\Data\ORM\Relation;

use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Record\RecordState;

/** @internal Patches belong to the current members and follow the relation checkpoint. */
trait MemberWrites
{
	/** @var array<string, array{RecordState, array<string, mixed>|null}> */
	private array $memberWrites = [];

	/**
	 * @internal A null patch means an explicit delete.
	 * @param array<string, mixed>|null $patch
	 */
	public function stageMemberWrite(RecordState $target, ?array $patch): void
	{
		$id = $target->getStateHash();
		if (isset($this->memberWrites[$id])) {
			$previous = $this->memberWrites[$id][1];
			if ($previous === null || $patch === null) {
				throw new StateException('Cannot combine a member delete with another write.');
			}
			$patch = array_replace($previous, $patch);
		}
		$this->memberWrites[$id] = [$target, $patch];
	}

	/** @return array<string, array{RecordState, array<string, mixed>|null}> */
	public function getMemberWrites(): array
	{
		return $this->memberWrites;
	}

	/** @internal */
	public function clearMemberWrites(): void
	{
		$this->memberWrites = [];
	}
}
