<?php

declare(strict_types=1);

namespace ON\Data\Query\Result;

use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Representation\PhpRepresentation;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolution;
use ON\Data\Schema\FieldNode;

/** @internal One conversion per source field within one projected occurrence. */
final class MaterializedFields
{
	/** @var array<string, array<int, mixed>> */
	private array $values = [];

	public function __construct(private readonly ConversionGateway $gateway)
	{
	}

	public function get(FieldNode $node, mixed $value): mixed
	{
		$field = $node->getCollection()->getFields()->get($node->getFieldName());
		$source = $node->getSourcePathKey();
		$id = spl_object_id($field);
		if (! array_key_exists($id, $this->values[$source] ?? [])) {
			$this->values[$source][$id] = $this->gateway->to(StorageRepresentation::class, $value, PhpRepresentation::class, LeafNodeResolution::fromField($field));
		}

		return $this->values[$source][$id];
	}
}
