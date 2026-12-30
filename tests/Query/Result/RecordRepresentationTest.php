<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query\Result;

use ON\Data\Definition\Definitions;
use ON\Data\ORM\Representation\RepresentationTracker;
use ON\Data\Query\Result\RecordRepresentation;
use ON\Data\Query\Result\RelationBinding;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\Computed;
use ON\Data\Schema\ComputedNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationSchema;
use OutOfBoundsException;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use WeakReference;

final class RecordRepresentationTest extends TestCase
{
	public function testRepresentationKeepsSparseVisibilitySeparateFromCanonicalRecord(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('name', 'string')->nullable(true);
		$items->field('secret', 'string');
		$collection = $definitions->build()->getCollection('items');

		$schema = new RepresentationSchema($collection, ['id']);
		$record = new Record($collection, initialFields: ['id' => 1, 'name' => null, 'secret' => 'hidden']);
		$child = new Record($collection, initialFields: ['id' => 2, 'name' => 'child']);
		$childRep = new RecordRepresentation($schema, $child, ['id' => $schema->getField('id')], ['' => $child], ['id' => 2]);

		$computed = new readonly class () extends Computed {
			public function name(): string
			{
				return 'computedNull';
			}

			public function inputs(): array
			{
				return [];
			}

			public function get(array $inputs): mixed
			{
				return null;
			}
		};

		$cover = new RelationBinding(many: false, coverage: RelationCoverage::Full, schema: $schema);
		$tags = new RelationBinding(many: true, members: [$child], coverage: RelationCoverage::Partial, schema: $schema, children: [$childRep]);
		$deferred = new RelationBinding(many: true, deferred: true);

		$rep = new RecordRepresentation(
			$schema,
			$record,
			fields: [
				'title' => new FieldNode('title', $collection, 'name'),
				'optionalFlat' => new FieldNode('optionalFlat', $collection, 'label', sourcePath: ['missing']),
			],
			sources: ['' => $record],
			values: ['title' => null, 'optionalFlat' => null, 'computedNull' => (new ComputedNode('computedNull', $computed, []))->evaluate([])],
			relations: [
				'cover' => $cover,
				'tags' => $tags,
				'deferred' => $deferred,
			],
		);

		self::assertSame($schema, $rep->getSchema());
		self::assertSame($record, $rep->getRootRecord());
		self::assertSame($record, $rep->getSource(''));
		self::assertSame($record, $rep->getSourceFor('title'));
		self::assertNull($rep->getSourceFor('optionalFlat'));

		self::assertTrue($rep->has('title'));
		self::assertNull($rep->get('title'));
		self::assertTrue($rep->has('optionalFlat'));
		self::assertNull($rep->get('optionalFlat'));
		self::assertTrue($rep->has('computedNull'));
		self::assertNull($rep->get('computedNull'));
		self::assertTrue($rep->has('cover'));
		self::assertNull($rep->get('cover'));
		self::assertTrue($rep->has('tags'));
		self::assertSame([$child], $rep->get('tags'));
		self::assertSame($tags, $rep->getRelation('tags'));
		self::assertSame($childRep, $tags->getChild(0));
		self::assertNull($tags->getChild(1));
		self::assertSame([$childRep], $tags->getChildren());
		self::assertTrue($tags->isMany());
		self::assertFalse($cover->isMany());
		self::assertTrue($deferred->isDeferred());
		self::assertSame(RelationCoverage::Full, $cover->getCoverage());
		self::assertSame($schema, $cover->getSchema());
		self::assertTrue($tags->equals(new RelationBinding(many: true, members: [$child], coverage: RelationCoverage::Partial, schema: $schema, children: [$childRep])));
		self::assertFalse($tags->equals($cover));
		self::assertCount(3, $rep->getRelations());

		// Canonical-only fields that were not observed in this representation stay unavailable.
		self::assertTrue($record->has('secret'));
		self::assertFalse($rep->has('secret'));
		self::assertFalse($rep->has('id'));
		foreach (['secret', 'id', 'unknown'] as $path) {
			try {
				$rep->get($path);
				self::fail("Expected '{$path}' to throw OutOfBoundsException.");
			} catch (OutOfBoundsException) {
				$this->addToAssertionCount(1);
			}
		}

		// withBindings() returns the same instance on a no-op update.
		self::assertSame($rep, $rep->withBindings(relations: [
			'cover' => new RelationBinding(many: false, coverage: RelationCoverage::Full, schema: $schema),
			'tags' => new RelationBinding(many: true, members: [$child], coverage: RelationCoverage::Partial, schema: $schema, children: [$childRep]),
			'deferred' => new RelationBinding(many: true, deferred: true),
		]));
	}

	public function testTrackerSavepointRestoresRepresentationAndDropsNestedChildGraphs(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int');
		$items->field('price', 'int');
		$collection = $definitions->build()->getCollection('items');

		$schema = new RepresentationSchema($collection, ['id', 'price']);
		$store = new RecordStore();
		$record = $store->ingest($collection, ['id' => 1, 'price' => 10]);
		$child = $store->ingest($collection, ['id' => 2, 'price' => 20]);
		$tracker = new RepresentationTracker($store);
		$dto = new stdClass();
		$tracked = $tracker->prepare($dto, $schema, ['' => $record], ['id' => 1, 'price' => 10], computed: ['display' => 10]);
		$tracker->attach($dto, $tracked);

		try {
			$store->atomic(function () use ($store, $tracker, $dto, $tracked, $child): void {
				$tracker->syncRepresentation($tracked, values: ['display' => 20]);
				$tracker->trackRelation($dto, 'items', RelationCoverage::Partial, [$child]);

				try {
					$store->atomic(static function () use ($tracker, $tracked): void {
						$tracker->syncRepresentation($tracked, values: ['display' => 30]);

						throw new RuntimeException('inner');
					});
				} catch (RuntimeException $error) {
					self::assertSame('inner', $error->getMessage());
				}

				self::assertSame(20, $tracked->representation->get('display'));
				$binding = $tracked->representation->getRelation('items');
				self::assertNotNull($binding);
				self::assertSame([$child], $binding->getMembers());
				// Durable ORM representations never retain nested child RecordRepresentation trees.
				self::assertSame([], $binding->getChildren());

				$store->atomic(static function () use ($tracker, $tracked): void {
					$tracker->syncRepresentation($tracked, values: ['display' => 40]);
				});
				self::assertSame(40, $tracked->representation->get('display'));

				throw new RuntimeException('outer');
			});
		} catch (RuntimeException $error) {
			self::assertSame('outer', $error->getMessage());
		}

		self::assertSame(10, $tracked->representation->get('display'));
		self::assertFalse($tracked->representation->has('items'));
		self::assertSame($tracked->representation, $tracker->getRepresentation($dto));

		$weak = WeakReference::create($dto);
		unset($dto, $tracked, $error);
		gc_collect_cycles();
		self::assertNull($weak->get());
	}
}
