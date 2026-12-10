<?php

declare(strict_types=1);

namespace ON\Data\Database\Schema\Exception;

use ON\Data\Database\Schema\Diff\SchemaDiff;
use ON\Data\Database\Schema\Diff\SchemaOperationInterface;

final class DestructiveSchemaChangeException extends SchemaException
{
	public function __construct(
		public readonly SchemaDiff $diff,
		?string $message = null,
	) {
		$descriptions = array_map(
			static fn (SchemaOperationInterface $operation): string => $operation->describe(),
			$diff->destructiveOperations(),
		);

		parent::__construct($message ?? sprintf(
			'Refusing to apply destructive schema changes without acceptDataLoss: %s.',
			implode('; ', $descriptions),
		));
	}
}
