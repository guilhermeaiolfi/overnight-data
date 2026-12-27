<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use ON\Data\Query\Result\FetchedRow;
use ON\Data\Query\Result\WritableResultHandler;
use ON\Data\Query\SelectQuery;
use ON\Data\Record\Record;
use ON\Data\Record\RecordStore;
use ON\Data\Schema\RelationLoadKnowledge as Coverage;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use WeakMap;
use WeakReference;

final class ObservedSelectionTest extends TestCase
{
	public function testSelectionsRetainOrderEmptyAndWinnerAcrossSharedIdentities(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$query = $session->query($posts);
		$query->select($query->id);
		$query->images->select('id', 'caption')->orderBy($query->images->id->desc());
		$query->latestImage->select('id', 'caption');
		$plain = $query->to(stdClass::class)->fetchOne(1);
		self::assertNull($session->representations->trackedOf($plain));
		self::assertSame([], $session->records()->recordsOf($images));
		$all = $query->writable($session)->fetchOne(1);
		$empty = $query->fetchOne(2);
		$pageQuery = $session->query($posts);
		$pageQuery->select($pageQuery->id);
		$pageQuery->images->select('id', 'caption')->orderBy($pageQuery->images->id->asc())->limit(1);
		$page = $pageQuery->to(stdClass::class)->writable($session)->fetchOne(1);
		$tracker = $session->representations;
		$baseline = $tracker->trackedOf($all)->relationBaselines;
		self::assertSame($tracker->recordOf($all), $tracker->recordOf($page));
		self::assertSame([16, 15, 14], array_column($all->images, 'id'));
		$post = $tracker->recordOf($all);
		self::assertTrue($post->has('id', $page));
		self::assertSame(1, $post->get('id', $page));
		self::assertTrue($post->has('images', $all));
		self::assertSame($baseline['images']['members'], $post->get('images', $all));
		self::assertSame([$tracker->recordOf($page->images[0])], $post->get('images', $page));
		self::assertTrue($post->has('latestImage', $all));
		self::assertSame($tracker->recordOf($all->images[0]), $post->get('latestImage', $all));
		self::assertTrue($tracker->recordOf($empty)->has('latestImage', $empty));
		self::assertNull($tracker->recordOf($empty)->get('latestImage', $empty));
		self::assertTrue($tracker->recordOf($empty)->has('images', $empty));
		self::assertSame([], $tracker->recordOf($empty)->get('images', $empty));
		self::assertSame(16, $all->latestImage->id);
		self::assertSame([$tracker->recordOf($all->images[0])], $baseline['latestImage']['members']);
		self::assertSame($tracker->recordOf($all->latestImage), $baseline['images']['members'][0]);
		self::assertSame(Coverage::Full, $baseline['images']['coverage']);
		self::assertSame(Coverage::Partial, $tracker->trackedOf($page)->relationBaselines['images']['coverage']);
		self::assertSame([$baseline['images']['members'][2]], $tracker->trackedOf($page)->relationBaselines['images']['members']);
		self::assertSame([], $tracker->trackedOf($empty)->relationBaselines['latestImage']['members']);
		self::assertSame([], $empty->images);
		self::assertNull($empty->latestImage);
		self::assertCount(3, $session->records()->recordsOf($images));
		$session->update(['id' => 16, 'caption' => 'updated'], $images);
		self::assertTrue($session->flush());
		self::assertSame('updated', $all->latestImage->caption);
		self::assertSame('updated', $post->get('latestImage', $all)->get('caption', $all->latestImage));
		self::assertSame('updated', $all->images[0]->caption);
		self::assertSame([16, 15, 14], array_column($all->images, 'id'));
		self::assertSame([14], array_column($page->images, 'id'));
		self::assertSame($baseline['latestImage']['members'], $tracker->trackedOf($all)->relationBaselines['latestImage']['members']);
		self::assertNull($empty->latestImage);
	}

