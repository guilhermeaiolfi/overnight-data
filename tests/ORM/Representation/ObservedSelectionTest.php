<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\FirstOfManyRelation;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use ON\Data\Schema\RelationLoadKnowledge as Coverage;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;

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
		self::assertSame('updated', $all->images[0]->caption);
		self::assertSame([16, 15, 14], array_column($all->images, 'id'));
		self::assertSame([14], array_column($page->images, 'id'));
		self::assertSame($baseline['latestImage']['members'], $tracker->trackedOf($all)->relationBaselines['latestImage']['members']);
		self::assertNull($empty->latestImage);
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
		$registry = $definitions->build();
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY)');
		$database->sql('CREATE TABLE images (id INTEGER PRIMARY KEY, post_id INTEGER, caption TEXT)');
		$database->sql('INSERT INTO posts VALUES (1), (2)');
		$database->sql("INSERT INTO images VALUES (14, 1, 'a'), (15, 1, 'b'), (16, 1, 'c')");

		return [new Session($database, $registry), $registry->getCollection('posts'), $registry->getCollection('images')];
	}
}
