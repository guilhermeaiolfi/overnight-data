<?php

declare(strict_types=1);

namespace ON\Data\ORM\Behavior;

use Closure;
use DateTimeImmutable;
use ON\Data\ORM\Hook\Hooks;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Planning\Command;
use function ON\Data\ORM\Support\collectionFieldColumn;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\Origin;
use UnitEnum;
use WeakMap;

/**
 * Behavior independente de soft deletes.
 * Em PlanHook::Plan traduz ChangeOperation::Delete -> ChangeOperation::Update com deleted_at,
 * preservando integralmente operação lógica, alvo, condições obrigatórias/guards, all() e returning.
 */
final readonly class SoftDeletesBehavior implements Behavior
{
	/** @var WeakMap<Command, DateTimeImmutable|string> */
	private WeakMap $softDeletes;

	/** @param (Closure(): DateTimeImmutable)|null $clock */
	public function __construct(
		private string $deletedAtField = 'deleted_at',
		private string $format = 'Y-m-d H:i:s',
		private ?Closure $clock = null,
		private ?UnitEnum $hardDeletePermission = null,
	) {
		$this->softDeletes = new WeakMap();
	}

	public function register(Hooks $hooks): void
	{
		$hooks->on(PlanHook::Plan, $this->plan(...));
	}

	public function isSoftDelete(Command $command, string $column): bool
	{
		return isset($this->softDeletes[$command])
			&& $command->values->get($column) === $this->softDeletes[$command];
	}

	private function plan(ChangeSet $change, Planning $scope): void
	{
		if ($change->operation !== ChangeOperation::Delete
			|| ($this->hardDeletePermission !== null && $change->permission === $this->hardDeletePermission)
		) {
			return;
		}

		$cmd = Command::fromChangeSet($change, ChangeOperation::Update);
		$deletedCol = collectionFieldColumn($cmd->collection(), $this->deletedAtField);
		$timestamp = $this->clock !== null ? ($this->clock)() : $scope->now()->format($this->format);
		$cmd->values->set($deletedCol, $timestamp, Origin::Behavior);
		$cmd->where($cmd->field($this->deletedAtField)->isNull(), 'policy.soft_delete');
		$this->softDeletes[$cmd] = $timestamp;

		$scope->replacePrimaryCommand($change, $cmd);
	}
}