	public function testRepeatedReadsReleaseTheirDtoContextsWhileTheSessionStaysAlive(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$query = $session->query($posts)->select('id');
		$query->images->select('id', 'caption');
		$query->to(stdClass::class)->writable($session);
		$store = $session->records();
		$held = $query->fetchOne(1);
		$record = $session->representations->recordOf($held);
		$members = $record->get('images', $held);
		for ($pass = 0; $pass < 10; ++$pass) {
			$dto = null;

			try {
				$store->atomic(function () use (&$dto, $query, $pass): void {
					$dto = $query->fetchOne(1);
					if ($pass % 2) {
						throw new RuntimeException('abort');
					}
				});
			} catch (RuntimeException $error) {
				self::assertSame('abort', $error->getMessage());
				self::assertNull($record->context($dto));
				unset($error);
			}
			$weak = WeakReference::create($dto);
			$child = WeakReference::create($dto->images[0]);
			unset($dto);
			gc_collect_cycles();
			self::assertNull($weak->get());
			self::assertNull($child->get());
		}
		self::assertSame($members, $record->get('images', $held));
		self::assertCount(3, $store->recordsOf($images));
	}

	public function testUnselectedPathCannotReadAnotherContextOrAnImplicitField(): void
	{
		[$session, $posts] = $this->fixture();
		$query = $session->query($posts)->select('id');
		$query->latestImage->select('caption');
		$dto = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$record = $session->representations->recordOf($dto);
		$image = $record->get('latestImage', $dto);
		self::assertTrue($image->has('id'));
		foreach ([[$record, 'id', $dto->latestImage], [$image, 'id', $dto->latestImage]] as [$source, $path, $context]) {
			self::assertFalse($source->has($path, $context));

			try {
				$source->get($path, $context);
				self::fail('Unselected path was readable.');
			} catch (OutOfBoundsException $error) {
				self::assertStringContainsString('not loaded', $error->getMessage());
			}
		}
	}

	public function testFilteredEmptySingularDoesNotAcquireTargetFromSharedIndexOnFlush(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$postQuery = $session->query($posts);
		$post = $postQuery->select($postQuery->id)->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertSame(1, $post->id);
		$query = $session->query($images);
		$query->select($query->id, $query->caption);
		$query->post->select('id')->where($query->post->id->eq(2));
		$image = $query->to(stdClass::class)->writable($session)->fetchOne(14);
		self::assertNull($image->post);
		$record = $session->representations->recordOf($image);
		self::assertSame(1, $record->get('postId'));
		self::assertCount(1, $session->navigate($images->getRelation('post'), $record)['members']);
		$image->caption = 'updated';
		self::assertTrue($session->flush());
		self::assertNull($image->post);
		self::assertTrue($session->lastReconciliation()->isComplete());
		$baseline = $session->representations->trackedOf($image)->relationBaselines['post'];
		self::assertSame([], $baseline['members']);
		self::assertSame(Coverage::Partial, $baseline['coverage']);
	}

