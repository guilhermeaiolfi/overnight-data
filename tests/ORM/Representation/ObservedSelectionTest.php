<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use ON\Data\Query\Result\WritableQuerySessionInterface;
use ON\Data\Record\Record;
use ON\Data\Record\RecordSlice;
use ON\Data\Record\RelationCoverage as Coverage;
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
		self::assertNull($session->representations->getRepresentation($plain));
		self::assertSame([], $session->recordStore->query($images)->getAll());
		$all = $query->writable($session)->fetchOne(1);
		$empty = $query->fetchOne(2);
		$pageQuery = $session->query($posts);
		$pageQuery->select($pageQuery->id);
		$pageQuery->images->select('id', 'caption')->orderBy($pageQuery->images->id->asc())->limit(1);
		$page = $pageQuery->to(stdClass::class)->writable($session)->fetchOne(1);
		$tracker = $session->representations;
		$baseline = $tracker->getRepresentation($all)->getRelationBaselines();
		self::assertSame($tracker->getRecord($all), $tracker->getRecord($page));
		self::assertSame([16, 15, 14], array_column($all->images, 'id'));
		$post = $tracker->getRecord($all);
		$allRep = $tracker->getRepresentation($all);
		$pageRep = $tracker->getRepresentation($page);
		$emptyRep = $tracker->getRepresentation($empty);
		self::assertTrue($pageRep->has('id'));
		self::assertSame(1, $pageRep->get('id'));
		self::assertTrue($allRep->has('images'));
		self::assertSame($baseline['images']['members'], $allRep->get('images'));
		self::assertSame([$tracker->getRecord($page->images[0])], $pageRep->get('images'));
		self::assertTrue($allRep->has('latestImage'));
		self::assertSame($tracker->getRecord($all->images[0]), $allRep->get('latestImage'));
		self::assertTrue($emptyRep->has('latestImage'));
		self::assertNull($emptyRep->get('latestImage'));
		self::assertTrue($emptyRep->has('images'));
		self::assertSame([], $emptyRep->get('images'));
		self::assertSame(16, $all->latestImage->id);
		self::assertSame([$tracker->getRecord($all->images[0])], $baseline['latestImage']['members']);
		self::assertSame($tracker->getRecord($all->latestImage), $baseline['images']['members'][0]);
		self::assertSame(Coverage::Full, $baseline['images']['coverage']);
		self::assertSame(Coverage::Partial, $tracker->getRepresentation($page)->getRelation('images')->getCoverage());
		self::assertSame([$baseline['images']['members'][2]], $tracker->getRepresentation($page)->getRelation('images')->getMembers());
		self::assertSame([], $tracker->getRepresentation($empty)->getRelation('latestImage')->getMembers());
		self::assertSame([], $empty->images);
		self::assertNull($empty->latestImage);
		self::assertCount(3, $session->recordStore->query($images)->getAll());
		$session->update(['id' => 16, 'caption' => 'updated'], $images);
		self::assertTrue($session->flush());
		self::assertSame('updated', $all->latestImage->caption);
		self::assertSame('updated', $tracker->getRepresentation($all->latestImage)->get('caption'));
		self::assertSame('updated', $all->images[0]->caption);
		self::assertSame([16, 15, 14], array_column($all->images, 'id'));
		self::assertSame([14], array_column($page->images, 'id'));
		self::assertSame(array_map($session->recordStore->getCurrent(...), $baseline['latestImage']['members']), $tracker->getRepresentation($all)->getRelation('latestImage')->getMembers());
		self::assertNull($empty->latestImage);
	}

	public function testSelectedRelationWithoutADtoPropertyStillPopulatesTheObservedSlice(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$query = $session->query($posts)->select('id');
		$query->images->select('caption');
		$post = $query->to(PostIdOnly::class)->writable($session)->fetchOne(1);

		self::assertSame(1, $post->id);
		$slice = $session->recordStore->query(new RecordSlice($images, ['postId'], [1]));
		self::assertSame(Coverage::Full, $slice->getCoverage());
		self::assertCount(3, $slice->getAll());
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testFullAndPartialObservationsOfTheSameSlicePreserveCompleteCoverage(bool $fullFirst): void
	{
		[$session, $posts, $images] = $this->fixture();
		$session->load($images, ['id' => 99, 'postId' => 1, 'caption' => 'stale-one']);
		$session->load($images, ['id' => 98, 'postId' => 2, 'caption' => 'stale-two']);

		$query = $session->query($posts)->select('id');
		$query->orderBy($query->id->asc());
		if ($fullFirst) {
			$query->images->select('id', 'caption')->orderBy($query->images->id->asc());
			$query->featuredImages->select('id', 'caption')->orderBy($query->featuredImages->id->asc())->limit(1);
		} else {
			$query->featuredImages->select('id', 'caption')->orderBy($query->featuredImages->id->asc())->limit(1);
			$query->images->select('id', 'caption')->orderBy($query->images->id->asc());
		}

		[$first, $second] = $query->to(stdClass::class)->writable($session)->fetchAll();
		self::assertSame([14, 15, 16], array_column($first->images, 'id'));
		self::assertSame([14], array_column($first->featuredImages, 'id'));
		self::assertSame([], $second->images);
		self::assertSame([], $second->featuredImages);

		$oneSlice = $session->recordStore->query(new RecordSlice($images, ['postId'], [1]));
		self::assertSame(Coverage::Full, $oneSlice->getCoverage());
		$oneIds = array_map(static fn (Record $record): mixed => $record->get('id'), $oneSlice->getAll());
		sort($oneIds);
		self::assertSame([14, 15, 16], $oneIds);

		$twoSlice = $session->recordStore->query(new RecordSlice($images, ['postId'], [2]));
		self::assertSame(Coverage::Full, $twoSlice->getCoverage());
		self::assertSame([], $twoSlice->getAll());
	}

	public function testFirstOfManyReportsFullPropertyCoverageWithoutClaimingUnderlyingSlice(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$query = $session->query($posts)->select('id');
		$query->orderBy($query->id->asc());
		$query->latestImage->select('id', 'caption');
		[$first, $second] = $query->to(stdClass::class)->writable($session)->fetchAll();

		self::assertSame(Coverage::Full, $session->representations->getRepresentation($first)->getRelation('latestImage')->getCoverage());
		self::assertSame(Coverage::Full, $session->representations->getRepresentation($second)->getRelation('latestImage')->getCoverage());
		self::assertSame(Coverage::Partial, $session->recordStore->query(new RecordSlice($images, ['postId'], [1]))->getCoverage());
		self::assertSame(Coverage::Unknown, $session->recordStore->query(new RecordSlice($images, ['postId'], [2]))->getCoverage());
	}

	public function testRepeatedReadsReleaseTheirDtoContextsWhileTheSessionStaysAlive(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$query = $session->query($posts)->select('id');
		$query->images->select('id', 'caption');
		$query->to(stdClass::class)->writable($session);
		$store = $session->recordStore;
		$held = $query->fetchOne(1);
		$record = $session->representations->getRecord($held);
		$heldRep = $session->representations->getRepresentation($held);
		$members = $heldRep->get('images');
		for ($pass = 0; $pass < 10; ++$pass) {
			$dto = null;

			try {
				$session->read(function () use (&$dto, $query, $pass): void {
					$dto = $query->fetchOne(1);
					if ($pass % 2) {
						throw new RuntimeException('abort');
					}
				});
			} catch (RuntimeException $error) {
				self::assertSame('abort', $error->getMessage());
				self::assertNull($session->representations->getRepresentation($dto));
				unset($error);
			}
			$weak = WeakReference::create($dto);
			$child = WeakReference::create($dto->images[0]);
			unset($dto);
			gc_collect_cycles();
			self::assertNull($weak->get());
			self::assertNull($child->get());
		}
		self::assertSame($members, $heldRep->get('images'));
		self::assertCount(3, $store->query($images)->getAll());
	}

	public function testUnselectedPathCannotReadAnotherContextOrAnImplicitField(): void
	{
		[$session, $posts] = $this->fixture();
		$query = $session->query($posts)->select('id');
		$query->latestImage->select('caption');
		$dto = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$record = $session->representations->getRecord($dto);
		$image = $session->representations->getRepresentation($dto)->get('latestImage');
		$childRep = $session->representations->getRepresentation($dto->latestImage);
		self::assertTrue($image->has('id'));
		self::assertFalse($childRep->has('id'));

		try {
			$childRep->get('id');
			self::fail('Unselected path was readable.');
		} catch (OutOfBoundsException $error) {
			self::assertStringContainsString('not loaded', $error->getMessage());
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
		$record = $session->representations->getRecord($image);
		self::assertSame(1, $record->get('postId'));
		self::assertCount(1, $session->navigate($images->getRelation('post'), $record)['members']);
		$image->caption = 'updated';
		self::assertTrue($session->flush());
		self::assertNull($image->post);
		self::assertTrue($session->getLastReconciliation()->isComplete());
		$baseline = $session->representations->getRepresentation($image)->getRelationBaselines()['post'];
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
		$baseline = $session->representations->getRepresentation($image)->getRelationBaselines()['post'];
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
		self::assertSame($clear, $session->getLastReconciliation()->hasIssueFor($image, 'post', ReconciliationIssueKind::LateLocalEdit));
		$baseline = $session->representations->getRepresentation($image)->getRelationBaselines()['post'];
		self::assertSame([$session->representations->getRecord($other)], $baseline['members']);
		self::assertSame(Coverage::Partial, $baseline['coverage']);
		if ($clear) {
			self::assertTrue($session->flush());
			self::assertNull($session->representations->getRecord($image)->get('postId'));
		}
	}

	public function testPartialHasOneIndexCanDisproveTheOldMember(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$session->getDatabase()->sql('UPDATE images SET post_id = 2 WHERE id = 14');
		$query = $session->query($posts);
		$query->select($query->id);
		$query->cover->separate()->select('id')->where($query->cover->id->eq(14));
		$post = $query->to(stdClass::class)->writable($session)->fetchOne(2);
		self::assertSame(14, $post->cover->id);
		$session->update(['id' => 14, 'postId' => 1], $images);
		$session->update(['id' => 15, 'postId' => 2], $images);
		self::assertTrue($session->flush());
		self::assertSame(Coverage::Partial, $session->recordStore->query(new RecordSlice($images, ['postId'], [2]))->getCoverage());
		self::assertNull($post->cover);
		self::assertSame([], $session->representations->getRepresentation($post)->getRelation('cover')->getMembers());
	}

	public function testFailedSecondBranchRestoresTrackedProjectionsAndAllowsRetry(): void
	{
		[$session, $posts, $images, $tags] = $this->fixture();
		$store = $session->recordStore;
		$tracker = $session->representations;
		$query = $session->query($posts);
		$query->select($query->id);
		$query->images->select('id', 'caption')->orderBy($query->images->id->asc());
		$original = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$owner = $tracker->getRecord($original);
		$first = $tracker->getRecord($original->images[0]);
		$baseline = $tracker->getRepresentation($original)->getRelationBaselines();
		self::assertSame(1, iterator_count($tracker->getProjections($owner)));
		self::assertSame(1, iterator_count($tracker->getProjections($first)));
		$tag = $store->ingest($tags, ['id' => 21, 'code' => 'old']);
		$other = $store->ingest($tags, ['id' => 22, 'code' => 'new']);
		$db = $session->getDatabase();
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

		self::assertSame($owner, $tracker->getRecord($original));
		self::assertSame($baseline, $tracker->getRepresentation($original)->getRelationBaselines());
		self::assertSame(1, iterator_count($tracker->getProjections($owner)));
		self::assertSame(1, iterator_count($tracker->getProjections($first)));
		self::assertSame($first, $store->find($images->getKey(14)));
		self::assertSame('a', $first->get('caption'));
		self::assertNull($store->find($images->getKey(17)));
		self::assertSame($baseline['images']['members'], $store->query(new RecordSlice($images, ['postId'], [1]))->getAll());
		self::assertSame(Coverage::Full, $store->query(new RecordSlice($images, ['postId'], [1]))->getCoverage());
		self::assertSame(Coverage::Unknown, $store->query(new RecordSlice($tags, ['postId'], [1]))->getCoverage());
		self::assertSame($other, $store->query(new RecordSlice($tags, ['code'], ['new']))->getOne());

		$db->sql("UPDATE tags SET code = 'old' WHERE id = 21");
		$retry = $query->fetchOne(1);
		self::assertSame($owner, $tracker->getRecord($retry));
		self::assertSame($tag->getIdentity(), $tracker->getRecord($retry->tags[0])->getIdentity());
		self::assertSame($first->getIdentity(), $tracker->getRecord($retry->images[0])->getIdentity());
		self::assertSame('changed', $store->getCurrent($first)->get('caption'));
		self::assertSame([14, 15, 16, 17], array_column($retry->images, 'id'));
		self::assertSame(Coverage::Full, $store->query(new RecordSlice($tags, ['postId'], [1]))->getCoverage());
	}

	public function testFailedManagedReadNeverPublishesQueryProjectionsAndAllowsRetry(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$query = $session->query($posts)->select('id');
		$query->images->select('id', 'caption')->orderBy($query->images->id->asc());
		$query->to(stdClass::class)->writable($session);

		$dto = null;
		$child = null;

		try {
			$session->read(static function ($store) use ($session, $posts, $query, &$dto, &$child): void {
				$dto = $query->fetchOne(1);
				$child = $dto->images[0];

				self::assertCount(1, $store->query($posts)->getAll());
				self::assertSame([], $session->recordStore->query($posts)->getAll());
				self::assertNull($session->representations->getRepresentation($dto));
				self::assertNull($session->representations->getRepresentation($child));

				throw new RuntimeException('Abort outer load');
			});
			self::fail('Outer read must abort.');
		} catch (RuntimeException $error) {
			self::assertSame('Abort outer load', $error->getMessage());
		}

		self::assertNotNull($dto);
		self::assertNotNull($child);
		self::assertNull($session->representations->getRepresentation($dto));
		self::assertNull($session->representations->getRecord($dto));
		self::assertNull($session->representations->getRepresentation($child));
		self::assertNull($session->representations->getRecord($child));
		self::assertSame([], $session->recordStore->query($posts)->getAll());
		self::assertSame([], $session->recordStore->query($images)->getAll());

		// Editing surviving objects from the aborted read must not produce any write.
		$child->caption = 'edited-after-abort';
		$dto->images = [];
		self::assertTrue($session->flush());
		self::assertSame(['caption' => 'a'], $session->getDatabase()->fetchOne('SELECT caption FROM images WHERE id = 14'));

		// Retry succeeds cleanly and does not leak aborted DTOs into reverse lookups.
		$retry = $query->fetchOne(1);
		$owner = $session->representations->getRecord($retry);
		$firstImage = $session->representations->getRecord($retry->images[0]);
		self::assertNotNull($owner);
		self::assertNotNull($firstImage);
		self::assertSame([$retry], self::projectedObjects($session->representations->getProjections($owner)));
		self::assertSame([$retry->images[0]], self::projectedObjects($session->representations->getProjections($firstImage)));
		self::assertSame('a', $retry->images[0]->caption);
	}

	public function testFailedManagedReadPreservesEarlierObservationsAndParticipation(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$tracker = $session->representations;
		$query = $session->query($posts)->select('id');
		$query->images->select('id', 'caption')->orderBy($query->images->id->asc());
		$query->to(stdClass::class)->writable($session);

		$earlier = $query->fetchOne(1);
		$owner = $tracker->getRecord($earlier);
		$firstImage = $tracker->getRecord($earlier->images[0]);
		$earlierTracked = $tracker->getRepresentation($earlier);
		$earlierBaselines = $earlierTracked->getRelationBaselines();
		// Materialize reverse lookup before the aborted scope to verify $byOwner restoration too.
		self::assertSame([$earlier], self::projectedObjects($tracker->getProjections($owner)));
		self::assertSame([$earlier->images[0]], self::projectedObjects($tracker->getProjections($firstImage)));

		$second = null;

		try {
			$session->read(static function () use ($session, $query, $posts, $earlier, $earlierTracked, &$second): void {
				$second = $query->fetchOne(1);
				$session->loadRelation($posts->getRelation('tags'), [1], $earlier);
				$session->loadRelation($posts->getRelation('images'), [1], $earlier, Coverage::Partial, filtered: true);
				$session->load($posts, ['id' => 1], $earlier);
				$session->ignore($earlier);
				self::assertSame($earlierTracked, $session->representations->getRepresentation($earlier));
				self::assertFalse($session->representations->isIgnored($earlier));

				throw new RuntimeException('Abort outer mutations');
			});
			self::fail('Outer read must abort.');
		} catch (RuntimeException $error) {
			self::assertSame('Abort outer mutations', $error->getMessage());
		}

		self::assertNotNull($second);
		self::assertNull($tracker->getRepresentation($second));
		self::assertNull($tracker->getRepresentation($second->images[0]));
		self::assertSame($earlierTracked, $tracker->getRepresentation($earlier));
		self::assertFalse($session->representations->isIgnored($earlier));
		self::assertSame($earlierBaselines, $earlierTracked->getRelationBaselines());
		self::assertSame([$earlier], self::projectedObjects($tracker->getProjections($owner)));
		self::assertSame([$earlier->images[0]], self::projectedObjects($tracker->getProjections($firstImage)));

		// Editing the surviving earlier projection still flushes; editing the aborted projection does not.
		$second->images[0]->caption = 'aborted-edit';
		$earlier->images[0]->caption = 'kept-edit';
		self::assertTrue($session->flush());
		self::assertSame(['caption' => 'kept-edit'], $session->getDatabase()->fetchOne('SELECT caption FROM images WHERE id = 14'));
	}

	public function testNestedAdoptParticipatesInOuterReadRollbackAndCaughtInnerFailure(): void
	{
		[$session, $posts, $images] = $this->fixture();
		$tracker = $session->representations;
		$query = $session->query($posts)->select('id');
		$query->images->select('id', 'caption');
		$schema = $query->getRepresentationSchema();

		$existingChild = (object) ['id' => 14, 'caption' => 'a'];
		$session->adopt($existingChild, $schema->getRelation('images')->getRelatedSchema());
		$existingChildRecord = $tracker->getRecord($existingChild);
		$existingChildTracked = $tracker->getRepresentation($existingChild);
		self::assertSame([$existingChild], self::projectedObjects($tracker->getProjections($existingChildRecord)));

		$adopted = (object) ['id' => 1, 'images' => [$existingChild, (object) ['id' => 15, 'caption' => 'b']]];
		$newChild = $adopted->images[1];

		try {
			$session->read(static function () use ($session, $adopted, $schema): void {
				$session->adopt($adopted, $schema);

				throw new RuntimeException('Abort adopted outer');
			});
			self::fail('Outer read must abort.');
		} catch (RuntimeException $error) {
			self::assertSame('Abort adopted outer', $error->getMessage());
		}

		self::assertNull($tracker->getRepresentation($adopted));
		self::assertNull($tracker->getRepresentation($newChild));
		self::assertSame($existingChildTracked, $tracker->getRepresentation($existingChild));
		self::assertSame([$existingChild], self::projectedObjects($tracker->getProjections($existingChildRecord)));
		self::assertSame([], $session->recordStore->query($posts)->getAll());
		self::assertNull($session->recordStore->find($images->getKey(15)));

		// Editing the aborted adopted objects produces no writes.
		$newChild->caption = 'should-not-write';
		self::assertTrue($session->flush());
		self::assertSame(['caption' => 'b'], $session->getDatabase()->fetchOne('SELECT caption FROM images WHERE id = 15'));

		// Caught inner failure leaves outer query + adopt intact, and outer retry succeeds.
		$outerDto = null;
		$innerAborted = (object) ['id' => 2, 'images' => [(object) ['id' => 16, 'caption' => 'c']]];
		$session->read(static function () use ($session, $query, $adopted, $innerAborted, $schema, &$outerDto): void {
			$outerDto = $query->to(stdClass::class)->writable($session)->fetchOne(1);

			try {
				$session->read(static function () use ($session, $innerAborted, $schema): void {
					$session->adopt($innerAborted, $schema);

					throw new RuntimeException('Inner adopt abort');
				});
			} catch (RuntimeException $error) {
				self::assertSame('Inner adopt abort', $error->getMessage());
			}

			$session->adopt($adopted, $schema);
		});

		self::assertNotNull($outerDto);
		self::assertNull($tracker->getRepresentation($innerAborted));
		self::assertNull($tracker->getRepresentation($innerAborted->images[0]));
		self::assertNull($session->recordStore->find($posts->getKey(2)));
		self::assertNotNull($tracker->getRepresentation($outerDto));
		self::assertNotNull($tracker->getRepresentation($adopted));
		self::assertNotNull($tracker->getRepresentation($newChild));
		self::assertSame($tracker->getRecord($outerDto), $tracker->getRecord($adopted));
		self::assertSame([$outerDto, $adopted], self::projectedObjects($tracker->getProjections($tracker->getRecord($outerDto))));
	}

	public function testTrackingReleasesExecutionContexts(): void
	{
		[$session, $posts] = $this->fixture();
		$handler = new class ($session) implements WritableQuerySessionInterface {
			public int $trackCalls = 0;

			/** @var list<WeakReference<object>> */
			public array $executionContexts = [];

			public function __construct(private readonly Session $session)
			{
			}

			public function assertWritable(RepresentationSchema $schema): void
			{
				$this->session->assertWritable($schema);
			}

			public function track(WeakMap $bindings): void
			{
				++$this->trackCalls;
				$this->executionContexts[] = WeakReference::create($bindings);
				foreach ($bindings as $representation) {
					if ($representation->getRelations() !== []) {
						$this->executionContexts[] = WeakReference::create($representation);
					}
				}
				$this->session->track($bindings);
			}
		};

		$flat = $session->query($posts)->select('id')->to(stdClass::class)->writable($handler)->fetchOne(1);
		self::assertNotNull($flat);
		self::assertSame(1, $handler->trackCalls);

		$nestedQuery = $session->query($posts)->select('id');
		$nestedQuery->images->select('id', 'caption');
		$nested = $nestedQuery->to(stdClass::class)->writable($handler)->fetchOne(1);
		self::assertNotNull($nested);
		self::assertSame(2, $handler->trackCalls);
		self::assertNotEmpty($handler->executionContexts);

		gc_collect_cycles();
		foreach ($handler->executionContexts as $contextRef) {
			self::assertNull($contextRef->get());
		}

		$nestedRep = $session->representations->getRepresentation($nested);
		self::assertNotNull($nestedRep);
		self::assertTrue($nestedRep->has('images'));
		self::assertCount(3, $nestedRep->get('images'));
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
		$posts->hasMany('featuredImages', 'images')->innerKey('id')->outerKey('postId');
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

final class PostIdOnly
{
	public int $id;
}
