<?php

declare(strict_types=1);

namespace Tests\ON\Data\Support\Relation;

use Closure;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Persistence\CommandInterface;
use ON\Data\ORM\Persistence\PersistenceContext;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\Persistence\RelationPersistencePlannerInterface;
use ON\Data\ORM\Relation\RelationStateInterface;
use ON\Data\ORM\Relation\ToManyRelationState;

final class RecordingRelationPersistencePlanner implements RelationPersistencePlannerInterface
{
	public static int $calls = 0;

	/** @var list<PersistenceContext> */
	public static array $contexts = [];

	/** @var list<RelationInterface> */
	public static array $relations = [];

	/** @var list<ToManyRelationState> */
	public static array $collections = [];

	/** @var list<RelationStateInterface> */
	public static array $changes = [];

	/** @var list<array{0: CommandInterface, 1: RecordState, 2: RelationInterface, 3: RelationStateInterface}> */
	public static array $commandEvents = [];

	/** @var (Closure(CommandInterface, RecordState, RelationInterface, RelationStateInterface): void)|null */
	public static ?Closure $onCommandCallback = null;

	/** @var (Closure(PersistenceContext, RelationInterface, RelationStateInterface): void)|null */
	public static ?Closure $onPlanCallback = null;

	public static bool $addCommand = false;

	public static ?string $mutateOwnerField = null;

	public static mixed $mutateOwnerValue = null;

	/** @var list<mixed> */
	public static array $observedOwnerValues = [];

	public static function reset(): void
	{
		self::$calls = 0;
		self::$contexts = [];
		self::$relations = [];
		self::$collections = [];
		self::$changes = [];
		self::$commandEvents = [];
		self::$onCommandCallback = null;
		self::$onPlanCallback = null;
		self::$addCommand = false;
		self::$mutateOwnerField = null;
		self::$mutateOwnerValue = null;
		self::$observedOwnerValues = [];
	}

	public function validate(RelationInterface $relation, RelationStateInterface $state): void
	{
	}

	public function plan(PersistenceContext $context, RelationInterface $relation, RelationStateInterface $change): void
	{
		++self::$calls;
		self::$contexts[] = $context;
		self::$relations[] = $relation;
		self::$changes[] = $change;

		if ($change instanceof ToManyRelationState) {
			self::$collections[] = $change;
		}

		if ($change->getOwner()->hasValue('name')) {
			self::$observedOwnerValues[] = $change->getOwner()->getValue('name');
		}

		if (self::$mutateOwnerField !== null) {
			$change->getOwner()->setValue(self::$mutateOwnerField, self::$mutateOwnerValue);
		}

		(self::$onPlanCallback)?->__invoke($context, $relation, $change);

		if (self::$addCommand) {
			$context->getCommands()->add(new TestCommand($change->getOwner()->getCollection()));
		}
	}

	public function onCommand(
		CommandInterface $command,
		RecordState $record,
		RelationInterface $relation,
		RelationStateInterface $change,
	): void {
		self::$commandEvents[] = [$command, $record, $relation, $change];
		if (self::$onCommandCallback !== null) {
			(self::$onCommandCallback)($command, $record, $relation, $change);
		}
	}
}
