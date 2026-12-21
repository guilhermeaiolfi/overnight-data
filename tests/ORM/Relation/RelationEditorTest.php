<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\InvalidPrimaryKeyException;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\RelationDiff;
use ON\Data\ORM\Relation\RelationEditor;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Session;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class RelationEditorTest extends TestCase
{
	use OrmFixture;

	public function testResolvesOwnersFromTrackedDtoRecordStagedIntentsAndFlatDto(): void
	{
		[$users, $posts, $profiles] = $this->schemaSet();
		$userSchema = $this->userSchemaForCollection($users);
		$session = new Session(new RecordingCommandExecutor());

		$trackedUser = $session->identify($users, 1);
		$managedRecord = RecordState::clean($users->getKey(2), ['id' => 2, 'name' => 'Two']);
		$session->getRecords()->add($managedRecord);

		$stagedCreate = $this->representation(['name' => 'Created']);
		$session->create($stagedCreate, $userSchema);

		$stagedUpdate = $this->representation(['id' => 3, 'name' => 'Updated']);
		$session->update($stagedUpdate, $userSchema);

		$profile = RecordState::clean($profiles->getKey(4), ['id' => 4, 'user_id' => 4]);
		$flatOwner = RecordState::clean($users->getKey(4), ['id' => 4, 'name' => 'Flat']);
		$session->getRecords()->add($profile);
		$session->getRecords()->add($flatOwner);
		$flatDto = $this->representation(['id' => 4, 'name' => 'Flat', 'profileLabel' => 'Label']);
		$flatQuery = new SelectQuery($users);
		$flatQuery->select($flatQuery->id, $flatQuery->name, $flatQuery->profile->label->as('profileLabel'));
		$flatSchema = $flatQuery->projection();
		$session->adopt($flatDto, RepresentationState::fromRecords($flatSchema, [
			'' => $flatOwner,
			'profile' => $profile,
		]));

		self::assertInstanceOf(RelationEditor::class, $session->relation($trackedUser, 'posts'));
		self::assertInstanceOf(RelationEditor::class, $session->relation($managedRecord, 'posts'));
		self::assertInstanceOf(RelationEditor::class, $session->relation($stagedCreate, 'posts'));
		self::assertInstanceOf(RelationEditor::class, $session->relation($stagedUpdate, 'posts'));
		self::assertInstanceOf(RelationEditor::class, $session->relation($flatDto, 'posts'));

		$session->relation($flatDto, 'posts')->attach($session->identify($posts, 10));
		$diff = $session->relation($flatOwner, 'posts')->diff();
		self::assertCount(1, $diff->getAdded());
		self::assertSame($posts->getKey(10)->getHash(), $diff->getAdded()[0]->getKey()?->getHash());
	}

	public function testInvalidRelationRestoresTheStagedOwnerIntent(): void
	{
		[$users] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$draft = $this->representation(['name' => 'Draft']);
		$builder = $session->create($draft, $this->userSchemaForCollection($users));
		$intents = $session->getContext()->getIntents();

		try {
			$session->relation($builder, 'nonexistent');
			self::fail('Expected the invalid relation to be rejected.');
		} catch (StateException $exception) {
			self::assertStringContainsString("has no relation 'nonexistent'", $exception->getMessage());
		}

		self::assertTrue($intents->has($draft));
		self::assertFalse($session->getRepresentations()->has($draft));
		self::assertSame([], $session->getRecords()->getAll());

		$session->relation($builder, 'posts');

		self::assertFalse($intents->has($draft));
		self::assertTrue($session->getRepresentations()->has($draft));
		self::assertCount(1, $session->getRecords()->getAll());
	}

	public function testBuilderMustReferToTheCurrentIntentInThisSession(): void
	{
		[$users, $posts] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$otherSession = new Session(new RecordingCommandExecutor());
		$draft = $this->representation(['name' => 'Draft']);
		$schema = $this->userSchemaForCollection($users);
		$foreign = $otherSession->create($draft, $schema);
		$original = $session->create($draft, $schema);
		$session->relation($original, 'posts');
		$session->clear();
		$current = $session->create($draft, $schema);
		$post = $session->identify($posts, 10);
		$editor = $session->relation($post, 'author');

		foreach ([$foreign, $original] as $invalid) {
			try {
				$session->relation($invalid, 'posts');
				self::fail('Expected an invalid owner builder to be rejected.');
			} catch (SyncException $exception) {
				self::assertStringContainsString('current write intent in this session', $exception->getMessage());
			}

			try {
				$editor->set($invalid);
				self::fail('Expected an invalid target builder to be rejected.');
			} catch (SyncException $exception) {
				self::assertStringContainsString('current write intent in this session', $exception->getMessage());
			}
		}

		self::assertFalse($session->getRepresentations()->has($draft));
		self::assertTrue($editor->diff()->isEmpty());
		$editor->set($current);
		self::assertSame([$session->getRepresentations()->get($draft)?->getSingleRecord()], $editor->diff()->getAdded());
	}

	public function testUpdateBuildersCanBeUsedAsOwnerAndTargetAfterSync(): void
	{
		[$users, $posts] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$user = $session->update(['id' => 1, 'name' => 'Updated owner'], $users);
		$post = $session->update(['id' => 10, 'title' => 'Updated target'], $posts);
		$session->sync();

		$editor = $session->relation($user, 'posts')->attach($post);
		$record = $session->getRecords()->get($posts->getKey(10));
		self::assertNotNull($record);
		self::assertSame('Updated target', $record->getValue('title'));
		self::assertSame([$record], $editor->diff()->getAdded());
	}

	public function testRemovedOwnerRetainsItsPendingIntent(): void
	{
		[$users] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$owner = $session->identify($users, 1);
		$session->remove($owner);
		$session->update($owner);

		try {
			$session->relation($owner, 'posts');
			self::fail('Expected the removed owner to be rejected.');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for removal', $exception->getMessage());
		}

		self::assertTrue($session->getContext()->getIntents()->has($owner));
		self::assertTrue($session->getRecords()->getByKey($users->getKey(1))?->isRemoved());
	}

	public function testRejectsInvalidOwners(): void
	{
		[$users] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());

		try {
			$session->relation(new stdClass(), 'posts');
			self::fail('Expected untracked DTO to be rejected.');
		} catch (SyncException) {
		}

		try {
			$session->relation(RecordState::new($users, ['name' => 'Unmanaged']), 'posts');
			self::fail('Expected unmanaged RecordState to be rejected.');
		} catch (StateException) {
		}

		$removed = $session->identify($users, 1);
		$session->remove($removed);

		try {
			$session->relation($removed, 'posts');
			self::fail('Expected removed owner to be rejected.');
		} catch (StateException $exception) {
			self::assertStringContainsString('marked for removal', $exception->getMessage());
		}

		$active = $session->identify($users, 2);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("has no relation 'missing'");
		$session->relation($active, 'missing');
	}

	public function testRejectsMutationOnPreviouslyCreatedEditorAfterOwnerRemoval(): void
	{
		[$users, $posts] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$user = $session->identify($users, 1);
		$editor = $session->relation($user, 'posts');

		$session->remove($user);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('marked for removal');

		$editor->attach($session->identify($posts, 5));
	}

	public function testEnforcesCardinalityOnEditorMethods(): void
	{
		[$users, $posts] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$user = $session->identify($users, 1);
		$post = $session->identify($posts, 5);

		foreach (['attach', 'detach'] as $method) {
			try {
				$session->relation($user, 'profile')->{$method}(1);
				self::fail("Expected {$method}() on to-one relation to throw.");
			} catch (StateException $exception) {
				self::assertStringContainsString("Cannot call {$method}() on to-one relation", $exception->getMessage());
			}
		}

		try {
			$session->relation($user, 'profile')->replace([1]);
			self::fail('Expected replace() on to-one relation to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Cannot call replace() on to-one relation', $exception->getMessage());
		}

		try {
			$session->relation($user, 'posts')->set(1);
			self::fail('Expected set() on to-many relation to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Cannot call set() on to-many relation', $exception->getMessage());
		}

		try {
			$session->relation($user, 'posts')->clear();
			self::fail('Expected clear() on to-many relation to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Cannot call clear() on to-many relation', $exception->getMessage());
		}

		try {
			$session->relation($post, 'author')->attach($user);
			self::fail('Expected attach() on belongs-to relation to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('Cannot call attach() on to-one relation', $exception->getMessage());
		}
	}

	public function testSupportsAllValidTargetFormsIncludingStagedCreatedAndFlatDtos(): void
	{
		[$users, $posts, $profiles, $tags] = $this->schemaSet();
		$compositeDefs = new Definitions();
		$compositeDefs->collection('memberships')
			->primaryKey('tenant_id', 'member_id')
			->field('tenant_id', 'int')->end()
			->field('member_id', 'int')->end()
			->field('owner_tenant_id', 'int')->end()
			->field('owner_user_id', 'int')->end();
		$compositeDefs->collection('owners')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->hasMany('memberships', 'memberships')
				->innerKey(['tenant_id', 'user_id'])
				->outerKey(['owner_tenant_id', 'owner_user_id'])
				->end();
		$compositeRegistry = $compositeDefs->build();
		$memberships = $compositeRegistry->getCollection('memberships');
		$owners = $compositeRegistry->getCollection('owners');

		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$user = $session->identify($users, 1);
		$owner = $session->identify($owners, ['tenant_id' => 7, 'user_id' => 1]);

		$recordTarget = RecordState::clean($posts->getKey(10), ['id' => 10, 'title' => 'Record', 'user_id' => null]);
		$session->getRecords()->add($recordTarget);

		$trackedDto = $session->identify($posts, 11);

		$stagedCreateDto = $this->representation(['title' => 'Created Post']);
		$postQuery = new SelectQuery($posts);
		$session->create($stagedCreateDto, $postQuery->select($postQuery->title)->projection());

		$flatTargetRecord = RecordState::clean($posts->getKey(12), ['id' => 12, 'title' => 'Flat Post']);
		$session->getRecords()->add($flatTargetRecord);
		$flatProfile = RecordState::clean($users->getKey(99), ['id' => 99, 'name' => 'Author']);
		$session->getRecords()->add($flatProfile);
		$flatDto = $this->representation(['id' => 12, 'title' => 'Flat Post', 'authorName' => 'Author']);
		$flatPostQuery = new SelectQuery($posts);
		$flatPostSchema = $flatPostQuery->select($flatPostQuery->id, $flatPostQuery->title, $flatPostQuery->author->name->as('authorName'))->projection();
		$session->adopt($flatDto, RepresentationState::fromRecords($flatPostSchema, [
			'' => $flatTargetRecord,
			'author' => $flatProfile,
		]));

		$keyTarget = $posts->getKey(13);

		$session->relation($user, 'posts')
			->attach($recordTarget)
			->attach($trackedDto)
			->attach($stagedCreateDto)
			->attach($flatDto)
			->attach($keyTarget)
			->attach(14)
			->attach(['id' => 15]);

		$tagStringKey = $tags->getKey('orm');
		$session->relation($user, 'tags')->attach('php')->attach($tagStringKey);

		$session->relation($owner, 'memberships')->attach(['tenant_id' => 7, 'member_id' => 88]);

		self::assertTrue($session->getRepresentations()->has($stagedCreateDto));
		self::assertFalse($session->getContext()->getIntents()->has($stagedCreateDto));
		self::assertCount(7, $session->relation($user, 'posts')->diff()->getAdded());
		self::assertCount(2, $session->relation($user, 'tags')->diff()->getAdded());
		self::assertCount(1, $session->relation($owner, 'memberships')->diff()->getAdded());
		self::assertNotNull($session->getRecords()->get($posts->getKey(14)));
		self::assertNotNull($session->getRecords()->get($posts->getKey(15)));
		self::assertNotNull($session->getRecords()->get($tags->getKey('php')));
		self::assertNotNull($session->getRecords()->get($tags->getKey('orm')));
		self::assertNotNull($session->getRecords()->get($memberships->getKey(['tenant_id' => 7, 'member_id' => 88])));
	}

	public function testRejectsInvalidTargetsAndRollsBackAtomically(): void
	{
		[$users, $posts, $profiles] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$userRecord = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Owner']);
		$session->getRecords()->add($userRecord);
		$post10 = RecordState::clean($posts->getKey(10), ['id' => 10, 'title' => 'Keep', 'user_id' => 1]);
		$post20 = RecordState::clean($posts->getKey(20), ['id' => 20, 'title' => 'Valid']);
		$session->getRecords()->add($post10);
		$session->getRecords()->add($post20);
		$fullPosts = ToManyRelationState::full($userRecord, 'posts', [$post10]);
		$session->getRelations()->add($fullPosts);

		$wrongProfile = $session->identify($profiles, 5);
		$wrongRecord = RecordState::clean($profiles->getKey(6), ['id' => 6, 'label' => 'P']);
		$session->getRecords()->add($wrongRecord);
		$unmanagedRecord = RecordState::new($posts, ['title' => 'Unmanaged']);

		try {
			$session->relation($userRecord, 'posts')->attach(new stdClass());
			self::fail('Expected untracked target DTO to fail.');
		} catch (SyncException) {
		}
		self::assertSame([$post10], $fullPosts->getItems());

		try {
			$session->relation($userRecord, 'posts')->attach($unmanagedRecord);
			self::fail('Expected unmanaged target RecordState to fail.');
		} catch (StateException) {
		}

		try {
			$session->relation($userRecord, 'posts')->replace([$post20, $wrongProfile]);
			self::fail('Expected wrong-collection DTO to fail.');
		} catch (StateException $exception) {
			self::assertStringContainsString("expects targets from collection 'posts', got 'profiles'", $exception->getMessage());
		}
		self::assertSame([$post10], $fullPosts->getItems());
		self::assertSame([], $fullPosts->getAdded());
		self::assertSame([], $fullPosts->getRemoved());

		try {
			$session->relation($userRecord, 'posts')->replace([$post20, $wrongRecord]);
			self::fail('Expected wrong-collection RecordState to fail.');
		} catch (StateException $exception) {
			self::assertStringContainsString("expects targets from collection 'posts', got 'profiles'", $exception->getMessage());
		}
		self::assertSame([$post10], $fullPosts->getItems());
		self::assertFalse($fullPosts->hasChanges());

		try {
			$session->relation($userRecord, 'posts')->replace([$post20, $profiles->getKey(7)]);
			self::fail('Expected wrong-collection Key to fail.');
		} catch (InvalidPrimaryKeyException) {
		}
		self::assertSame([$post10], $fullPosts->getItems());
		self::assertFalse($fullPosts->hasChanges());
	}

	public function testFailedReplaceRestoresTheStagedTargetIntent(): void
	{
		[$users, $posts, $profiles] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$owner = $session->identify($users, 1);
		$ownerRecord = $session->getRecords()->get($users->getKey(1));
		self::assertNotNull($ownerRecord);
		$session->getRelations()->add(ToManyRelationState::full($ownerRecord, 'posts'));
		$wrongTarget = $session->identify($profiles, 5);
		$draft = $this->representation(['title' => 'Original title']);
		$secondDraft = $this->representation(['title' => 'Second draft']);
		$query = new SelectQuery($posts);
		$schema = $query->select($query->title)->projection();
		$builder = $session->create($draft, $schema);
		$secondBuilder = $session->create($secondDraft, $schema);
		$editor = $session->relation($owner, 'posts');

		try {
			$editor->replace([$builder, $secondBuilder, $wrongTarget]);
			self::fail('Expected the wrong target collection to be rejected.');
		} catch (StateException $exception) {
			self::assertStringContainsString("expects targets from collection 'posts'", $exception->getMessage());
		}

		self::assertSame([], $editor->diff()->getAdded());
		foreach ([$draft, $secondDraft] as $target) {
			self::assertFalse($session->getRepresentations()->has($target));
			self::assertTrue($session->getContext()->getIntents()->has($target));
		}
		$draft->title = 'Corrected title';
		$editor->replace([$builder, $secondBuilder]);
		self::assertCount(2, $editor->diff()->getAdded());
		self::assertSame('Corrected title', $editor->diff()->getAdded()[0]->getValue('title'));
		self::assertSame('Second draft', $editor->diff()->getAdded()[1]->getValue('title'));
	}

	public function testRemovedTargetSemanticsAcrossAttachSetAndDetach(): void
	{
		[$users, $posts] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$user = $session->identify($users, 1);

		$removedByDto = $session->identify($posts, 10);
		$session->remove($removedByDto);
		$removedByRecord = RecordState::clean($posts->getKey(11), ['id' => 11, 'title' => 'Drop']);
		$session->getRecords()->add($removedByRecord);
		$removedByRecord->markRemoved();

		$fullNewUser = $this->representation(['name' => 'New User']);
		$session->create($fullNewUser, $this->userSchemaForCollection($users));

		foreach ([$removedByDto, $removedByRecord, 10] as $removedTarget) {
			try {
				$session->relation($user, 'posts')->attach($removedTarget);
				self::fail('Expected removed target to fail attach.');
			} catch (StateException $exception) {
				self::assertStringContainsString('removed', $exception->getMessage());
			}

			try {
				$session->relation($fullNewUser, 'posts')->replace([$removedTarget]);
				self::fail('Expected removed target to fail replace.');
			} catch (StateException $exception) {
				self::assertStringContainsString('removed', $exception->getMessage());
			}
		}

		// BelongsTo::set rejects removed target too (DTO, RecordState, and key).
		$post12 = $session->identify($posts, 12);
		$removedUser = $session->identify($users, 99);
		$session->remove($removedUser);
		$removedUserRecord = RecordState::clean($users->getKey(98), ['id' => 98, 'name' => 'Removed']);
		$session->getRecords()->add($removedUserRecord);
		$removedUserRecord->markRemoved();

		foreach ([$removedUser, $removedUserRecord, 99] as $removedAuthor) {
			try {
				$session->relation($post12, 'author')->set($removedAuthor);
				self::fail('Expected removed BelongsTo target to fail set.');
			} catch (StateException) {
			}
		}

		// Detaching a removed target (by DTO, RecordState, and key) succeeds without error.
		$session->relation($user, 'posts')
			->detach($removedByDto)
			->detach($removedByRecord)
			->detach(10)
			->detach(11);

		self::assertCount(2, $session->relation($user, 'posts')->diff()->getRemoved());
	}

	public function testReplaceSemanticsOnExistingAndNewOwnersWithAtomicRollback(): void
	{
		[$users, $posts] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$existing = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Existing']);
		$session->getRecords()->add($existing);

		try {
			$session->relation($existing, 'posts')->replace([5]);
			self::fail('Expected replace on unloaded existing relation to fail.');
		} catch (StateException $exception) {
			self::assertStringContainsString('not fully loaded', $exception->getMessage());
		}

		$post5 = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Five', 'user_id' => 1]);
		$session->getRecords()->add($post5);
		$partial = ToManyRelationState::partial($existing, 'posts', [$post5]);
		$session->getRelations()->add($partial);

		try {
			$session->relation($existing, 'posts')->replace([]);
			self::fail('Expected replace on partially loaded existing relation to fail.');
		} catch (StateException $exception) {
			self::assertStringContainsString('not fully loaded', $exception->getMessage());
		}
		self::assertSame([$post5], $partial->getItems());
		self::assertFalse($partial->hasChanges());

		$ownerFull = RecordState::clean($users->getKey(2), ['id' => 2, 'name' => 'Full']);
		$session->getRecords()->add($ownerFull);
		$post6 = RecordState::clean($posts->getKey(6), ['id' => 6, 'title' => 'Six', 'user_id' => 2]);
		$post7 = RecordState::clean($posts->getKey(7), ['id' => 7, 'title' => 'Seven', 'user_id' => 2]);
		$post8 = RecordState::clean($posts->getKey(8), ['id' => 8, 'title' => 'Eight', 'user_id' => null]);
		$session->getRecords()->add($post6);
		$session->getRecords()->add($post7);
		$session->getRecords()->add($post8);
		$session->getRelations()->add(ToManyRelationState::full($ownerFull, 'posts', [$post6, $post7]));

		$session->relation($ownerFull, 'posts')->replace([$post7, $post8]);
		$diff = $session->relation($ownerFull, 'posts')->diff();
		self::assertSame([$post8], $diff->getAdded());
		self::assertSame([$post6], $diff->getRemoved());
		self::assertFalse($diff->isCleared());

		// Brand-new owner starts with an empty fully loaded baseline.
		$post9 = RecordState::clean($posts->getKey(9), ['id' => 9, 'title' => 'Nine', 'user_id' => null]);
		$session->getRecords()->add($post9);
		$newUser = $this->representation(['name' => 'Brand New']);
		$session->create($newUser, $this->userSchemaForCollection($users));
		$session->relation($newUser, 'posts')->replace([$post9]);
		$newDiff = $session->relation($newUser, 'posts')->diff();
		self::assertSame([$post9], $newDiff->getAdded());
		self::assertSame([], $newDiff->getRemoved());

		try {
			$session->relation($newUser, 'posts')->detach(999);
			self::fail('Expected detaching an unknown member on a new owner to fail.');
		} catch (StateException $exception) {
			self::assertStringContainsString('unknown target', $exception->getMessage());
		}
		self::assertSame([$post9], $session->relation($newUser, 'posts')->diff()->getAdded());
	}

	public function testHasOneAndBelongsToBaselineAndDiffSemantics(): void
	{
		[$users, $posts, $profiles] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());

		// Existing owner with unloaded HasOne rejects set/clear atomically.
		$unloadedOwner = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Unloaded']);
		$session->getRecords()->add($unloadedOwner);

		try {
			$session->relation($unloadedOwner, 'profile')->set(10);
			self::fail('Expected HasOne set on unloaded existing owner to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('known baseline', $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($unloadedOwner, 'profile'));

		try {
			$session->relation($unloadedOwner, 'profile')->clear();
			self::fail('Expected HasOne clear on unloaded existing owner to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('known baseline', $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->has($unloadedOwner, 'profile'));

		// Loaded HasOne swap produces added=[B], removed=[A], isCleared=false.
		$loadedOwner = RecordState::clean($users->getKey(2), ['id' => 2, 'name' => 'Loaded']);
		$profileA = RecordState::clean($profiles->getKey(10), ['id' => 10, 'label' => 'A', 'user_id' => 2]);
		$profileB = RecordState::clean($profiles->getKey(11), ['id' => 11, 'label' => 'B', 'user_id' => null]);
		$session->getRecords()->add($loadedOwner);
		$session->getRecords()->add($profileA);
		$session->getRecords()->add($profileB);
		$session->getRelations()->add(ToOneRelationState::known($loadedOwner, 'profile', $profileA));

		$session->relation($loadedOwner, 'profile')->set($profileB);
		$swapDiff = $session->relation($loadedOwner, 'profile')->diff();
		self::assertSame([$profileB], $swapDiff->getAdded());
		self::assertSame([$profileA], $swapDiff->getRemoved());
		self::assertFalse($swapDiff->isCleared());
		self::assertTrue($swapDiff->hasChanges());

		// Loaded HasOne clear produces added=[], removed=[A], isCleared=true.
		$session->relation($loadedOwner, 'profile')->clear();
		$clearKnownDiff = $session->relation($loadedOwner, 'profile')->diff();
		self::assertSame([], $clearKnownDiff->getAdded());
		self::assertSame([$profileA], $clearKnownDiff->getRemoved());
		self::assertTrue($clearKnownDiff->isCleared());
		self::assertTrue($clearKnownDiff->hasChanges());

		// Unloaded BelongsTo supports set() and clear(), reporting isCleared() on clear.
		$post = $session->identify($posts, 5);
		$session->relation($post, 'author')->clear();
		$clearUnknownDiff = $session->relation($post, 'author')->diff();
		self::assertSame([], $clearUnknownDiff->getAdded());
		self::assertSame([], $clearUnknownDiff->getRemoved());
		self::assertTrue($clearUnknownDiff->isCleared());
		self::assertTrue($clearUnknownDiff->hasChanges());
		self::assertFalse($clearUnknownDiff->isEmpty());
	}

	public function testDetachUnknownMemberOnFullyLoadedHasManyAndManyToManyRollsBack(): void
	{
		[$users, $posts] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Owner']);
		$post5 = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Known', 'user_id' => 1]);
		$session->getRecords()->add($owner);
		$session->getRecords()->add($post5);
		$session->getRelations()->add(ToManyRelationState::full($owner, 'posts', [$post5]));
		$session->getRelations()->add(ToManyRelationState::full($owner, 'tags'));

		try {
			$session->relation($owner, 'posts')->detach(999);
			self::fail('Expected unknown HasMany detach to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('unknown target', $exception->getMessage());
		}
		self::assertSame([$post5], $session->getRelations()->get($owner, 'posts')?->getItems());
		self::assertFalse($session->relation($owner, 'posts')->diff()->hasChanges());
		self::assertNull($session->getRecords()->get($posts->getKey(999)));

		try {
			$session->relation($owner, 'tags')->detach('unknown');
			self::fail('Expected unknown M2M detach to throw.');
		} catch (StateException $exception) {
			self::assertStringContainsString('unknown target', $exception->getMessage());
		}
		self::assertFalse($session->getRelations()->get($owner, 'tags')?->hasChanges() ?? true);
	}

	public function testDiffWithoutExistingRelationStateReturnsEmptyAndDoesNotCreateStoreEntry(): void
	{
		[$users] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Owner']);
		$session->getRecords()->add($owner);

		$diff = $session->relation($owner, 'posts')->diff();

		self::assertInstanceOf(RelationDiff::class, $diff);
		self::assertSame([], $diff->getAdded());
		self::assertSame([], $diff->getRemoved());
		self::assertFalse($diff->isCleared());
		self::assertFalse($diff->hasChanges());
		self::assertTrue($diff->isEmpty());
		self::assertFalse($session->getRelations()->has($owner, 'posts'));
	}

	public function testIdentifySupportsScalarPrimaryKeyShorthandAndRejectsScalarForCompositeKey(): void
	{
		[$users, $posts] = $this->schemaSet();
		$memberships = $this->membershipsCollection($users->getRegistry());
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);

		$user = $session->identify($users, 1);
		$post = $session->identify($posts, 10);

		self::assertSame(1, $user->id);
		self::assertSame(10, $post->id);

		$session->relation($user, 'posts')->attach($post);
		$session->flush();

		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		self::assertInstanceOf(UpdateCommand::class, $command);
		self::assertSame(['id' => 10], $command->getIdentity());
		self::assertSame(['user_id' => 1], $command->getChanges());

		$this->expectException(InvalidPrimaryKeyException::class);
		$session->identify($memberships, 1);
	}

	public function testMutatingTrackedDtoRelationPropertiesDoesNotImplicitlySyncOrPersistRelations(): void
	{
		[$users, $posts, $profiles] = $this->schemaSet();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$userRecord = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Alice']);
		$postRecord = RecordState::clean($posts->getKey(10), ['id' => 10, 'title' => 'First', 'user_id' => 1]);
		$otherPostRecord = RecordState::clean($posts->getKey(11), ['id' => 11, 'title' => 'Second', 'user_id' => null]);
		$profileRecord = RecordState::clean($profiles->getKey(20), ['id' => 20, 'label' => 'Main', 'user_id' => 1]);
		$session->getRecords()->add($userRecord);
		$session->getRecords()->add($postRecord);
		$session->getRecords()->add($otherPostRecord);
		$session->getRecords()->add($profileRecord);

		$postDto = $this->representation(['id' => 10, 'title' => 'First', 'user_id' => 1]);
		$otherPostDto = $this->representation(['id' => 11, 'title' => 'Second', 'user_id' => null]);
		$profileDto = $this->representation(['id' => 20, 'label' => 'Main', 'user_id' => 1]);
		$userDto = $this->representation(['id' => 1, 'name' => 'Alice', 'posts' => [$postDto], 'profile' => $profileDto]);

		$schema = $this->userSchemaWithId();
		$schema->addRelation(new RepresentationRelationSchema('posts', $users, 'posts', $this->postSchemaWithId(), false));
		$schema->addRelation(new RepresentationRelationSchema('profile', $users, 'profile', $this->profileSchema()));

		$this->adoptWithRecord($session, $userDto, $schema, $userRecord);
		$this->adoptWithRecord($session, $postDto, $this->postSchemaWithId(), $postRecord);
		$this->adoptWithRecord($session, $otherPostDto, $this->postSchemaWithId(), $otherPostRecord);
		$this->adoptWithRecord($session, $profileDto, $this->profileSchema(), $profileRecord);
		$session->getRelations()->add(ToManyRelationState::full($userRecord, 'posts', [$postRecord]));
		$session->getRelations()->add(ToOneRelationState::known($userRecord, 'profile', $profileRecord));

		// Mutating DTO properties directly does NOT modify relation state or trigger writes.
		$userDto->posts = [$otherPostDto, $this->representation(['title' => 'Untracked'])];
		$userDto->profile = null;
		$userDto->name = 'Alice Renamed';

		$syncResult = $session->sync($userDto);
		self::assertSame([], $syncResult->getRelationChanges());

		$session->flush();

		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		self::assertInstanceOf(UpdateCommand::class, $command);
		self::assertSame($users, $command->getCollection());
		self::assertSame(['name' => 'Alice Renamed'], $command->getChanges());
		self::assertSame([$postRecord], $session->getRelations()->get($userRecord, 'posts')?->getItems());
		self::assertSame($profileRecord, $session->getRelations()->get($userRecord, 'profile')?->getTarget());
	}

	public function testReplaceWithDuplicateRawKeysSharesOneRecordState(): void
	{
		[$users, $posts] = $this->schemaSet();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::new($users, ['name' => 'Owner']);
		$session->getRecords()->add($owner);

		$session->relation($owner, 'posts')->replace([10, 10]);

		$relation = $session->getRelations()->get($owner, 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $relation);
		self::assertCount(1, $relation->getItems());
		$record = $session->getRecords()->getByKey($posts->getKey(10));
		self::assertInstanceOf(RecordState::class, $record);
		self::assertSame([$record], $relation->getItems());
	}

	public function testFailedHasOneSetAndWrongCollectionIntentLeaveNoOrphansAndPreservePendingIntent(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$profiles = $definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->end();
		$users->hasOne('profile', 'profiles')
			->innerKey('id')
			->outerKey('user_id')
			->nullable(false)
			->exclusive(false);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$profiles = $registry->getCollection('profiles');

		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Owner']);
		$session->getRecords()->add($owner);

		// Setting a raw key on an unloaded existing HasOne relation fails baseline validation before committing key 10.
		try {
			$session->relation($owner, 'profile')->set(10);
			self::fail('Expected unloaded HasOne validation to fail.');
		} catch (StateException $exception) {
			self::assertStringContainsString('requires a known baseline', $exception->getMessage());
		}

		self::assertNull($session->getRecords()->getByKey($profiles->getKey(10)));
		self::assertNull($session->getRelations()->get($owner, 'profile'));

		// Wrong-collection staged create intent fails before admission and preserves pending intent for its own collection.
		[$users2, , , $tags] = $this->schemaSet();
		$tagOwner = RecordState::new($users2, ['name' => 'Tagged Owner']);
		$session2 = new Session(new RecordingCommandExecutor());
		$session2->getRecords()->add($tagOwner);
		$tagDto = $this->representation(['slug' => 'php', 'label' => 'PHP']);
		$session2->create($tagDto, $this->tagSchema());

		try {
			$session2->relation($tagOwner, 'profile')->set($tagDto);
			self::fail('Expected wrong-collection staged intent to fail before admission.');
		} catch (StateException $exception) {
			self::assertStringContainsString("expects targets from collection 'profiles', got 'tags'", $exception->getMessage());
		}

		self::assertFalse($session2->getRepresentations()->has($tagDto));
		self::assertNull($session2->getRelations()->get($tagOwner, 'profile'));

		// Pending create intent was preserved and still attaches cleanly to its matching relation.
		$session2->relation($tagOwner, 'tags')->attach($tagDto);
		self::assertTrue($session2->getRepresentations()->has($tagDto));
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface, 2: CollectionInterface, 3: CollectionInterface}
	 */
	private function schemaSet(): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();
		$profiles = $definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->end();
		$tags = $definitions->collection('tags')
			->primaryKey('slug')
			->field('slug', 'string')->end()
			->field('label', 'string')->end();
		$definitions->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_slug', 'string')->end()
			->end();
		$definitions->collection('user_membership')
			->field('user_id', 'int')->end()
			->field('tenant_id', 'int')->end()
			->field('member_id', 'int')->end()
			->end();

		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->nullable(true);
		$users->relation('tags', M2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('slug')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_slug')
				->end();
		$posts->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->nullable(true);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$profiles = $registry->getCollection('profiles');
		$tags = $registry->getCollection('tags');

		return [$users, $posts, $profiles, $tags];
	}

	private function membershipsCollection(Registry $registry): CollectionInterface
	{
		return (new Definitions())->collection('memberships')
			->primaryKey('tenant_id', 'member_id')
			->field('tenant_id', 'int')->end()
			->field('member_id', 'int')->end()
			->field('owner_tenant_id', 'int')->end()
			->field('owner_user_id', 'int')->end()
			->end()->build()->getCollection('memberships');
	}

	private function userSchemaForCollection(CollectionInterface $users): RepresentationSchema
	{
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('id', $users, 'id'));
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));

		return $schema;
	}

	private function tagSchema(): RepresentationSchema
	{
		$tags = (new Definitions())->collection('tags')
			->primaryKey('slug')
			->field('slug', 'string')->end()
			->field('label', 'string')->end()
			->end()->build()->getCollection('tags');
		$schema = new RepresentationSchema($tags);
		$schema->addField(new RepresentationFieldSchema('slug', $tags, 'slug'));
		$schema->addField(new RepresentationFieldSchema('label', $tags, 'label'));

		return $schema;
	}
}
