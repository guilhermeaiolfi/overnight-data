<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Diff;

use ON\Data\Database\Schema\DatabaseSchema;
use ON\Data\Database\Schema\TypeNormalizer;
use ON\Data\Database\Sql\Dialect\DialectInterface;

final readonly class SchemaDiff
{
	/**
	 * @param list<SchemaOperationInterface> $operations
	 * @param list<string> $warnings
	 */
	public function __construct(
		public array $operations,
		public DatabaseSchema $fromSchema,
		public DatabaseSchema $toSchema,
		public array $warnings = [],
	) {
	}

	public function isEmpty(): bool
	{
		return $this->operations === [];
	}

	public function hasDestructiveOperations(): bool
	{
		return $this->destructiveOperations() !== [];
	}

	/**
	 * @return list<SchemaOperationInterface>
	 */
	public function destructiveOperations(): array
	{
		return array_values(array_filter(
			$this->operations,
			static fn (SchemaOperationInterface $operation): bool => $operation->isDestructive(),
		));
	}

	/**
	 * @return list<SchemaOperationInterface>
	 */
	public function operationsForTable(string $table): array
	{
		return array_values(array_filter(
			$this->operations,
			static fn (SchemaOperationInterface $operation): bool => $operation->tableName() === $table,
		));
	}

	public function reverse(?DialectInterface $dialect = null): self
	{
		$reversed = [];
		foreach (array_reverse($this->operations) as $operation) {
			if ($operation instanceof AlterColumn && $dialect !== null) {
				$reversed[] = new AlterColumn(
					$operation->table,
					$operation->to,
					$operation->from,
					TypeNormalizer::isDestructiveChange($operation->to, $operation->from, $dialect),
				);

				continue;
			}

			$reversed[] = $operation->inverse();
		}

		return new self(
			operations: $reversed,
			fromSchema: $this->toSchema,
			toSchema: $this->fromSchema,
			warnings: [],
		);
	}
}