	public function testFilteredSingularLosesConfirmedOldLinkWithoutSubstitutingAnotherPost(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$query = $session->query($images);
		$query->select($query->id);
		$query->post->select('id')->where($query->post->id->eq(1));
		$image = $query->to(stdClass::class)->writable($session)->fetchOne(14);
		self::assertSame(1, $image->post->id);
		$postQuery = $session->query($posts);
		$other = $postQuery->select($postQuery->id)->to(stdClass::class)->writable($session)->fetchOne(2);
		$session->update(['id' => 14, 'postId' => $other->id], $images);
		self::assertTrue($session->flush());
		self::assertNull($image->post);
		$baseline = $session->representations->trackedOf($image)->relationBaselines['post'];
		self::assertSame([], $baseline['members']);
		self::assertSame(Coverage::Partial, $baseline['coverage']);
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testLateEditIsComparedWithConfirmedTargetBeforeFiltering(bool $clear): void
	{
		[$session, $posts, $images] = $this->fixture();
		$query = $session->query($images);
		$query->select($query->id);
		$query->post->select('id')->where($query->post->id->eq($clear ? 1 : 2));
		$image = $query->to(stdClass::class)->writable($session)->fetchOne(14);
		$postQuery = $session->query($posts);
		$other = $postQuery->select($postQuery->id)->to(stdClass::class)->writable($session)->fetchOne(2);
		$session->update(['id' => 14, 'postId' => 2], $images);
		$session->on(ReportHook::BeforeCommit, static function () use ($image, $other, $clear): void {
			$image->post = $clear ? null : $other;
		});
		self::assertTrue($session->flush());
		self::assertSame($clear ? null : $other, $image->post);
		self::assertSame($clear, $session->lastReconciliation()->hasIssueFor($image, 'post', ReconciliationIssueKind::LateLocalEdit));
		$baseline = $session->representations->trackedOf($image)->relationBaselines['post'];
		self::assertSame([$session->representations->recordOf($other)], $baseline['members']);
		self::assertSame(Coverage::Partial, $baseline['coverage']);
		if ($clear) {
			self::assertTrue($session->flush());
			self::assertNull($session->representations->recordOf($image)->get('postId'));
		}
	}

	public function testPartialHasOneIndexCanDisproveTheOldMember(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$session->database()->sql('UPDATE images SET post_id = 2 WHERE id = 14');
		$query = $session->query($posts);
		$query->select($query->id);
		$query->cover->separate()->select('id')->where($query->cover->id->eq(14));
		$post = $query->to(stdClass::class)->writable($session)->fetchOne(2);
		self::assertSame(14, $post->cover->id);
		$session->update(['id' => 14, 'postId' => 1], $images);
		$session->update(['id' => 15, 'postId' => 2], $images);
		self::assertTrue($session->flush());
		self::assertSame(Coverage::Partial, $session->records()->coverage($images, ['postId'], [2]));
		self::assertNull($post->cover);
		self::assertSame([], $session->representations->trackedOf($post)->relationBaselines['cover']['members']);
	}

	public function testFailedSecondBranchRestoresTrackedProjectionsAndAllowsRetry(): void
	{
		[$session, $posts, $images, $tags] = $this->fixture();
		$store = $session->records();
		$tracker = $session->representations;
		$query = $session->query($posts);
		$query->select($query->id);
		$query->images->select('id', 'caption')->orderBy($query->images->id->asc());
		$original = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$owner = $tracker->recordOf($original);
		$first = $tracker->recordOf($original->images[0]);
		$baseline = $tracker->trackedOf($original)->relationBaselines;
		self::assertSame(1, iterator_count($tracker->projectionsOf($owner)));
		self::assertSame(1, iterator_count($tracker->projectionsOf($first)));
		$tag = $store->ingest($tags, ['id' => 21, 'code' => 'old']);
		$other = $store->ingest($tags, ['id' => 22, 'code' => 'new']);
		$db = $session->database();
		$db->sql("UPDATE images SET caption = 'changed' WHERE id = 14");
		$db->sql("INSERT INTO images VALUES (17, 1, 'extra')");
		$db->sql("INSERT INTO tags VALUES (21, 1, 'new')");
		$query->tags->select('id', 'code');

		try {
			$query->fetchOne(1);
			self::fail('The second branch must reject conflicting identities.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString("Ambiguous unique key match on 'tags'", $error->getMessage());
		}

		self::assertSame($owner, $tracker->recordOf($original));
		self::assertSame($baseline, $tracker->trackedOf($original)->relationBaselines);
		self::assertSame(1, iterator_count($tracker->projectionsOf($owner)));
		self::assertSame(1, iterator_count($tracker->projectionsOf($first)));
		self::assertSame($first, $store->find($images->getKey(14)));
		self::assertSame('a', $first->get('caption'));
		self::assertNull($store->find($images->getKey(17)));
		self::assertSame($baseline['images']['members'], $store->findBy($images, ['postId'], [1]));
		self::assertSame(Coverage::Full, $store->coverage($images, ['postId'], [1]));
		self::assertSame(Coverage::Unknown, $store->coverage($tags, ['postId'], [1]));
		self::assertSame($other, $store->findUnique($tags, ['code'], ['new']));

		$db->sql("UPDATE tags SET code = 'old' WHERE id = 21");
		$retry = $query->fetchOne(1);
		self::assertSame($owner, $tracker->recordOf($retry));
		self::assertSame($tag, $tracker->recordOf($retry->tags[0]));
		self::assertSame($first, $tracker->recordOf($retry->images[0]));
		self::assertSame('changed', $first->get('caption'));
		self::assertSame([14, 15, 16, 17], array_column($retry->images, 'id'));
		self::assertSame(Coverage::Full, $store->coverage($tags, ['postId'], [1]));
	}

	public function testFailedObservationRestoresPartialIndexAndDetachesLiveObjects(): void
	{
		[$session, $posts, $images, $tags] = $this->fixture();
		$store = $session->records();
		$tracker = $session->representations;
		$query = $session->query($posts);
		$query->select($query->id);
		$query->images->select('id', 'caption');
		$schema = $query->projection();
		$owner = $store->ingest($posts, ['id' => 1]);
		$previous = $store->ingest($images, ['id' => 15, 'postId' => 1]);
		$store->markCoverage($images, ['postId'], [1], Coverage::Partial);
		$store->ingest($tags, ['id' => 21, 'code' => 'old']);
		$store->ingest($tags, ['id' => 22, 'code' => 'new']);
		self::assertSame([$previous], $store->findBy($images, ['postId'], [1]));
		self::assertSame(0, iterator_count($tracker->projectionsOf($owner)));

		// Hold both objects alive so garbage collection cannot hide leaked attachments.
		$child = (object) ['id' => 14, 'caption' => 'a'];
		$dto = (object) ['id' => 1, 'images' => [$child]];
		$rows = [new FetchedRow(['' => ['id' => 1]], [
			'images' => [new FetchedRow(['' => ['id' => 14, 'caption' => 'a']], object: $child)],
		], $dto, ['images' => Coverage::Full])];
		$slice = ['fields' => ['postId'], 'values' => [1], 'coverage' => Coverage::Full];
		$observations = [
			['collection' => $images, 'rows' => [['id' => 14, 'postId' => 1]], 'slices' => [$slice]],
			['collection' => $tags, 'rows' => [['id' => 21, 'code' => 'new', 'postId' => 1]], 'slices' => [$slice]],
		];

		try {
			$session->track($query, $schema, $rows, $observations);
			self::fail('Only the second observation contains the conflicting tag.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString("Ambiguous unique key match on 'tags'", $error->getMessage());
		}

		self::assertNull($tracker->trackedOf($dto));
		self::assertNull($tracker->trackedOf($child));
		self::assertSame(0, iterator_count($tracker->projectionsOf($owner)));
		self::assertSame(1, $previous->get('postId'));
		self::assertSame([$previous], $store->findBy($images, ['postId'], [1]));
		self::assertSame(Coverage::Partial, $store->coverage($images, ['postId'], [1]));
		self::assertNull($store->find($images->getKey(14)));

		$observations[1]['rows'][0]['code'] = 'old';
		$session->track($query, $schema, $rows, $observations);
		self::assertSame($owner, $tracker->recordOf($dto));
		self::assertSame([$tracker->recordOf($child)], $store->findBy($images, ['postId'], [1]));
		self::assertFalse($previous->has('postId'));
		self::assertSame(Coverage::Full, $store->coverage($images, ['postId'], [1]));
	}

	public function testAttachmentFailureRollsBackPublishedValuesAndCompleteSlice(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$store = $session->records();
		$old = $store->ingest($images, ['id' => 15, 'postId' => 1, 'caption' => 'old']);
		$store->markCoverage($images, ['postId'], [1], Coverage::Partial);
		$query = $session->query($posts)->select('id');
		$query->images->select('id', 'caption');
		$schema = $query->projection();
		$child = (object) ['id' => 14, 'caption' => 'first'];
		$owner = (object) ['id' => 1, 'images' => [$child, $child]];
		$rows = [new FetchedRow(['' => ['id' => 1]], [
			'images' => [
				new FetchedRow(['' => ['id' => 14, 'caption' => 'first']], object: $child),
				new FetchedRow(['' => ['id' => 16, 'caption' => 'second']], object: $child),
			],
		], $owner, ['images' => Coverage::Full])];
		$observations = [[
			'collection' => $images,
			'rows' => [['id' => 14, 'postId' => 1], ['id' => 16, 'postId' => 1]],
			'slices' => [['fields' => ['postId'], 'values' => [1], 'coverage' => Coverage::Full]],
		]];

		try {
			$session->track($query, $schema, $rows, $observations);
			self::fail('One mapped child cannot represent two different sources.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('different fetched sources', $error->getMessage());
		}

		self::assertNull($session->representations->trackedOf($owner));
		self::assertNull($session->representations->trackedOf($child));
		self::assertSame([], $store->recordsOf($posts));
		self::assertSame([$old], $store->recordsOf($images));
		self::assertSame([$old], $store->findBy($images, ['postId'], [1]));
		self::assertSame(Coverage::Partial, $store->coverage($images, ['postId'], [1]));

		$second = $rows[0]->relations['images'][1];
		$second->object = $owner->images[1] = (object) ['id' => 16, 'caption' => 'second'];
		$session->track($query, $schema, $rows, $observations);
		self::assertFalse($old->has('postId'));
		self::assertSame(Coverage::Full, $store->coverage($images, ['postId'], [1]));
		self::assertSame('first', $session->representations->recordOf($child)->get('caption'));
	}

	public function testAnEmptySliceFromAnotherRegistryCannotAffectTheSession(): void
	{
		[$session, $posts] = $this->fixture();
		[, , $foreignImages] = $this->fixture();
		$query = $session->query($posts)->select('id');
		$object = (object) ['id' => 1];
		$row = new FetchedRow(['' => ['id' => 1]], object: $object);

		try {
			$session->track($query, $query->projection(), [$row], [[
				'collection' => $foreignImages,
				'rows' => [],
				'slices' => [['fields' => ['postId'], 'values' => [1], 'coverage' => Coverage::Full]],
			]]);
			self::fail('An empty slice still belongs to a registry.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('different Registry', $error->getMessage());
		}
		self::assertSame([], $session->records()->recordsOf($posts));
		self::assertNull($session->representations->trackedOf($object));
	}

	public function testProjectionAndLoaderMustAgreeBeforeReplacingSharedLogicalFields(): void
	{
		$definitions = new Definitions();
		$items = $definitions->collection('items')->primaryKey('id');
		$items->field('id', 'int')->column('item_id');
		$items->field('label', 'string')->column('id')->nullable(true);
		$items->field('alias', 'string')->column('id')->nullable(true);
		$items->field('extra', 'string');
		$registry = $definitions->build();
		$session = new Session(Database::sqliteMemory(), $registry);
		$items = $registry->getCollection('items');
		$record = $session->records()->ingest($items, ['id' => 7, 'label' => 'old', 'extra' => 'untouched']);
		$query = $session->query($items)->select('label');
		$schema = $query->projection();
		$object = (object) ['label' => 'mapped'];
		$rows = [new FetchedRow(['' => ['id' => 7, 'label' => null]], object: $object)];
		$observations = [['collection' => $items, 'rows' => [['id' => 7, 'alias' => 'conflict']], 'slices' => []]];

		try {
			$session->track($query, $schema, $rows, $observations);
			self::fail('An explicit null must conflict with a different shared value.');
		} catch (RuntimeException $error) {
			self::assertStringContainsString('disagree on field', $error->getMessage());
		}
		self::assertSame('old', $record->get('alias'));
		self::assertNull($session->representations->trackedOf($object));

		unset($observations[0]['rows'][0]['alias']);
		$session->track($query, $schema, $rows, $observations);
		self::assertSame($record, $session->representations->recordOf($object));
		self::assertNull($record->get('label'));
		self::assertNull($record->get('alias'));
		self::assertSame('untouched', $record->get('extra'));
		self::assertSame(['label' => 'mapped'], $session->representations->trackedOf($object)->fieldBaseline);
	}

	public function testOuterAtomicAbortDetachesTrackedQueryProjectionsAndAllowsRetry(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$query = $session->query($posts)->select('id');
		$query->images->select('id', 'caption')->orderBy($query->images->id->asc());
		$query->to(stdClass::class)->writable($session);

		$dto = null;
		$child = null;

		try {
			$session->records()->atomic(static function () use ($query, &$dto, &$child): void {
				$dto = $query->fetchOne(1);
				$child = $dto->images[0];

				throw new RuntimeException('Abort outer load');
			});
			self::fail('Outer atomic scope must abort.');
		} catch (RuntimeException $error) {
			self::assertSame('Abort outer load', $error->getMessage());
		}

		self::assertNotNull($dto);
		self::assertNotNull($child);
		self::assertNull($session->representations->trackedOf($dto));
		self::assertNull($session->representations->recordOf($dto));
		self::assertNull($session->representations->trackedOf($child));
		self::assertNull($session->representations->recordOf($child));
		self::assertSame([], $session->records()->recordsOf($posts));
		self::assertSame([], $session->records()->recordsOf($images));

		// Editing surviving objects from the aborted read must not produce any write.
		$child->caption = 'edited-after-abort';
		$dto->images = [];
		self::assertTrue($session->flush());
		self::assertSame(['caption' => 'a'], $session->database()->fetchOne('SELECT caption FROM images WHERE id = 14'));

		// Retry succeeds cleanly and does not leak aborted DTOs into reverse lookups.
		$retry = $query->fetchOne(1);
		$owner = $session->representations->recordOf($retry);
		$firstImage = $session->representations->recordOf($retry->images[0]);
		self::assertNotNull($owner);
		self::assertNotNull($firstImage);
		self::assertSame([$retry], self::projectedObjects($session->representations->projectionsOf($owner)));
		self::assertSame([$retry->images[0]], self::projectedObjects($session->representations->projectionsOf($firstImage)));
		self::assertSame('a', $retry->images[0]->caption);
	}

	public function testOuterAtomicAbortPreservesEarlierAttachmentAndBaselinesAcrossTrackLoadAndIgnore(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$tracker = $session->representations;
		$query = $session->query($posts)->select('id');
		$query->images->select('id', 'caption')->orderBy($query->images->id->asc());
		$query->to(stdClass::class)->writable($session);

		$earlier = $query->fetchOne(1);
		$owner = $tracker->recordOf($earlier);
		$firstImage = $tracker->recordOf($earlier->images[0]);
		$earlierTracked = $tracker->trackedOf($earlier);
		$earlierBaselines = $earlierTracked->relationBaselines;
		// Materialize reverse lookup before the aborted scope to verify $byOwner restoration too.
		self::assertSame([$earlier], self::projectedObjects($tracker->projectionsOf($owner)));
		self::assertSame([$earlier->images[0]], self::projectedObjects($tracker->projectionsOf($firstImage)));

		$second = null;

		try {
			$session->records()->atomic(static function () use ($session, $query, $posts, $earlier, &$second): void {
				$second = $query->fetchOne(1);
				$session->loadRelation($posts->getRelation('tags'), [1], $earlier);
				$session->loadRelation($posts->getRelation('images'), [1], $earlier, Coverage::Partial, filtered: true);
				$session->load($posts, ['id' => 1], $earlier);
				$session->ignore($earlier);

				throw new RuntimeException('Abort outer mutations');
			});
			self::fail('Outer atomic scope must abort.');
		} catch (RuntimeException $error) {
			self::assertSame('Abort outer mutations', $error->getMessage());
		}

		self::assertNotNull($second);
		self::assertNull($tracker->trackedOf($second));
		self::assertNull($tracker->trackedOf($second->images[0]));
		self::assertSame($earlierTracked, $tracker->trackedOf($earlier));
		self::assertFalse($earlierTracked->ignored);
		self::assertSame($earlierBaselines, $earlierTracked->relationBaselines);
		self::assertSame([$earlier], self::projectedObjects($tracker->projectionsOf($owner)));
		self::assertSame([$earlier->images[0]], self::projectedObjects($tracker->projectionsOf($firstImage)));

		// Editing the surviving earlier projection still flushes; editing the aborted projection does not.
		$second->images[0]->caption = 'aborted-edit';
		$earlier->images[0]->caption = 'kept-edit';
		self::assertTrue($session->flush());
		self::assertSame(['caption' => 'kept-edit'], $session->database()->fetchOne('SELECT caption FROM images WHERE id = 14'));
	}

	public function testNestedAdoptParticipatesInOuterAtomicRollbackAndCaughtInnerFailure(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$tracker = $session->representations;
		$query = $session->query($posts)->select('id');
		$query->images->select('id', 'caption');
		$schema = $query->projection();

		$existingChild = (object) ['id' => 14, 'caption' => 'a'];
		$session->adopt($existingChild, $schema->getRelation('images')->getRelatedSchema());
		$existingChildRecord = $tracker->recordOf($existingChild);
		$existingChildTracked = $tracker->trackedOf($existingChild);
		self::assertSame([$existingChild], self::projectedObjects($tracker->projectionsOf($existingChildRecord)));

		$adopted = (object) ['id' => 1, 'images' => [$existingChild, (object) ['id' => 15, 'caption' => 'b']]];
		$newChild = $adopted->images[1];

		try {
			$session->records()->atomic(static function () use ($session, $adopted, $schema): void {
				$session->adopt($adopted, $schema);

				throw new RuntimeException('Abort adopted outer');
			});
			self::fail('Outer atomic scope must abort.');
		} catch (RuntimeException $error) {
			self::assertSame('Abort adopted outer', $error->getMessage());
		}

		self::assertNull($tracker->trackedOf($adopted));
		self::assertNull($tracker->trackedOf($newChild));
		self::assertSame($existingChildTracked, $tracker->trackedOf($existingChild));
		self::assertSame([$existingChild], self::projectedObjects($tracker->projectionsOf($existingChildRecord)));
		self::assertSame([], $session->records()->recordsOf($posts));
		self::assertNull($session->records()->find($images->getKey(15)));

		// Editing the aborted adopted objects produces no writes.
		$newChild->caption = 'should-not-write';
		self::assertTrue($session->flush());
		self::assertSame(['caption' => 'b'], $session->database()->fetchOne('SELECT caption FROM images WHERE id = 15'));

		// Caught inner failure leaves outer query + adopt intact, and outer retry succeeds.
		$outerDto = null;
		$innerAborted = (object) ['id' => 2, 'images' => [(object) ['id' => 16, 'caption' => 'c']]];
		$session->records()->atomic(static function () use ($session, $query, $adopted, $innerAborted, $schema, &$outerDto): void {
			$outerDto = $query->to(stdClass::class)->writable($session)->fetchOne(1);

			try {
				$session->records()->atomic(static function () use ($session, $innerAborted, $schema): void {
					$session->adopt($innerAborted, $schema);

					throw new RuntimeException('Inner adopt abort');
				});
			} catch (RuntimeException $error) {
				self::assertSame('Inner adopt abort', $error->getMessage());
			}

			$session->adopt($adopted, $schema);
		});

		self::assertNotNull($outerDto);
		self::assertNull($tracker->trackedOf($innerAborted));
		self::assertNull($tracker->trackedOf($innerAborted->images[0]));
		self::assertNull($session->records()->find($posts->getKey(2)));
		self::assertNotNull($tracker->trackedOf($outerDto));
		self::assertNotNull($tracker->trackedOf($adopted));
		self::assertNotNull($tracker->trackedOf($newChild));
		self::assertSame($tracker->recordOf($outerDto), $tracker->recordOf($adopted));
		self::assertSame([$outerDto, $adopted], self::projectedObjects($tracker->projectionsOf($tracker->recordOf($outerDto))));
	}

	public function testStoreBackedReadsAttachDirectlyWithoutCallingTrackOrLeakingExecutionContexts(): void
	{
		[$session, $posts] = $this->fixture();
		$handler = new class ($session) implements WritableResultHandler {
			public int $attachCalls = 0;
			public int $trackCalls = 0;

			/** @var list<WeakReference<object>> */
			public array $executionContexts = [];

			public function __construct(private readonly Session $session)
			{
			}

			public function records(): ?RecordStore
			{
				return $this->session->records();
			}

			public function prepare(SelectQuery $query): RepresentationSchema
			{
				return $this->session->prepare($query);
			}

			public function track(SelectQuery $query, RepresentationSchema $schema, array $rows, array $observations): void
			{
				++$this->trackCalls;
				$this->session->track($query, $schema, $rows, $observations);
			}

			public function attach(RepresentationSchema $schema, array $objects, WeakMap $bindings): void
			{
				++$this->attachCalls;
				foreach ($bindings as $dto => [$record, $context]) {
					$this->executionContexts[] = WeakReference::create($context);
					TestCase::assertInstanceOf(Record::class, $record);
				}
				$this->session->attach($schema, $objects, $bindings);
			}
		};

		// Flat writable read skips FetchedRow / track().
		$flat = $session->query($posts)->select('id')->to(stdClass::class)->writable($handler)->fetchOne(1);
		self::assertNotNull($flat);
		self::assertSame(1, $handler->attachCalls);
		self::assertSame(0, $handler->trackCalls);

		// Structured nested writable read skips FetchedRow / track() and releases temporary execution contexts.
		$nestedQuery = $session->query($posts)->select('id');
		$nestedQuery->images->select('id', 'caption');
		$nested = $nestedQuery->to(stdClass::class)->writable($handler)->fetchOne(1);
		self::assertNotNull($nested);
		self::assertSame(2, $handler->attachCalls);
		self::assertSame(0, $handler->trackCalls);
		self::assertNotEmpty($handler->executionContexts);

		gc_collect_cycles();
		foreach ($handler->executionContexts as $contextRef) {
			self::assertNull($contextRef->get());
		}

		$post = $session->representations->recordOf($nested);
		self::assertNotNull($post);
		self::assertTrue($post->has('images', $nested));
		self::assertCount(3, $post->get('images', $nested));
	}

	/**
	 * @param iterable<object, mixed> $projections
	 * @return list<object>
	 */
	private static function projectedObjects(iterable $projections): array
	{
		$objects = [];
		foreach ($projections as $object => $_) {
			$objects[] = $object;
		}

		return $objects;
	}

	private function fixture(): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->hasOne('cover', 'images')->innerKey('id')->outerKey('postId');
		$posts->hasMany('images', 'images')->innerKey('id')->outerKey('postId');
		$posts->relation('latestImage', FirstOfManyRelation::class)
			->collection('images')->innerKey('id')->outerKey('postId')->orderBy(['id' => 'desc']);
		$images = $definitions->collection('images')->primaryKey('id');
		$images->field('id', 'int');
		$images->field('postId', 'int')->column('post_id')->nullable(true);
		$images->field('caption', 'string');
		$images->belongsTo('post', 'posts')->innerKey('postId')->outerKey('id')->nullable(true);
		$posts->hasMany('tags', 'tags')->innerKey('id')->outerKey('postId');
		$tags = $definitions->collection('tags')->primaryKey('id')->unique('code');
		$tags->field('id', 'int');
		$tags->field('postId', 'int')->column('post_id');
		$tags->field('code', 'string');
		$registry = $definitions->build();
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY, post_id INTEGER, code TEXT UNIQUE)');
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY)');
		$database->sql('CREATE TABLE images (id INTEGER PRIMARY KEY, post_id INTEGER, caption TEXT)');
		$database->sql('INSERT INTO posts VALUES (1), (2)');
		$database->sql("INSERT INTO images VALUES (14, 1, 'a'), (15, 1, 'b'), (16, 1, 'c')");

		return [new Session($database, $registry), $registry->getCollection('posts'), $registry->getCollection('images'), $registry->getCollection('tags')];
	}
}
