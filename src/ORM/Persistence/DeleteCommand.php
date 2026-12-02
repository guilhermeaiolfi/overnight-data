<?php

declare(strict_types=1);

namespace ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\Query\CollectionFieldSource;
use ON\Data\Query\Condition\ConditionInterface;

final class DeleteCommand extends ConditionalRowCommand
{
	/**
	 * @param array<string, mixed> $identity
	 * @param list<ConditionInterface> $conditions
	 */
	public function __construct(
		CollectionInterface $collection,
		array $identity,
		?ExpectedAffectedRows $expectedAffectedRows = null,
		array $conditions = [],
		?CollectionFieldSource $fieldSource = null,
	) {
		if ($identity === []) {
			throw new InvalidCommandException('Delete command identity cannot be empty.');
		}

		parent::__construct($collection, 'Delete', ['identity' => $identity], $expectedAffectedRows, $conditions, $fieldSource);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getIdentity(): array
	{
		return $this->slots['identity'];
	}

	/**
	 * @param array<string, mixed> $identity
	 */
	public function setIdentity(array $identity): void
	{
		$this->slots['identity'] = $identity;
	}
}
