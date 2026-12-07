<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Field\Generator\DatabaseGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Exception\InvalidCommandException;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\ChangeSet;
use ON\Data\ORM\Persistence\ExpectedAffectedRows;
use ON\Data\ORM\Persistence\FlushCompiler;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Persistence\RowTarget;
use ON\Data\ORM\Record\RecordLifecycle;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Record\ValueRef;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\Query\CollectionFieldSource;
use function ON\Data\Query\x;
use ON\Data\Schema\RelationLoadKnowledge;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Support\Relation\RecordingRelationPersistencePlanner;

final class FlushCompilerTest extends TestCase
{
	use OrmFixture;

	protected function setUp(): void
	{
		RecordingRelationPersistencePlanner::reset();
	}

	public function testMergesScalarUpdateAndRelationFkUpdateIntoSingleWrite(): void
	{
		[$users, $posts] = $this->hasManyRegistry();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$post = new RecordSnapshot(
			$posts,
			$posts->getKey(5),
			$posts->getKey(5)->getHash(),
			RecordLifecycle::DIRTY,
			['id' => 5, 'title' => 'Old', 'user_id' => null],
			['id' => 5, 'title' => 'New', 'user_id' => null],
		);

		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[$post],
			[new ToManyRelationChange($owner, 'posts', [], [$post], [], RelationLoadKnowledge::Unknown)],
			[$owner, $post],
		));

		self::assertCount(1, $plan->getWrites());
		$write = $plan->getWrites()[0];
		self::assertSame(RowEffectOperation::Update, $write->operation);
		self::assertSame($post, $write->record);
		self::assertSame('New', $write->values['title']);
		self::assertSame(10, $write->values['user_id']->resolve());
	}

	public function testMergesNewInsertNullPlaceholderWithRelationFkUpdateIntoSingleInsert(): void
	{
		[$users, $posts] = $this->hasManyRegistry();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$post = RecordSnapshot::new($posts, ['title' => 'Draft', 'user_id' => null]);

		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[$post],
			[new ToManyRelationChange($owner, 'posts', [], [$post], [], RelationLoadKnowledge::Unknown)],
			[$owner, $post],
		));

		self::assertCount(1, $plan->getWrites());
		$write = $plan->getWrites()[0];
		self::assertSame(RowEffectOperation::Insert, $write->operation);
		self::assertSame($post, $write->record);
		self::assertSame('Draft', $write->values['title']);
		self::assertSame(10, $write->values['user_id']->resolve());
	}

	public function testReportsTwoOriginFieldConflictBetweenRecordAndRelation(): void
	{
		[$users, $posts] = $this->hasManyRegistry();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$post = new RecordSnapshot(
			$posts,
			$posts->getKey(5),
			$posts->getKey(5)->getHash(),
			RecordLifecycle::DIRTY,
			['id' => 5, 'title' => 'T', 'user_id' => null],
			['id' => 5, 'title' => 'T', 'user_id' => 99],
		);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("Conflicting writes to 'posts.user_id'");
		$this->expectExceptionMessage("record 'posts'");
		$this->expectExceptionMessage("relation 'users.posts'");

		(new FlushCompiler())->compile(new ChangeSet(
			[$post],
			[new ToManyRelationChange($owner, 'posts', [], [$post], [], RelationLoadKnowledge::Unknown)],
			[$owner, $post],
		));
	}

	public function testReportsTwoOriginFieldConflictBetweenTwoRelations(): void
	{
		[$users, $posts] = $this->hasManyRegistry();
		$u1 = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$u2 = RecordSnapshot::clean($users->getKey(2), ['id' => 2]);
		$post = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'user_id' => null]);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("Conflicting writes to 'posts.user_id'");
		$this->expectExceptionMessage("relation 'users.posts' (users#id=1)");
		$this->expectExceptionMessage("relation 'users.posts' (users#id=2)");

		(new FlushCompiler())->compile(new ChangeSet(
			[],
			[
				new ToManyRelationChange($u1, 'posts', [], [$post], [], RelationLoadKnowledge::Unknown),
				new ToManyRelationChange($u2, 'posts', [], [$post], [], RelationLoadKnowledge::Unknown),
			],
			[$u1, $u2, $post],
		));
	}

	public function testRejectsInsertVsDeleteAndExistingInsertVsUpdateConflicts(): void
	{
		$registry = new Registry();
		$posts = $registry->collection('posts');
		$posts->primaryKey('id')->field('id', 'int')->end();
		$users = $registry->collection('users');
		$users->primaryKey('id')->field('id', 'int')->end();
		$users->hasMany('posts', 'posts')->persistencePlanner(RecordingRelationPersistencePlanner::class);

		$user = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$target = RowTarget::unique($posts, ['id' => 77]);

		RecordingRelationPersistencePlanner::$effectsCallback = static function () use ($target): iterable {
			yield RowEffect::insert($target, ['id' => 77]);
			yield RowEffect::delete($target);
		};

		try {
			(new FlushCompiler())->compile(new ChangeSet(
				[],
				[new ToManyRelationChange($user, 'posts', [], [], [], RelationLoadKnowledge::Unknown)],
				[$user],
			));
			self::fail('Expected insert vs delete conflict.');
		} catch (StateException $exception) {
			self::assertStringContainsString('insert from', $exception->getMessage());
			self::assertStringContainsString('delete from', $exception->getMessage());
		}

		$existing = RecordSnapshot::clean($posts->getKey(55), ['id' => 55]);
		RecordingRelationPersistencePlanner::$effectsCallback = static function () use ($existing): iterable {
			yield RowEffect::insert($existing, ['id' => 55]);
			yield RowEffect::update($existing, ['id' => 55]);
		};

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('conflicts with update from');

		(new FlushCompiler())->compile(new ChangeSet(
			[],
			[new ToManyRelationChange($user, 'posts', [], [], [], RelationLoadKnowledge::Unknown)],
			[$user, $existing],
		));
	}

	public function testRejectsNonNoOpUpdateAgainstDeletionWhileStrippingNoOpUpdate(): void
	{
		[$users, $posts] = $this->hasManyRegistry();
		$owner = RecordSnapshot::clean($users->getKey(10), ['id' => 10]);
		$removedPost = new RecordSnapshot(
			$posts,
			$posts->getKey(5),
			$posts->getKey(5)->getHash(),
			RecordLifecycle::REMOVED,
			['id' => 5, 'user_id' => 99],
			['id' => 5, 'user_id' => 99],
		);

		try {
			(new FlushCompiler())->compile(new ChangeSet(
				[$removedPost],
				[new ToManyRelationChange($owner, 'posts', [], [$removedPost], [], RelationLoadKnowledge::Unknown)],
				[$owner, $removedPost],
			));
			self::fail('Expected update vs deletion conflict.');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for deletion while another relation writes to it', $exception->getMessage());
		}

		// When the relation writes the same value as original on a removed record, it is a harmless no-op.
		$removedMatchingPost = new RecordSnapshot(
			$posts,
			$posts->getKey(5),
			$posts->getKey(5)->getHash(),
			RecordLifecycle::REMOVED,
			['id' => 5, 'user_id' => 10],
			['id' => 5, 'user_id' => 10],
		);

		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[$removedMatchingPost],
			[new ToManyRelationChange($owner, 'posts', [], [$removedMatchingPost], [], RelationLoadKnowledge::Unknown)],
			[$owner, $removedMatchingPost],
		));

		self::assertCount(1, $plan->getWrites());
		self::assertSame(RowEffectOperation::Delete, $plan->getWrites()[0]->operation);

		// A clean record whose planned relation write matches its original FK is stripped as a no-op,
		// and a dirty snapshot with empty dirty values is marked no-op clean.
		$cleanAlreadyAttached = RecordSnapshot::clean($posts->getKey(6), ['id' => 6, 'user_id' => 10]);
		$dirtyNoOpPost = new RecordSnapshot(
			$posts,
			$posts->getKey(7),
			$posts->getKey(7)->getHash(),
			RecordLifecycle::DIRTY,
			['id' => 7, 'user_id' => 10],
			['id' => 7, 'user_id' => 10],
		);
		$noOpPlan = (new FlushCompiler())->compile(new ChangeSet(
			[$dirtyNoOpPost],
			[new ToManyRelationChange(
				RecordSnapshot::clean($users->getKey(10), ['id' => 10]),
				'posts',
				[],
				[$cleanAlreadyAttached],
				[],
				RelationLoadKnowledge::Unknown,
			)],
			[$owner, $cleanAlreadyAttached, $dirtyNoOpPost],
		));

		self::assertSame([], $noOpPlan->getWrites());
		self::assertSame([$dirtyNoOpPost->getStateHash()], $noOpPlan->getNoOpCleanRecords());
	}

	public function testRejectsImmutablePrimaryKeyMutationWithOrigin(): void
	{
		$registry = new Registry();
		$posts = $registry->collection('posts');
		$posts->primaryKey('id')->field('id', 'int')->end();
		$post = new RecordSnapshot(
			$posts,
			$posts->getKey(5),
			$posts->getKey(5)->getHash(),
			RecordLifecycle::DIRTY,
			['id' => 5],
			['id' => 9],
		);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("Cannot edit primary key field 'posts.id' on existing record via record 'posts'");

		(new FlushCompiler())->compile(new ChangeSet([$post]));
	}

	public function testBindsUniqueTargetToTrackedNewRecordByConcreteAndSymbolicValues(): void
	{
		[$users, $tags, $through] = $this->m2mSurrogateRegistry();
		$user = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$tag = RecordSnapshot::clean($tags->getKey(2), ['id' => 2]);
		$pivot = RecordSnapshot::new($through, ['user_id' => 1, 'tag_id' => 2, 'role' => 'lead']);

		$concretePlan = (new FlushCompiler())->compile(new ChangeSet(
			[$pivot],
			[new ToManyRelationChange($user, 'tags', [], [$tag], [], RelationLoadKnowledge::Unknown)],
			[$user, $tag, $pivot],
		));

		self::assertCount(1, $concretePlan->getWrites());
		$write = $concretePlan->getWrites()[0];
		self::assertSame($pivot, $write->record);
		self::assertSame('lead', $write->values['role']);
		self::assertSame(1, $write->values['user_id']);

		// Symbolic matching when owner is NEW and another planner sets ValueRef on the pivot record.
		$registry = new Registry();
		$sTags = $registry->collection('tags');
		$sTags->primaryKey('id')->field('id', 'int')->end();
		$sThrough = $registry->collection('user_tag');
		$sThrough->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->field('role', 'string')->end();
		$sUsers = $registry->collection('users')->primaryKey('id')->field('id', 'int')->autoIncrement(true)->end();
		$sUsers->relation('tags', M2MRelation::class)->collection('tags')->innerKey('id')->outerKey('id')
			->through('user_tag')->innerKey('user_id')->outerKey('tag_id')->end();
		$sUsers->hasMany('pivots', 'user_tag')->innerKey('id')->outerKey('user_id');

		$newUser = RecordSnapshot::new($sUsers, []);
		$cleanTag = RecordSnapshot::clean($sTags->getKey(3), ['id' => 3]);
		$newPivot = RecordSnapshot::new($sThrough, ['tag_id' => 3, 'role' => 'owner', 'user_id' => null]);

		$symbolicPlan = (new FlushCompiler())->compile(new ChangeSet(
			[$newUser, $newPivot],
			[
				new ToManyRelationChange($newUser, 'pivots', [], [$newPivot], [], RelationLoadKnowledge::Unknown),
				new ToManyRelationChange($newUser, 'tags', [], [$cleanTag], [], RelationLoadKnowledge::Unknown),
			],
			[$newUser, $cleanTag, $newPivot],
		));

		self::assertCount(2, $symbolicPlan->getWrites());
		self::assertSame($newPivot, $symbolicPlan->getWrites()[1]->record);
		self::assertSame('owner', $symbolicPlan->getWrites()[1]->values['role']);
	}

	public function testRejectsAmbiguousMultiMatchUniqueTarget(): void
	{
		[$users, $tags, $through] = $this->m2mSurrogateRegistry();
		$user = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$tag = RecordSnapshot::clean($tags->getKey(2), ['id' => 2]);
		$pivotA = RecordSnapshot::new($through, ['user_id' => 1, 'tag_id' => 2, 'role' => 'a']);
		$pivotB = RecordSnapshot::new($through, ['user_id' => 1, 'tag_id' => 2, 'role' => 'b']);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("Ambiguous unique row target for collection 'user_tag'");

		(new FlushCompiler())->compile(new ChangeSet(
			[$pivotA, $pivotB],
			[new ToManyRelationChange($user, 'tags', [], [$tag], [], RelationLoadKnowledge::Unknown)],
			[$user, $tag, $pivotA, $pivotB],
		));
	}

	public function testMatchedUniqueDeleteAddsTupleGuardsAndEvictsOnZeroRows(): void
	{
		[$users, $tags, $through] = $this->m2mSurrogateRegistry();
		$user = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$tag = RecordSnapshot::clean($tags->getKey(2), ['id' => 2]);
		$pivot = RecordSnapshot::clean($through->getKey(50), ['id' => 50, 'user_id' => 1, 'tag_id' => 2, 'role' => 'member']);

		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[],
			[new ToManyRelationChange($user, 'tags', [], [], [$tag], RelationLoadKnowledge::Unknown)],
			[$user, $tag, $pivot],
		));

		self::assertCount(1, $plan->getWrites());
		$write = $plan->getWrites()[0];
		self::assertSame(RowEffectOperation::Delete, $write->operation);
		self::assertSame($pivot, $write->record);
		self::assertTrue($write->evictOnZeroRows);
		self::assertCount(2, $write->conditions);
		self::assertTrue($write->expectedAffectedRows->accepts(0));
		self::assertTrue($write->expectedAffectedRows->accepts(1));
		self::assertFalse($write->expectedAffectedRows->accepts(2));
	}

	public function testMatchedUniqueDeleteMatchesDirtyJoinKeyChangeOnPlannedValues(): void
	{
		[$users, $tags, $through] = $this->m2mSurrogateRegistry();
		$user = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$tag = RecordSnapshot::clean($tags->getKey(2), ['id' => 2]);
		$pivot = new RecordSnapshot(
			$through,
			$through->getKey(50),
			$through->getKey(50)->getHash(),
			RecordLifecycle::DIRTY,
			['id' => 50, 'user_id' => 9, 'tag_id' => 9, 'role' => 'old'],
			['id' => 50, 'user_id' => 1, 'tag_id' => 2, 'role' => 'edited'],
		);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('marked for deletion while another relation writes to it');

		(new FlushCompiler())->compile(new ChangeSet(
			[$pivot],
			[new ToManyRelationChange($user, 'tags', [], [], [$tag], RelationLoadKnowledge::Unknown)],
			[$user, $tag, $pivot],
		));
	}

	public function testRejectsBlindPkOnlyEditWithUnloadedTupleWriteExceptUnresolvedNewInsert(): void
	{
		[$users, $tags, $through] = $this->m2mSurrogateRegistry();
		$user = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$tag = RecordSnapshot::clean($tags->getKey(2), ['id' => 2]);
		$pkOnlyPivot = new RecordSnapshot(
			$through,
			$through->getKey(50),
			$through->getKey(50)->getHash(),
			RecordLifecycle::DIRTY,
			['id' => 50, 'role' => 'old'],
			['id' => 50, 'role' => 'new'],
		);

		try {
			(new FlushCompiler())->compile(new ChangeSet(
				[$pkOnlyPivot],
				[new ToManyRelationChange($user, 'tags', [], [], [$tag], RelationLoadKnowledge::Unknown)],
				[$user, $tag, $pkOnlyPivot],
			));
			self::fail('Expected ambiguous cross-address failure.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Ambiguous cross-address write', $exception->getMessage());
			self::assertStringContainsString('PK-only write', $exception->getMessage());
			self::assertStringContainsString('user_id, tag_id', $exception->getMessage());
		}

		// Attaching a brand-new record with a DB-generated key is guaranteed disjoint from any existing PK-only pivot.
		$newTag = RecordSnapshot::new($tags, ['label' => 'NewTag']);
		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[$pkOnlyPivot, $newTag],
			[new ToManyRelationChange($user, 'tags', [], [$newTag], [], RelationLoadKnowledge::Unknown)],
			[$user, $newTag, $pkOnlyPivot],
		));

		self::assertCount(3, $plan->getWrites());
	}

	public function testCoalescesDuplicateSameFlushUniqueInsertsFromForwardAndInverseM2M(): void
	{
		[$users, $tags] = $this->m2mSurrogateRegistry();
		$user = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$tag = RecordSnapshot::clean($tags->getKey(2), ['id' => 2]);

		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[],
			[
				new ToManyRelationChange($user, 'tags', [], [$tag], [], RelationLoadKnowledge::Unknown),
				new ToManyRelationChange($tag, 'users', [], [$user], [], RelationLoadKnowledge::Unknown),
			],
			[$user, $tag],
		));

		self::assertCount(1, $plan->getWrites());
		$write = $plan->getWrites()[0];
		self::assertSame(RowEffectOperation::Insert, $write->operation);
		self::assertCount(2, $write->origins);
	}

	public function testIntersectsCompatibleExpectedAffectedRowsAndRejectsDisjoint(): void
	{
		$registry = new Registry();
		$users = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$users->hasMany('posts', 'posts')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$posts = $registry->collection('posts');
		$posts->primaryKey('id')->field('id', 'int')->end()->field('name', 'string')->end();
		$user = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$target = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'name' => 'A']);

		RecordingRelationPersistencePlanner::$effectsCallback = static function () use ($target): iterable {
			yield RowEffect::update($target, ['name' => 'B'], expectedAffectedRows: ExpectedAffectedRows::zeroOrOne());
			yield RowEffect::update($target, ['name' => 'B'], expectedAffectedRows: ExpectedAffectedRows::exactly(1));
		};

		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[],
			[new ToManyRelationChange($user, 'posts', [], [], [], RelationLoadKnowledge::Unknown)],
			[$user, $target],
		));
		self::assertSame('1 row', $plan->getWrites()[0]->expectedAffectedRows->describe());

		RecordingRelationPersistencePlanner::$effectsCallback = static function () use ($target): iterable {
			yield RowEffect::update($target, ['name' => 'B'], expectedAffectedRows: ExpectedAffectedRows::exactly(1));
			yield RowEffect::update($target, ['name' => 'B'], expectedAffectedRows: ExpectedAffectedRows::exactly(2));
		};

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('Conflicting expected affected-row counts');

		(new FlushCompiler())->compile(new ChangeSet(
			[],
			[new ToManyRelationChange($user, 'posts', [], [], [], RelationLoadKnowledge::Unknown)],
			[$user, $target],
		));
	}

	public function testValidatesValueRefsAgainstDeletedSourcesAndMissingExistingFields(): void
	{
		[$users, $posts] = $this->hasManyRegistry();
		$removedOwner = new RecordSnapshot(
			$users,
			$users->getKey(10),
			$users->getKey(10)->getHash(),
			RecordLifecycle::REMOVED,
			['id' => 10],
			['id' => 10],
		);
		$child = RecordSnapshot::new($posts, ['title' => 'T']);

		try {
			(new FlushCompiler())->compile(new ChangeSet(
				[$removedOwner, $child],
				[new ToManyRelationChange($removedOwner, 'posts', [], [$child], [], RelationLoadKnowledge::Unknown)],
				[$removedOwner, $child],
			));
			self::fail('Expected deleted source ValueRef rejection.');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for deletion while another relation writes to it', $exception->getMessage());
		}

		// Non-PK join key missing on clean existing owner fails deterministically before SQL.
		$registry = new Registry();
		$people = $registry->collection('people')->primaryKey('id')->field('id', 'int')->end()->field('code', 'string')->end();
		$notes = $registry->collection('notes');
		$notes->primaryKey('id')->field('id', 'int')->end()->field('person_code', 'string')->end();
		$people->hasMany('notes', 'notes')->innerKey('code')->outerKey('person_code');

		$ownerMissingCode = RecordSnapshot::clean($people->getKey(7), ['id' => 7]);
		$note = RecordSnapshot::new($notes, []);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("missing required key field 'code'");

		(new FlushCompiler())->compile(new ChangeSet(
			[$note],
			[new ToManyRelationChange($ownerMissingCode, 'notes', [], [$note], [], RelationLoadKnowledge::Unknown)],
			[$ownerMissingCode, $note],
		));
	}

	public function testValidatesConcreteValueAgreementsAndDefersUnresolvedOnes(): void
	{
		$registry = new Registry();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->end();
		$tags = $registry->collection('tags');
		$tags->primaryKey('id')->field('id', 'int')->end()->field('tenant_id', 'int')->end();
		$through = $registry->collection('user_tag');
		$through->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$users->relation('tags', M2MRelation::class)->collection('tags')->innerKey('id')->outerKey('id')
			->through('user_tag')->innerKey('user_id')->outerKey('tag_id')->end()
			->persistencePlanner(RecordingRelationPersistencePlanner::class);

		$userA = RecordSnapshot::clean($users->getKey(1), ['id' => 1, 'tenant_id' => 10]);
		$tagOtherTenant = RecordSnapshot::clean($tags->getKey(2), ['id' => 2, 'tenant_id' => 20]);

		RecordingRelationPersistencePlanner::$effectsCallback = static fn (mixed $rel, RelationChange $change): iterable => [
			RowEffect::insert(
				RowTarget::unique($through, ['tenant_id' => 10, 'user_id' => 1, 'tag_id' => 2]),
				[
					'tenant_id' => $change->getOwner()->getValueRef('tenant_id'),
					'user_id' => $change->getOwner()->getValueRef('id'),
					'tag_id' => 2,
				],
			)->requireSameValue('tenant_id', $tagOtherTenant->getValueRef('tenant_id')),
		];

		try {
			(new FlushCompiler())->compile(new ChangeSet(
				[],
				[new ToManyRelationChange($userA, 'tags', [], [$tagOtherTenant], [], RelationLoadKnowledge::Unknown)],
				[$userA, $tagOtherTenant],
			));
			self::fail('Expected compile-time shared column mismatch.');
		} catch (RelationPersistenceException $exception) {
			self::assertStringContainsString("Conflicting values for shared field 'user_tag.tenant_id'", $exception->getMessage());
		}

		// When one endpoint tenant_id comes from an UPDATE-generated field or NEW record, the agreement is deferred.
		$newUser = RecordSnapshot::new($users, ['tenant_id' => null]);
		RecordingRelationPersistencePlanner::$effectsCallback = static fn (mixed $rel, RelationChange $change): iterable => [
			RowEffect::insert(
				RowTarget::unique($through, ['user_id' => $newUser->getValueRef('id'), 'tag_id' => 2]),
				[
					'tenant_id' => $newUser->getValueRef('tenant_id'),
					'user_id' => $newUser->getValueRef('id'),
					'tag_id' => 2,
				],
			)->requireSameValue('tenant_id', $tagOtherTenant->getValueRef('tenant_id')),
		];

		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[$newUser],
			[new ToManyRelationChange($newUser, 'tags', [], [$tagOtherTenant], [], RelationLoadKnowledge::Unknown)],
			[$newUser, $tagOtherTenant],
		));

		self::assertCount(2, $plan->getWrites());
		self::assertCount(1, $plan->getWrites()[1]->deferredValueAgreements);
		self::assertSame('tenant_id', $plan->getWrites()[1]->deferredValueAgreements[0]['field']);
	}

	public function testRejectsHardCyclesWhileAllowingConcreteAppAssignedMutualCycle(): void
	{
		$registry = new Registry();
		$nodes = $registry->collection('nodes')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('parent_id', 'int')->end();
		$nodes->belongsTo('parent', 'nodes')->innerKey('parent_id')->outerKey('id')->nullable(true);

		$a = RecordSnapshot::new($nodes, ['parent_id' => null]);
		$b = RecordSnapshot::new($nodes, ['parent_id' => null]);

		try {
			(new FlushCompiler())->compile(new ChangeSet(
				[$a, $b],
				[
					new ToOneRelationChange($a, 'parent', null, $b, RelationLoadKnowledge::Unknown),
					new ToOneRelationChange($b, 'parent', null, $a, RelationLoadKnowledge::Unknown),
				],
				[$a, $b],
			));
			self::fail('Expected generated-key cycle exception.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Circular unresolved generated-key dependency', $exception->getMessage());
		}

		// Concrete mutual cycle with app-assigned PKs compiles without error.
		$concreteNodes = (new Registry())->collection('nodes')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('parent_id', 'int')->end();
		$concreteNodes->belongsTo('parent', 'nodes')->innerKey('parent_id')->outerKey('id')->nullable(true);

		$cA = RecordSnapshot::new($concreteNodes, ['id' => 101, 'parent_id' => null]);
		$cB = RecordSnapshot::new($concreteNodes, ['id' => 102, 'parent_id' => null]);

		$concretePlan = (new FlushCompiler())->compile(new ChangeSet(
			[$cA, $cB],
			[
				new ToOneRelationChange($cA, 'parent', null, $cB, RelationLoadKnowledge::Unknown),
				new ToOneRelationChange($cB, 'parent', null, $cA, RelationLoadKnowledge::Unknown),
			],
			[$cA, $cB],
		));
		self::assertCount(2, $concretePlan->getWrites());

		// Explicit before/after cycle throws InvalidCommandException.
		$relRegistry2 = new Registry();
		$cards = $relRegistry2->collection('cards')->primaryKey('id')->field('id', 'int')->end()->field('name', 'string')->end();
		$cards->hasMany('links', 'cards')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$card1 = RecordSnapshot::clean($cards->getKey(1), ['id' => 1, 'name' => 'A']);
		$card2 = RecordSnapshot::clean($cards->getKey(2), ['id' => 2, 'name' => 'B']);
		RecordingRelationPersistencePlanner::$effectsCallback = static fn (): iterable => [
			RowEffect::update($card1, ['name' => 'A2'])->after($card2),
			RowEffect::update($card2, ['name' => 'B2'])->after($card1),
		];

		$this->expectException(InvalidCommandException::class);
		$this->expectExceptionMessage('cyclic ordering dependency');

		(new FlushCompiler())->compile(new ChangeSet(
			[],
			[new ToManyRelationChange($card1, 'links', [], [], [], RelationLoadKnowledge::Unknown)],
			[$card1, $card2],
		));
	}

	public function testOrdersBeforeAfterAndValueRefDependenciesAndMergesMultiSourceConditions(): void
	{
		$registry = new Registry();
		$cards = $registry->collection('cards')->primaryKey('id')->field('id', 'int')->end()->field('name', 'string')->end();
		$cards->hasMany('links', 'cards')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$sourceA = new CollectionFieldSource($cards);
		$sourceB = new CollectionFieldSource($cards);
		$card1 = RecordSnapshot::clean($cards->getKey(1), ['id' => 1, 'name' => 'A']);
		$card2 = RecordSnapshot::clean($cards->getKey(2), ['id' => 2, 'name' => 'B']);

		$c1 = $sourceA->field('name')->eq('A');
		$c2 = $sourceB->field('id')->eq(2);

		RecordingRelationPersistencePlanner::$effectsCallback = static fn (): iterable => [
			RowEffect::update($card2, ['name' => 'B2'], [$c1], fieldSource: $sourceA)->after($card1),
			RowEffect::update($card2, ['name' => 'B2'], [$c2], fieldSource: $sourceB),
			RowEffect::update($card1, ['name' => 'A2']),
		];

		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[],
			[new ToManyRelationChange($card1, 'links', [], [], [], RelationLoadKnowledge::Unknown)],
			[$card1, $card2],
		));

		self::assertCount(2, $plan->getWrites());
		self::assertSame($card1, $plan->getWrites()[0]->record);
		self::assertSame($card2, $plan->getWrites()[1]->record);
		self::assertCount(2, $plan->getWrites()[1]->conditions);
		self::assertSame($sourceA, $plan->getWrites()[1]->conditions[0]['fieldSource']);
		self::assertSame($sourceB, $plan->getWrites()[1]->conditions[1]['fieldSource']);
	}

	public function testCoalescesForwardAndInverseM2mAttachesSharingGeneratedJoinField(): void
	{
		$registry = new Registry();
		$tags = $registry->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(DatabaseGenerator::class, null, When::INSERT)->end();
		$through = $registry->collection('user_tag')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('tenant_id', 'int')->generator(DatabaseGenerator::class, null, When::INSERT)->end();
		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end()
			->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$tags->relation('users', M2MRelation::class)
			->collection('users')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('tag_id')
				->outerKey('user_id')
				->end()
			->persistencePlanner(RecordingRelationPersistencePlanner::class);

		$newUser = RecordSnapshot::new($users, []);
		$newTag = RecordSnapshot::new($tags, []);

		RecordingRelationPersistencePlanner::$effectsCallback = static function (mixed $rel, RelationChange $change) use ($through): iterable {
			if (! $change instanceof ToManyRelationChange) {
				return [];
			}

			$owner = $change->getOwner();
			$effects = [];
			foreach ($change->getAdded() as $target) {
				$userRef = $rel->getName() === 'tags' ? $owner : $target;
				$tagRef = $rel->getName() === 'tags' ? $target : $owner;
				$values = [
					'tenant_id' => $owner->getValueRef('tenant_id'),
					'user_id' => $userRef->getValueRef('id'),
					'tag_id' => $tagRef->getValueRef('id'),
				];
				$effects[] = RowEffect::insert(RowTarget::unique($through, $values), $values)
					->after($owner, $target)
					->requireSameValue('tenant_id', $target->getValueRef('tenant_id'));
			}

			return $effects;
		};

		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[$newUser, $newTag],
			[
				new ToManyRelationChange($newUser, 'tags', [], [$newTag], [], RelationLoadKnowledge::Unknown),
				new ToManyRelationChange($newTag, 'users', [], [$newUser], [], RelationLoadKnowledge::Unknown),
			],
			[$newUser, $newTag],
		));

		// User insert + Tag insert + 1 coalesced user_tag insert = 3 writes (not 4).
		self::assertCount(3, $plan->getWrites());
		$throughWrite = $plan->getWrites()[2];
		self::assertSame(RowEffectOperation::Insert, $throughWrite->operation);
		self::assertSame('user_tag', $throughWrite->collection->getName());
		self::assertCount(2, $throughWrite->deferredValueAgreements);

		// Mixed concrete (clean tag tenant_id=10) + generated (new user) also coalesces to 1 through insert.
		$cleanTag = RecordSnapshot::clean($tags->getKey(5), ['id' => 5, 'tenant_id' => 10]);
		$mixedPlan = (new FlushCompiler())->compile(new ChangeSet(
			[$newUser],
			[
				new ToManyRelationChange($newUser, 'tags', [], [$cleanTag], [], RelationLoadKnowledge::Unknown),
				new ToManyRelationChange($cleanTag, 'users', [], [$newUser], [], RelationLoadKnowledge::Unknown),
			],
			[$newUser, $cleanTag],
		));

		self::assertCount(2, $mixedPlan->getWrites());
		$mixedTenant = $mixedPlan->getWrites()[1]->values['tenant_id'];
		self::assertSame(10, $mixedTenant instanceof ValueRef ? $mixedTenant->resolve() : $mixedTenant);
		self::assertCount(1, $mixedPlan->getWrites()[1]->deferredValueAgreements);
		self::assertSame('tenant_id', $mixedPlan->getWrites()[1]->deferredValueAgreements[0]['field']);
	}

	public function testRejectsMergingIndependentlyGuardedOptionalDeletesWhileAllowingIdenticalTupleGuards(): void
	{
		[$users, $tags, $through] = $this->m2mSurrogateRegistry();
		$user = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$tag = RecordSnapshot::clean($tags->getKey(2), ['id' => 2]);
		$pivot = RecordSnapshot::clean($through->getKey(50), ['id' => 50, 'user_id' => 1, 'tag_id' => 2, 'role' => 'member']);

		// Forward + inverse M2M detach of a tracked pivot produces identical tuple guards and coalesces cleanly.
		$coalesced = (new FlushCompiler())->compile(new ChangeSet(
			[],
			[
				new ToManyRelationChange($user, 'tags', [], [], [$tag], RelationLoadKnowledge::Unknown),
				new ToManyRelationChange($tag, 'users', [], [], [$user], RelationLoadKnowledge::Unknown),
			],
			[$user, $tag, $pivot],
		));
		self::assertCount(1, $coalesced->getWrites());
		self::assertCount(2, $coalesced->getWrites()[0]->conditions);

		// Two independently guarded zeroOrOne() deletes must NOT collapse into one AND-ed conditional delete.
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('status', 'string')->end();
		$owners = $registry->collection('users')->primaryKey('id')->field('id', 'int')->end();
		$owners->hasMany('posts', 'posts')->persistencePlanner(RecordingRelationPersistencePlanner::class);

		$owner = RecordSnapshot::clean($owners->getKey(1), ['id' => 1]);
		$post = RecordSnapshot::clean($posts->getKey(5), ['id' => 5, 'status' => 'draft']);
		$postFieldSource = new CollectionFieldSource($posts);

		RecordingRelationPersistencePlanner::$effectsCallback = static fn (): iterable => [
			RowEffect::delete($post, [x()->eq($postFieldSource->field('status'), 'draft')], ExpectedAffectedRows::zeroOrOne(), $postFieldSource),
			RowEffect::delete($post, [x()->eq($postFieldSource->field('status'), 'archived')], ExpectedAffectedRows::zeroOrOne(), $postFieldSource),
		];

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('cannot merge independently guarded optional effects');

		(new FlushCompiler())->compile(new ChangeSet(
			[],
			[new ToManyRelationChange($owner, 'posts', [], [], [], RelationLoadKnowledge::Unknown)],
			[$owner, $post],
		));
	}

	public function testUnboundUniqueUpdatePreservesNonPkAddressEditsAndRejectsPkEdit(): void
	{
		$registry = new Registry();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('email', 'string')->end();
		$users->hasMany('posts', 'users')->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$actor = RecordSnapshot::clean($users->getKey(1), ['id' => 1, 'email' => 'admin@example.test']);

		RecordingRelationPersistencePlanner::$effectsCallback = static fn (): iterable => [
			RowEffect::update(RowTarget::unique($users, ['email' => 'old@example.test']), ['email' => 'new@example.test']),
		];

		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[],
			[new ToManyRelationChange($actor, 'posts', [], [], [], RelationLoadKnowledge::Unknown)],
			[$actor],
		));

		self::assertCount(1, $plan->getWrites());
		self::assertSame(['email' => 'old@example.test'], $plan->getWrites()[0]->uniqueIdentity);
		self::assertSame(['email' => 'new@example.test'], $plan->getWrites()[0]->values);

		RecordingRelationPersistencePlanner::$effectsCallback = static fn (): iterable => [
			RowEffect::update(RowTarget::unique($users, ['email' => 'old@example.test']), ['id' => 99]),
		];

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("Cannot edit primary key field 'users.id' on existing record");

		(new FlushCompiler())->compile(new ChangeSet(
			[],
			[new ToManyRelationChange($actor, 'posts', [], [], [], RelationLoadKnowledge::Unknown)],
			[$actor],
		));
	}

	public function testSelfReferencingKeyUpdateWithStagedLiteralCompilesWhileGeneratedUpdateThrows(): void
	{
		$registry = new Registry();
		$nodes = $registry->collection('nodes')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->end()
			->field('parent_code', 'string')->nullable(true)->end();
		$nodes->belongsTo('parent', 'nodes')->innerKey('parent_code')->outerKey('code')->nullable(true);

		$node = new RecordSnapshot(
			$nodes,
			$nodes->getKey(1),
			$nodes->getKey(1)->getHash(),
			RecordLifecycle::DIRTY,
			['id' => 1, 'code' => 'old', 'parent_code' => null],
			['id' => 1, 'code' => 'new', 'parent_code' => null],
		);

		$plan = (new FlushCompiler())->compile(new ChangeSet(
			[$node],
			[new ToOneRelationChange($node, 'parent', null, $node, RelationLoadKnowledge::Unknown)],
			[$node],
		));

		self::assertCount(1, $plan->getWrites());
		self::assertSame('new', $plan->getWrites()[0]->values['code']);
		self::assertSame('code', $plan->getWrites()[0]->values['parent_code']->getField());

		// When code is generated on UPDATE, self-referencing remains a true unresolved dependency cycle.
		$genRegistry = new Registry();
		$genNodes = $genRegistry->collection('nodes')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->generator(DatabaseGenerator::class, null, When::UPDATE)->end()
			->field('parent_code', 'string')->nullable(true)->end();
		$genNodes->belongsTo('parent', 'nodes')->innerKey('parent_code')->outerKey('code')->nullable(true);

		$genNode = RecordSnapshot::clean($genNodes->getKey(1), ['id' => 1, 'code' => 'old', 'parent_code' => null]);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('Circular unresolved key dependency');

		(new FlushCompiler())->compile(new ChangeSet(
			[],
			[new ToOneRelationChange($genNode, 'parent', null, $genNode, RelationLoadKnowledge::Unknown)],
			[$genNode],
		));
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function hasManyRegistry(): array
	{
		$registry = new Registry();
		$posts = $registry->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->nullable(true)->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);

		return [$users, $posts];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function m2mSurrogateRegistry(): array
	{
		$registry = new Registry();
		$tags = $registry->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('label', 'string')->end();
		$through = $registry->collection('user_tag')
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->field('role', 'string')->end();
		$users = $registry->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		$tags->relation('users', M2MRelation::class)
			->collection('users')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('tag_id')
				->outerKey('user_id')
				->end();

		return [$users, $tags, $through];
	}
}
