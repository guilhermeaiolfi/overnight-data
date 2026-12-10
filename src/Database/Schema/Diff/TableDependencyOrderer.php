<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\Schema\ForeignKeySchema;

final class TableDependencyOrderer
{
	/**
	 * Topologically order table creations so referenced parent tables come first,
	 * deferring cyclic foreign keys to post-create ALTER statements.
	 *
	 * @param list<CreateTable> $creates
	 * @return array{
	 *     ordered: list<CreateTable>,
	 *     deferredForeignKeys: list<array{table: string, foreignKey: ForeignKeySchema}>
	 * }
	 */
	public static function orderCreates(array $creates): array
	{
		/** @var array<string, CreateTable> $byTable */
		$byTable = [];
		foreach ($creates as $create) {
			$byTable[$create->table->name] = $create;
		}

		$ordered = [];
		$state = []; // 1 = visiting, 2 = visited
		$deferredForeignKeys = [];
		$deferredSignatures = [];

		$visit = static function (string $tableName) use (
			&$visit,
			&$byTable,
			&$ordered,
			&$state,
			&$deferredForeignKeys,
			&$deferredSignatures,
		): void {
			if (($state[$tableName] ?? 0) === 2) {
				return;
			}

			$state[$tableName] = 1;
			$create = $byTable[$tableName];

			foreach ($create->table->foreignKeys as $fk) {
				$ref = $fk->referencedTable;
				if ($ref === $tableName || ! isset($byTable[$ref])) {
					continue;
				}

				$refState = $state[$ref] ?? 0;
				if ($refState === 1) {
					$sig = $tableName . '|' . $fk->name . '|' . $fk->signature();
					if (! isset($deferredSignatures[$sig])) {
						$deferredSignatures[$sig] = true;
						$deferredForeignKeys[] = ['table' => $tableName, 'foreignKey' => $fk];
					}

					continue;
				}

				if ($refState === 0) {
					$visit($ref);
				}
			}

			$state[$tableName] = 2;
			$ordered[] = $create;
		};

		foreach (array_keys($byTable) as $tableName) {
			if (($state[$tableName] ?? 0) === 0) {
				$visit($tableName);
			}
		}

		return [
			'ordered' => $ordered,
			'deferredForeignKeys' => $deferredForeignKeys,
		];
	}

	/**
	 * Topologically order table drops so referencing child tables come before parent tables.
	 *
	 * @param list<DropTable> $drops
	 * @return list<DropTable>
	 */
	public static function orderDrops(array $drops): array
	{
		/** @var array<string, DropTable> $byTable */
		$byTable = [];
		foreach ($drops as $drop) {
			$byTable[$drop->table->name] = $drop;
		}

		$ordered = [];
		$state = [];

		$visit = static function (string $tableName) use (&$visit, &$byTable, &$ordered, &$state): void {
			if (($state[$tableName] ?? 0) === 2) {
				return;
			}

			$state[$tableName] = 1;

			foreach ($byTable as $candidateName => $candidateDrop) {
				if ($candidateName === $tableName) {
					continue;
				}

				foreach ($candidateDrop->table->foreignKeys as $fk) {
					if ($fk->referencedTable === $tableName && ($state[$candidateName] ?? 0) === 0) {
						$visit($candidateName);
					}
				}
			}

			$state[$tableName] = 2;
			$ordered[] = $byTable[$tableName];
		};

		foreach (array_keys($byTable) as $tableName) {
			if (($state[$tableName] ?? 0) === 0) {
				$visit($tableName);
			}
		}

		return $ordered;
	}
}
