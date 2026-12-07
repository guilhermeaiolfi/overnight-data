<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support\Relation;

use Closure;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowTarget;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationChange;

final class RecordingRelationPersistencePlanner implements RelationPersistencePlannerInterface
{
	public static int $calls = 0;

	/** @var list<RelationInterface> */
	public static array $relations = [];

	/** @var list<ToManyRelationChange> */
	public static array $collections = [];

	/** @var list<RelationChange> */
	public static array $changes = [];

	/** @var (Closure(RelationInterface, RelationChange): iterable<RowEffect>)|null */
	public static ?Closure $effectsCallback = null;

	public static bool $addCommand = false;

	public static ?string $mutateOwnerField = null;

	public static mixed $mutateOwnerValue = null;

	/** @var list<mixed> */
	public static array $observedOwnerValues = [];

	public static function reset(): void
	{
		self::$calls = 0;
		self::$relations = [];
		self::$collections = [];
		self::$changes = [];
		self::$effectsCallback = null;
		self::$addCommand = false;
		self::$mutateOwnerField = null;
		self::$mutateOwnerValue = null;
		self::$observedOwnerValues = [];
	}

	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
	}

	/**
	 * @return iterable<RowEffect>
	 */
	public function plan(RelationInterface $relation, RelationChange $change): iterable
	{
		++self::$calls;
		self::$relations[] = $relation;
		self::$changes[] = $change;

		if ($change instanceof ToManyRelationChange) {
			self::$collections[] = $change;
		}

		if ($change->getOwner()->hasValue('name')) {
			self::$observedOwnerValues[] = $change->getOwner()->getValue('name');
		}

		if (self::$effectsCallback !== null) {
			yield from (self::$effectsCallback)($relation, $change);

			return;
		}

		if (self::$mutateOwnerField !== null) {
			yield RowEffect::update($change->getOwner(), [
				self::$mutateOwnerField => self::$mutateOwnerValue,
			]);
		}

		if (self::$addCommand) {
			$collection = $change->getOwner()->getCollection();

			yield RowEffect::insert(
				RowTarget::unique($collection, ['id' => 999]),
				['id' => 999],
			);
		}
	}
}
