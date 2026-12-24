<?php

declare(strict_types=1);

namespace ON\Data\ORM\Write;

use ON\Database\Query\Expression\ColumnExpr;

/**
 * Referência mínima de campo lógico do ORM que estende ColumnExpr de ON\Database:
 * herda todos os operadores nativos (eq, neq, gt, in, isNull, asc, desc, as) sem WeakMap global,
 * carregando a coleção de origem e o nome lógico para projeção/validação no lado ORM.
 */
final class FieldRef extends ColumnExpr
{
	public function __construct(
		public readonly string $collectionName,
		public readonly string $logicalName,
		string $columnName,
		?string $qualifier = null,
	) {
		parent::__construct($columnName, $qualifier);
	}
}
