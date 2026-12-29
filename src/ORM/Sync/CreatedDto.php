<?php

declare(strict_types=1);

namespace ON\Data\ORM\Sync;

use ON\Data\Record\Record;
use ON\Data\Schema\RepresentationSchema;

/** @internal DTO to attach to the confirmed record. */
final readonly class CreatedDto
{
	public function __construct(
		public object $dto,
		public Record $record,
		public RepresentationSchema $schema,
	) {
	}
}
