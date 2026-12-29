<?php

declare(strict_types=1);

namespace ON\Data\Query\Relation\Loader;

use Closure;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Query\Exception\RelationLoaderException;
use ON\Data\Query\Relation\KeyEncoder;
use ON\Data\Query\Relation\Load;
use ON\Data\Query\Relation\LoadStrategy;
use ON\Data\Query\Relation\RelationKeyQuery;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\DeferredRelationNode;
use function sprintf;

final class MorphToLoader extends AbstractLoader
{
	public function fetch(Load $load): ?Closure
	{
		$load->setCoverage(RelationCoverage::Full);
		$ref = $load->selection;
		$this->assertPathLength($ref, 1);
		$relation = $ref->getDefinition();
		$this->assertSupportedRelationConstraints($ref);
		if (! $relation instanceof RelationSchemaResolverInterface || $ref->getRelationPath()->destination !== null || $load->returnsMany()
			|| $this->strategy($load) !== LoadStrategy::SEPARATE_QUERY
			|| $ref->getConditions() !== [] || $ref->getSorts() !== [] || $ref->getLimit() !== null || $ref->hasOffset()) {
			throw new RelationLoaderException('MorphTo requires a row-dependent singular relation and a separate query without filters, sorting or pagination.');
		}

		return function (Load $load): void {
			$load->setBatches($this->groups($load));
		};
	}

	public function load(Load $load): void
	{
		foreach ($load->getRows() as [$target, $owners, $fields, $projection]) {
			foreach ($owners as $owner) {
				$load->putTarget($owner, $target, $fields, $projection);
			}
		}
	}

	private function groups(Load $branch): iterable
	{
		$groups = [];
		$fields = $branch->selection->getDefinition()->getInnerKeys();
		foreach ($branch->parent->getRecords() as $owner) {
			$reference = $branch->parent->extractTuple($owner, $fields);
			if ($reference === null || ($link = $branch->resolve($owner)) === null) {
				continue;
			}
			if ($link->cardinality->isMany() || ! $link->target->hasPrimaryKey() || $link->keys->getLeftFields() !== $fields) {
				throw new RelationLoaderException('MorphTo requires a singular link from the declared inner keys to a keyed destination.');
			}
			$id = serialize([spl_object_id($link->target), $link->keys->getPairs()]);
			$groups[$id]['link'] = $link;
			$key = KeyEncoder::encodeTuple($reference);
			$groups[$id]['references'][$key] = array_combine($fields, $reference);
			$groups[$id]['owners'][$key][] = $owner;
		}

		foreach ($groups as ['link' => $link, 'references' => $references, 'owners' => $owners]) {
			$ref = $branch->selection;
			$node = $branch->parent->getRepresentationSchema()->get($ref->getName());
			if (! $node instanceof DeferredRelationNode) {
				throw new RelationLoaderException(sprintf("Expected deferred relation '%s'.", $ref->getName()));
			}
			$query = $ref->getQuery()->forRelationTarget($ref, $link->target, $node->getDeferredPaths());
			$right = $link->keys->getRightFields();
			foreach (array_chunk($references, $this->separateQueryBatchSize()) as $chunk) {
				RelationKeyQuery::filterRightByLeftReferences($link->keys, $query, $query, $chunk);
				$rows = [];
				foreach ($query->fetchTargetRows($right) as [$values, $row]) {
					$tuple = KeyEncoder::extractTuple($right, $values);
					if ($tuple === null) {
						throw new RelationLoaderException('Missing dynamic destination identity.');
					}
					$rows[] = [$link->target, $owners[KeyEncoder::encodeTuple($tuple)] ?? [], $values, $row];
				}
				yield $rows;
			}
		}
	}
}
