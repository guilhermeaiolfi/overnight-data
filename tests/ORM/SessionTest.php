<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Mapper\MapperInterface;
use ON\Data\Mapper\Mapping;
use ON\Data\Mapper\MappingBranch;
use ON\Data\Mapper\MappingOptions;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Persistence\CommandResult;
use ON\Data\ORM\Persistence\DeleteCommand;
use ON\Data\ORM\Persistence\InsertCommand;
use ON\Data\ORM\Persistence\UpdateCommand;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\Sync\RepresentationReader;
use ON\Data\ORM\Representation\Sync\RepresentationSyncer;
use ON\Data\ORM\Session;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Support\RecordingCommandExecutor;
use Tests\ON\Data\Support\Relation\RecordingRelationPersistencePlanner;

final class SessionTest extends TestCase
{
	use OrmFixture;

	protected function setUp(): void
	{
		RecordingRelationPersistencePlanner::reset();
	}

	public function testSessionCreatesEmptyRecordAndRepresentationMaps(): void
	{
		$session = new Session(new RecordingCommandExecutor());

		self::assertSame([], $session->getRecords()->getAll());
		self::assertSame([], iterator_to_array($session->getRepresentations()->getAll(), false));
		self::assertSame([], $session->getRelations()->getAll());
	}

	public function testDefaultFlushExecutorUsesSessionRepresentationSyncer(): void
	{
		$syncer = new RepresentationSyncer();
		$session = new Session(new RecordingCommandExecutor(), syncer: $syncer);

		$sessionReflection = new ReflectionClass($session);
		$flusherProperty = $sessionReflection->getProperty('flusher');
		$flusher = $flusherProperty->getValue($session);

		$flusherReflection = new ReflectionClass($flusher);
		$syncerProperty = $flusherReflection->getProperty('syncer');

		self::assertSame($syncer, $syncerProperty->getValue($flusher));
	}

	public function testExplicitGatewayReadsCustomMappedValuesForCreateUpdateSyncFlushAndIdentify(): void
	{
		$default = Mapping::getDefaultGateway();
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(SessionUserMapper::class);
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor, gateway: $gateway);
		$schema = $this->userSchemaWithId();
		$users = $schema->getCollection();

		$created = new SessionMappedUser(11, 'Created');
		$session->create($created, $schema);
		$session->flush();
		$insert = $executor->getCommands()[0];
		self::assertInstanceOf(InsertCommand::class, $insert);
		self::assertSame(['id' => 11, 'name' => 'Created'], $insert->getValues());

		$updated = new SessionMappedUser(22, 'Patched');
		$session->update($updated, $schema);
		$session->sync($updated);
		self::assertSame('Patched', $session->getRecords()->getByKey($users->getKey(22))?->getValue('name'));

		$identified = new SessionMappedUser(33, 'Identified');
		self::assertSame($identified, $session->identify($users, ['id' => 33], $identified, $schema));
		$record = $session->getRecords()->getByKey($users->getKey(33));
		self::assertTrue($record?->isClean());
		self::assertSame('Identified', $record->getValue('name'));

		$identified->rename('Synced');
		$session->sync();
		self::assertSame('Synced', $record->getValue('name'));
		$identified->rename('Flushed');
		$executor->clear();
		$session->flush();
		$commands = $executor->getCommands();
		self::assertCount(2, $commands);
		[$patch, $update] = $commands;
		self::assertInstanceOf(UpdateCommand::class, $patch);
		self::assertSame(['id' => 22], $patch->getIdentity());
		self::assertSame(['name' => 'Patched'], $patch->getChanges());
		self::assertInstanceOf(UpdateCommand::class, $update);
		self::assertSame(['id' => 33], $update->getIdentity());
		self::assertSame(['name' => 'Flushed'], $update->getChanges());
		self::assertSame($default, Mapping::getDefaultGateway());
		self::assertFalse($default->getMapperManager()->has(SessionUserMapper::class));
	}

	public function testWritableQueryHydrationUsesTheSessionGatewayForVisibleBaselines(): void
	{
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(SessionUserMapper::class);
		$session = new Session(new RecordingCommandExecutor(), gateway: $gateway);
		$users = $this->users();
		$query = new SelectQuery($users);
		$query->select($query->id, $query->name);
		$visible = new SessionMappedUser(44, 'Visible');

		$session->track($query, $session->prepare($query), [['id' => 44, 'name' => 'Loaded']], [$visible]);

		$state = $session->getRepresentations()->get($visible);
		self::assertInstanceOf(RepresentationState::class, $state);
		self::assertSame('Visible', $state->getBaseline('name'));
		self::assertSame('Loaded', $state->requireRootRecord()->getValue('name'));
		$session->sync($visible);
		self::assertSame('Loaded', $state->requireRootRecord()->getValue('name'));
	}

	public function testCustomMapperExposesPrivateRelationsForCreateSyncAndFlush(): void
	{
		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end()
			->end();
		$definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->end()
			->end();
		$userDraft = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$userDraft->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$userDraft->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		$profiles = $registry->getCollection('profiles');
		$schema = $this->userTemplateSchemaFor($users);
		$profileRelation = new RepresentationRelationSchema('profile', $users, 'profile', $this->profileTemplateSchemaFor($profiles));
		$postsRelation = new RepresentationRelationSchema('posts', $users, 'posts', $this->postTemplateSchemaFor($posts));
		$schema->addRelation($profileRelation);
		$schema->addRelation($postsRelation);

		$profile = new class () {
			public int $id = 21;
			public string $label = 'Profile';
			public ?int $user_id = null;
		};
		$post = $this->representation(['id' => 31, 'title' => 'Post', 'user_id' => null]);
		$user = new SessionMappedUser(11, 'Owner', $profile, [$post]);
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->prepend(SessionUserMapper::class);
		$reader = new RepresentationReader($gateway);
		$error = static fn (string $message): SyncException => new SyncException($message);
		self::assertSame($profile, $reader->readTarget($user, $profileRelation, $error));
		self::assertSame([$post], $reader->readItems($user, $postsRelation, $error));

		$executor = new RecordingCommandExecutor();
		$session = new Session($executor, gateway: $gateway);
		$session->create($user, $schema);
		$session->sync($user);

		$owner = $session->getRepresentations()->get($user)?->requireRootRecord();
		$profileRecord = $session->getRepresentations()->get($profile)?->requireRootRecord();
		$postRecord = $session->getRepresentations()->get($post)?->requireRootRecord();
		self::assertInstanceOf(RecordState::class, $owner);
		self::assertInstanceOf(RecordState::class, $profileRecord);
		self::assertInstanceOf(RecordState::class, $postRecord);
		$one = $session->getRelations()->get($owner, 'profile');
		$many = $session->getRelations()->get($owner, 'posts');
		self::assertInstanceOf(ToOneRelationState::class, $one);
		self::assertInstanceOf(ToManyRelationState::class, $many);
		self::assertSame($profileRecord, $one->getTarget());
		self::assertSame([$postRecord], $many->getItems());
		self::assertTrue($session->getRepresentations()->has($profile));
		self::assertTrue($session->getRepresentations()->has($post));

		$profile->label = 'Edited profile';
		$post->title = 'Edited post';
		$session->flush();

		$inserts = [];
		foreach ($executor->getCommands() as $command) {
			self::assertInstanceOf(InsertCommand::class, $command);
			$inserts[$command->getCollection()->getName()] = $command->getValues();
		}
		self::assertCount(3, $executor->getCommands());
		self::assertSame(['id' => 11, 'name' => 'Owner'], $inserts['users']);
		self::assertSame(['id' => 21, 'label' => 'Edited profile', 'user_id' => 11], $inserts['profiles']);
		self::assertSame(['id' => 31, 'title' => 'Edited post', 'user_id' => 11], $inserts['posts']);
		self::assertSame($profileRecord, $one->getBaselineTarget());
		self::assertSame([$postRecord], $many->getItems());
	}

	public function testRecordStateStoreAddRegistersExistingRecord(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::new($this->users(), ['name' => 'A1']);

		$session->getRecords()->add($record);
		$session->getRecords()->add($record);

		self::assertSame([$record], $session->getRecords()->getAll());
	}

	public function testNewRecordStateCanBeAddedToSessionStore(): void
	{
		$session = new Session(new RecordingCommandExecutor());

		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$session->getRecords()->add($record);

		self::assertTrue($record->isNew());
		self::assertSame(['name' => 'A1'], $record->getValues());
		self::assertSame([$record], $session->getRecords()->getAll());
	}

	public function testCleanRecordStateCanBeAddedToSessionStore(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$users = $this->users();
		$key = $users->getKey(10);

		$record = RecordState::clean($key, ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);

		self::assertTrue($record->isClean());
		self::assertSame($key, $record->getKey());
		self::assertSame($record, $session->getRecords()->getByKey($key));
	}

	public function testIdentifyCreatesKeyOnlyObjectTrackedAsCleanExisting(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$posts = $this->posts();

		$post = $session->identify($posts, ['id' => 123]);

		self::assertInstanceOf(stdClass::class, $post);
		self::assertSame(123, $post->id);
		$tracked = $session->getRepresentations()->get($post);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		$record = $tracked->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isClean());
		self::assertSame(['id' => 123], $record->getValues());
	}

	public function testIdentifyTracksProvidedObjectAsCleanExisting(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$posts = $this->posts();
		$post = $this->representation(['id' => 123, 'title' => 'Existing']);

		$result = $session->identify($posts, ['id' => 123], $post, $this->postTemplateSchemaFor($posts));

		self::assertSame($post, $result);
		$tracked = $session->getRepresentations()->get($post);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		$record = $tracked->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isClean());
		self::assertSame(['id' => 123, 'title' => 'Existing'], $record->getValues());
	}

	public function testIdentifyPreservesExplicitNullAndOmitsMissingValues(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$posts = $this->posts();
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('id', $posts, 'id'));
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));
		$schema->addField(new RepresentationFieldSchema('body', $posts, 'body'));
		$post = $this->representation(['id' => 123, 'body' => null]);

		$session->identify($posts, ['id' => 123], $post, $schema);

		$record = $session->getRecords()->getByKey($posts->getKey(123));
		self::assertInstanceOf(RecordState::class, $record);
		self::assertSame(['id' => 123, 'body' => null], $record->getOriginalValues());
	}

	public function testIdentifyTracksSuppliedGraphWithoutConsumingWriteIntents(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$session = new Session(new RecordingCommandExecutor());
		$post = $this->representation(['id' => 123, 'title' => 'Existing']);
		$user = $this->representation(['id' => 1, 'name' => 'Owner', 'posts' => [$post]]);
		$session->update($user);
		$session->create($post);

		$session->identify($users, ['id' => 1], $user, $this->ownerTemplateSchemaWithPosts($users, $posts));

		self::assertTrue($session->getRecords()->getByKey($users->getKey(1))?->isClean());
		self::assertSame(['id' => 123, 'title' => 'Existing'], $session->getRecords()->getByKey($posts->getKey(123))?->getValues());
		self::assertTrue($session->getRecords()->getByKey($posts->getKey(123))?->isClean());
		self::assertTrue($session->getContext()->getIntents()->get($user)?->isUpdate());
		self::assertTrue($session->getContext()->getIntents()->get($post)?->isCreate());
	}

	public function testFailedIdentifyWithWrongSchemaDoesNotLeavePartialSessionState(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$posts = $this->posts();
		$key = $posts->getKey(['id' => 123]);
		$post = $this->representation(['id' => 123, 'title' => 'Existing']);

		try {
			$session->identify($posts, $key, $post, $this->templateSchema());
			self::fail('Expected identify to reject a schema targeting the wrong collection.');
		} catch (StateException) {
		}

		self::assertFalse($session->getRecords()->hasKey($key));
		self::assertFalse($session->getRepresentations()->has($post));
	}

	public function testIdentifySupportsCompositeKeys(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$collection = $this->compositeMemberships();

		$membership = $session->identify($collection, ['user_id' => 10, 'group_id' => 20]);

		$tracked = $session->getRepresentations()->get($membership);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		$record = $tracked->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertSame(['user_id' => 10, 'group_id' => 20], $record->getKey()?->getValues());
	}

	public function testIdentifyReusesAlreadyTrackedCleanOrDirtyRecordWithSameKey(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$posts = $this->posts();
		$record = RecordState::clean($posts->getKey(123), ['id' => 123, 'title' => 'Before']);
		$session->getRecords()->add($record);
		$record->setValue('title', 'Dirty');
		$post = $this->representation(['id' => 123, 'title' => 'Object']);

		$session->identify($posts, ['id' => 123], $post, $this->postTemplateSchemaFor($posts));

		$tracked = $session->getRepresentations()->get($post);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		self::assertSame($record, $tracked->getSingleRecord());
		self::assertTrue($record->isDirty());
	}

	public function testIdentifyThrowsWhenSameKeyIsAlreadyTrackedAsRemoved(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$posts = $this->posts();
		$record = RecordState::clean($posts->getKey(123), ['id' => 123, 'title' => 'Before']);
		$session->getRecords()->add($record);
		$record->markRemoved();

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('removed');

		$session->identify($posts, ['id' => 123]);
	}

	public function testIdentifyReturnsAlreadyTrackedObjectForSameKeyAndThrowsForDifferentKey(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$posts = $this->posts();
		$post = $this->representation(['id' => 123, 'title' => 'Existing']);
		$session->identify($posts, ['id' => 123], $post, $this->postTemplateSchemaFor($posts));

		self::assertSame($post, $session->identify($posts, ['id' => 123], $post));

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('different record');

		$session->identify($posts, ['id' => 456], $post);
	}

	public function testAdoptTracksRepresentationAndRecord(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$representation = $this->representation(['name' => 'A1']);

		$tracked = $this->adoptWithRecord($session, $representation, $this->templateSchema(), $record);

		self::assertSame($tracked, $session->getRepresentations()->get($representation));
		self::assertSame($record, $session->getRecords()->getByStateHash($record->getStateHash()));
		self::assertSame($record, $tracked->requireRootRecord());
		self::assertSame(['name' => $record->getValue('name')], $tracked->getBaselines());
	}

	public function testFailedAdoptWithWrongSchemaDoesNotLeavePartialSessionState(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$posts = $this->posts();
		$key = $posts->getKey(['id' => 123]);
		$record = RecordState::clean($key, ['id' => 123, 'title' => 'Existing']);
		$post = $this->representation(['id' => 123, 'title' => 'Existing']);

		try {
			$this->adoptWithRecord($session, $post, $this->templateSchema(), $record);
			self::fail('Expected adopt to reject a schema targeting the wrong collection.');
		} catch (StateException) {
		}

		self::assertFalse($session->getRecords()->hasKey($key));
		self::assertFalse($session->getRepresentations()->has($post));
	}

	public function testAdoptRejectsAdoptingSameRepresentationTwiceThroughExistingBehavior(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$representation = $this->representation(['name' => 'A1']);

		$this->adoptWithRecord($session, $representation, $this->templateSchema(), $record);

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('already tracked');

		$this->adoptWithRecord($session, $representation, $this->templateSchema(), $record);
	}

	public function testSyncAlreadyTrackedRootDoesNotAdoptRelatedManyItemsOrRecordChanges(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$postRepresentation = $this->representation(['id' => 5, 'title' => 'Post', 'user_id' => null]);
		$ownerRepresentation = $this->representation(['name' => 'Owner', 'posts' => [$postRepresentation]]);
		$this->adoptWithRecord($session, $ownerRepresentation, $this->ownerTemplateSchemaWithPosts($users, $posts), $owner);

		$result = $session->sync($ownerRepresentation);

		self::assertNull($session->getRepresentations()->get($postRepresentation));
		self::assertSame([], $result->getRelationChanges());
		self::assertNull($session->getRelations()->get($owner, 'posts'));
	}

	public function testSyncAlreadyTrackedRootDoesNotAdoptOneTargetOrRecordChanges(): void
	{
		[$users, $profiles] = $this->usersWithDefaultHasOneProfile();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$profileRepresentation = $this->representation(['id' => 5, 'label' => 'Profile', 'user_id' => null]);
		$ownerRepresentation = $this->representation(['name' => 'Owner', 'profile' => $profileRepresentation]);
		$this->adoptWithRecord($session, $ownerRepresentation, $this->ownerTemplateSchemaWithProfile($users, $profiles), $owner);

		$result = $session->sync($ownerRepresentation);

		self::assertNull($session->getRepresentations()->get($profileRepresentation));
		self::assertSame([], $result->getRelationChanges());
		self::assertNull($session->getRelations()->get($owner, 'profile'));
	}

	public function testSyncTrackedRootOnlySynchronizesThatRepresentation(): void
	{
		$users = $this->users();
		$session = new Session(new RecordingCommandExecutor());
		$first = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($first);
		$second = RecordState::clean($users->getKey(20), ['id' => 20, 'name' => 'B1']);
		$session->getRecords()->add($second);
		$firstRepresentation = $this->representation(['name' => 'A2']);
		$secondRepresentation = $this->representation(['name' => 'B2']);
		$this->adoptWithRecord($session, $firstRepresentation, $this->templateSchema(), $first);
		$this->adoptWithRecord($session, $secondRepresentation, $this->templateSchema(), $second);

		$result = $session->sync($firstRepresentation);

		self::assertCount(1, $result->getSyncPlans());
		self::assertSame('A2', $first->getValue('name'));
		self::assertTrue($first->isDirty());
		self::assertSame('B1', $second->getValue('name'));
		self::assertTrue($second->isClean());

		$secondResult = $session->sync($secondRepresentation);

		self::assertCount(1, $secondResult->getSyncPlans());
		self::assertSame('B2', $second->getValue('name'));
		self::assertTrue($second->isDirty());
	}

	public function testSyncUntrackedRootWithSchemaOnlySynchronizesAdoptedRootGraph(): void
	{
		$users = $this->users();
		$session = new Session(new RecordingCommandExecutor());
		$root = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($root);
		$other = RecordState::clean($users->getKey(20), ['id' => 20, 'name' => 'B1']);
		$session->getRecords()->add($other);
		$rootRepresentation = $this->representation(['id' => 10, 'name' => 'A2']);
		$otherRepresentation = $this->representation(['name' => 'B2']);
		$this->adoptWithRecord($session, $otherRepresentation, $this->templateSchema(), $other);

		$result = $session->sync($rootRepresentation, $this->userTemplateSchemaFor($users));

		self::assertCount(1, $result->getSyncPlans());
		self::assertSame('A2', $root->getValue('name'));
		self::assertTrue($root->isDirty());
		self::assertSame('B1', $other->getValue('name'));
		self::assertTrue($other->isClean());
		self::assertInstanceOf(RepresentationState::class, $session->getRepresentations()->get($rootRepresentation));

		$otherResult = $session->sync($otherRepresentation);

		self::assertCount(1, $otherResult->getSyncPlans());
		self::assertSame('B2', $other->getValue('name'));
		self::assertTrue($other->isDirty());
	}

	public function testSyncUntrackedRootWithSchemaTracksRootAndSyncsScalarValues(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$representation = $this->representation(['name' => 'New User']);

		$result = $session->sync($representation, $this->templateSchema());

		$tracked = $session->getRepresentations()->get($representation);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		self::assertFalse($result->hasChanges());
		self::assertSame('New User', $tracked->getSingleRecord()?->getValue('name'));
	}

	public function testSyncUntrackedRootWithCompleteKeyTracksRootAsNewWithoutExistingIntent(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$representation = $this->representation(['id' => 10, 'name' => 'Assigned User']);

		$result = $session->sync($representation, $this->userTemplateSchemaFor($this->users()));

		$tracked = $session->getRepresentations()->get($representation);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		$record = $tracked->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isNew());
		self::assertFalse($record->hasKey());
		self::assertFalse($result->hasChanges());
	}

	public function testSyncUntrackedRootWithCompleteKeyPatchesWhenMarkedExisting(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$representation = $this->representation(['id' => 10, 'name' => 'Existing User']);
		$session->update($representation);

		$session->sync($representation, $this->userTemplateSchemaFor($this->users()));

		$tracked = $session->getRepresentations()->get($representation);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		$record = $tracked->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isDirty());
		self::assertSame(['name'], $record->getDirtyFields());
	}

	public function testExistingMarkedRootWithCompleteKeyFlushPlansUpdateNotInsert(): void
	{
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$user = $this->representation(['id' => 10, 'name' => 'Ada']);
		$session->update($user);
		$session->sync($user, $this->userTemplateSchemaFor($this->users()));

		$user->name = 'Ada Lovelace';
		$session->sync($user);
		$session->flush();

		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		self::assertInstanceOf(UpdateCommand::class, $command);
		self::assertSame(['id' => 10], $command->getIdentity());
		self::assertSame(['name' => 'Ada Lovelace'], $command->getChanges());
	}

	public function testSyncUntrackedRootWithoutCompleteKeyTracksRootAsNew(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$representation = $this->representation(['id' => null, 'name' => 'New User']);

		$session->sync($representation, $this->userTemplateSchemaFor($this->users()));

		$tracked = $session->getRepresentations()->get($representation);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		$record = $tracked->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isNew());
	}

	public function testSyncUntrackedRootWithSchemaTracksManyRelatedPlainObjects(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$session = new Session(new RecordingCommandExecutor());
		$postRepresentation = $this->representation(['id' => 5, 'title' => 'Post', 'user_id' => null]);
		$ownerRepresentation = $this->representation(['name' => 'Owner', 'posts' => [$postRepresentation]]);

		$result = $session->sync($ownerRepresentation, $this->ownerTemplateSchemaWithPosts($users, $posts));

		$trackedOwner = $session->getRepresentations()->get($ownerRepresentation);
		self::assertInstanceOf(RepresentationState::class, $trackedOwner);
		$owner = $trackedOwner->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $owner);
		$trackedPost = $session->getRepresentations()->get($postRepresentation);
		self::assertInstanceOf(RepresentationState::class, $trackedPost);
		self::assertSame([$trackedPost->requireRootRecord()], $session->getRelations()->get($owner, 'posts')?->getItems());
		self::assertCount(1, $result->getRelationChanges());
	}

	public function testSyncUntrackedRootWithSchemaTracksManyRelatedObjectWithCompleteKeyAsNew(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$session = new Session(new RecordingCommandExecutor());
		$postRepresentation = $this->representation(['id' => 5, 'title' => 'Post', 'user_id' => null]);
		$ownerRepresentation = $this->representation(['name' => 'Owner', 'posts' => [$postRepresentation]]);

		$session->sync($ownerRepresentation, $this->ownerTemplateSchemaWithPosts($users, $posts));

		$trackedPost = $session->getRepresentations()->get($postRepresentation);
		self::assertInstanceOf(RepresentationState::class, $trackedPost);
		$post = $trackedPost->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $post);
		self::assertTrue($post->isNew());
		self::assertSame(5, $post->getValue('id'));
	}

	public function testSyncUntrackedRootWithSchemaTracksManyRelatedObjectWithoutCompleteKeyAsNew(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$session = new Session(new RecordingCommandExecutor());
		$postRepresentation = $this->representation(['id' => null, 'title' => 'Post', 'user_id' => null]);
		$ownerRepresentation = $this->representation(['name' => 'Owner', 'posts' => [$postRepresentation]]);

		$session->sync($ownerRepresentation, $this->ownerTemplateSchemaWithPosts($users, $posts));

		$trackedPost = $session->getRepresentations()->get($postRepresentation);
		self::assertInstanceOf(RepresentationState::class, $trackedPost);
		$post = $trackedPost->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $post);
		self::assertTrue($post->isNew());
	}

	public function testSyncUntrackedRootWithRelationOnlySingleCollectionSchemaSucceeds(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$session = new Session(new RecordingCommandExecutor());
		$ownerRepresentation = $this->representation(['posts' => []]);
		$schema = new RepresentationSchema($users);
		$schema->addRelation(new RepresentationRelationSchema(
			'posts',
			$users,
			'posts',
			$this->postTemplateSchemaFor($posts),
			true
		));

		$result = $session->sync($ownerRepresentation, $schema);

		$trackedOwner = $session->getRepresentations()->get($ownerRepresentation);
		self::assertInstanceOf(RepresentationState::class, $trackedOwner);
		$owner = $trackedOwner->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $owner);
		self::assertSame([], $owner->getValues());
		self::assertNull($session->getRelations()->get($owner, 'posts'));
		self::assertCount(0, $result->getRelationChanges());
	}

	public function testSyncUntrackedRootWithSchemaTracksOneRelatedPlainTarget(): void
	{
		[$users, $profiles] = $this->usersWithDefaultHasOneProfile();
		$session = new Session(new RecordingCommandExecutor());
		$profileRepresentation = $this->representation(['id' => 5, 'label' => 'Profile', 'user_id' => null]);
		$ownerRepresentation = $this->representation(['name' => 'Owner', 'profile' => $profileRepresentation]);

		$result = $session->sync($ownerRepresentation, $this->ownerTemplateSchemaWithProfile($users, $profiles));

		$trackedOwner = $session->getRepresentations()->get($ownerRepresentation);
		self::assertInstanceOf(RepresentationState::class, $trackedOwner);
		$owner = $trackedOwner->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $owner);
		$trackedProfile = $session->getRepresentations()->get($profileRepresentation);
		self::assertInstanceOf(RepresentationState::class, $trackedProfile);
		self::assertSame($trackedProfile->requireRootRecord(), $session->getRelations()->get($owner, 'profile')?->getTarget());
		self::assertCount(1, $result->getRelationChanges());
	}

	public function testSyncUntrackedRootWithMixedCollectionFieldsThrows(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$session = new Session(new RecordingCommandExecutor());
		$representation = $this->representation(['name' => 'Owner', 'title' => 'Post']);
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('untracked root sync needs a schema targeting one collection');

		$session->sync($representation, $schema);
	}

	public function testSyncUntrackedRootWithMixedFieldAndRelationOwnerCollectionsThrows(): void
	{
		[$posts, $users] = $this->postsWithDefaultBelongsToAuthor();
		$session = new Session(new RecordingCommandExecutor());
		$representation = $this->representation(['name' => 'Owner', 'author' => null]);
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$schema->addRelation(new RepresentationRelationSchema(
			'author',
			$posts,
			'author',
			$this->userTemplateSchemaFor($users)
		));

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('untracked root sync needs a schema targeting one collection');

		$session->sync($representation, $schema);
	}

	public function testSyncUntrackedRootWithEmptySchemaThrows(): void
	{
		$session = new Session(new RecordingCommandExecutor());

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('untracked root sync needs a schema targeting one collection');

		$session->sync(new stdClass(), new RepresentationSchema($this->users()));
	}

	public function testSyncAlreadyRepresentationStateWithMixedSchemaIsNotAffectedByUntrackedRootGuard(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$session = new Session(new RecordingCommandExecutor());
		$userRecord = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($userRecord);
		$postRecord = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Original', 'user_id' => null]);
		$session->getRecords()->add($postRecord);
		$representation = $this->representation(['name' => 'Owner Updated', 'title' => 'Post Updated']);
		$schema = new RepresentationSchema($userRecord->getCollection());
		$schema->addField(new RepresentationFieldSchema('name', $userRecord->getCollection(), 'name'));
		$schema->addField(new RepresentationFieldSchema('title', $postRecord->getCollection(), 'title', sourcePath: ['posts']));
		$session->getRepresentations()->add($representation, RepresentationState::fromRecords($schema, ['' => $userRecord, 'posts' => $postRecord]));

		$result = $session->sync($representation, new RepresentationSchema($userRecord->getCollection()));

		self::assertTrue($result->hasChanges());
		self::assertSame('Owner Updated', $userRecord->getValue('name'));
		self::assertSame('Post Updated', $postRecord->getValue('title'));
	}

	public function testSyncWithSchemaDoesNotFlush(): void
	{
		$executor = new RecordingCommandExecutor();
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$session = new Session($executor);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$owner->setValue('name', 'Owner Updated');
		$postRepresentation = $this->representation(['id' => 5, 'title' => 'Post', 'user_id' => null]);
		$ownerRepresentation = $this->representation(['name' => 'Owner Updated', 'posts' => [$postRepresentation]]);
		$this->adoptWithRecord($session, $ownerRepresentation, $this->ownerTemplateSchemaWithPosts($users, $posts), $owner);

		$session->sync($ownerRepresentation);

		self::assertSame([], $executor->getCommands());
		self::assertTrue($owner->isDirty());
	}

	public function testRemoveRecordMarksTrackedCleanRecordRemovedAndKeepsItInMapBeforeFlush(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);

		$session->removeRecord($record);

		self::assertTrue($record->isRemoved());
		self::assertSame([$record], $session->getRecords()->getAll());
	}

	public function testRemoveRecordTracksUntrackedRecordBeforeMarkingItRemoved(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::new($this->users(), ['name' => 'A1']);

		$session->removeRecord($record);

		self::assertTrue($record->isRemoved());
		self::assertSame([$record], $session->getRecords()->getAll());
	}

	public function testRemoveMarksTrackedCleanRecordRemoved(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);

		$session->remove($record);

		self::assertTrue($record->isRemoved());
		self::assertSame([$record], $session->getRecords()->getAll());
	}

	public function testRemoveObjectMarksSingleConcreteTrackedRecordRemoved(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);
		$representation = $this->representation(['name' => 'A1']);
		$this->adoptWithRecord($session, $representation, $this->templateSchema(), $record);

		$session->remove($representation);

		self::assertTrue($record->isRemoved());
	}

	public function testRemoveObjectThrowsForUntrackedObject(): void
	{
		$session = new Session(new RecordingCommandExecutor());

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('untracked');

		$session->remove(new stdClass());
	}

	public function testRemoveObjectThrowsWhenSchemaHasNoConcreteRecordState(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$representation = new stdClass();
		$session->getRepresentations()->add($representation, RepresentationState::fromRecords(new RepresentationSchema($this->users()), []));

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('does not resolve to a concrete record state');

		$session->remove($representation);
	}

	public function testRemoveObjectThrowsForMixedProjectionSchema(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$session = new Session(new RecordingCommandExecutor());
		$userRecord = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($userRecord);
		$postRecord = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Post', 'user_id' => 10]);
		$session->getRecords()->add($postRecord);
		$representation = $this->representation(['name' => 'Owner', 'title' => 'Post']);
		$schema = new RepresentationSchema($userRecord->getCollection());
		$schema->addField(new RepresentationFieldSchema('name', $userRecord->getCollection(), 'name'));
		$schema->addField(new RepresentationFieldSchema('title', $postRecord->getCollection(), 'title', sourcePath: ['posts']));
		$session->getRepresentations()->add($representation, RepresentationState::fromRecords($schema, ['' => $userRecord, 'posts' => $postRecord]));

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('multiple record states');

		$session->remove($representation);
	}

	public function testGetRelationsReturnsOwnedMap(): void
	{
		$session = new Session(new RecordingCommandExecutor());

		self::assertSame($session->getRelations(), $session->getRelations());
	}

	public function testTrackRelationAddsAndReturnsSameCollection(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$collection = $this->changedToManyRelationState(RecordState::new($this->usersWithPosts()));

		$session->getRelations()->add($collection);

		self::assertSame([$collection], $session->getRelations()->getAll());
	}

	public function testTrackReferenceAddsAndReturnsSameReference(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$reference = $this->changedToOneRelationState(RecordState::new($this->usersWithProfile()));

		$session->getRelations()->add($reference);

		self::assertSame([$reference], $session->getRelations()->getAll());
	}

	public function testFlushSynchronizesRepresentationChangesAndExecutesCommandsUsingOwnedMaps(): void
	{
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);
		$representation = $this->representation(['name' => 'A1']);
		$this->adoptWithRecord($session, $representation, $this->templateSchema(), $record);
		$representation->name = 'A2';

		$result = $session->flush();

		self::assertCount(1, $result->getSyncPlans());
		self::assertCount(1, $result->getCommandResults());
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame(['name' => 'A2'], $command->getChanges());
		self::assertTrue($record->isClean());
	}

	public function testFlushRemovesSuccessfullyDeletedRecordsFromOwnedMap(): void
	{
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);
		$session->removeRecord($record);

		$session->flush();

		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(DeleteCommand::class, $executor->getCommands()[0]);
		self::assertSame([], $session->getRecords()->getAll());
	}

	public function testFlushRemovedNewUnkeyedRecordExecutesNoCommandAndRemovesItFromOwnedMap(): void
	{
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$session->getRecords()->add($record);
		$session->remove($record);

		$session->flush();

		self::assertSame([], $executor->getCommands());
		self::assertSame([], $session->getRecords()->getAll());
	}

	public function testSecondFlushAfterDeletionDoesNotDeleteAgain(): void
	{
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);
		$session->remove($record);

		$session->flush();
		$session->flush();

		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(DeleteCommand::class, $executor->getCommands()[0]);
	}

	public function testFlushDoesNotClearRepresentationStates(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);
		$representation = $this->representation(['name' => 'A1']);
		$tracked = $this->adoptWithRecord($session, $representation, $this->templateSchema(), $record);
		$representation->name = 'A2';

		$session->flush();

		self::assertSame($tracked, $session->getRepresentations()->get($representation));
	}

	public function testClearClearsAllRuntimeStores(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::new($this->users(), ['name' => 'A1']);
		$session->getRecords()->add($record);
		$representation = $this->representation(['name' => 'A1']);
		$this->adoptWithRecord($session, $representation, $this->templateSchema(), $record);
		$session->getRelations()->add(new ToManyRelationState($record, 'posts'));
		$session->getRelations()->add(new ToOneRelationState($record, 'profile'));

		$session->clear();

		self::assertSame([], $session->getRecords()->getAll());
		self::assertSame([], iterator_to_array($session->getRepresentations()->getAll(), false));
		self::assertSame([], $session->getRelations()->getAll());
	}

	public function testFlushPassesOwnedRelationsToFlushExecutor(): void
	{
		RecordingRelationPersistencePlanner::$addCommand = true;
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$record = RecordState::clean($this->usersWithPosts()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);
		$session->getRelations()->add($this->changedToManyRelationState($record, $session));

		$session->flush();

		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(InsertCommand::class, $executor->getCommands()[0]);
	}

	public function testFlushPassesOwnedReferencesToFlushExecutor(): void
	{
		RecordingRelationPersistencePlanner::$addCommand = true;
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$record = RecordState::clean($this->usersWithProfile()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);
		$session->getRelations()->add($this->changedToOneRelationState($record, $session));

		$session->flush();

		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(InsertCommand::class, $executor->getCommands()[0]);
	}

	public function testRelationChangesAreClearedAfterSuccessfulFlushThroughSession(): void
	{
		RecordingRelationPersistencePlanner::$addCommand = true;
		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::clean($this->usersWithPosts()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);
		$collection = $this->changedToManyRelationState($record, $session);
		$session->getRelations()->add($collection);

		$session->flush();

		self::assertFalse($collection->hasChanges());
	}

	public function testReferenceChangesAreClearedAfterSuccessfulFlushThroughSession(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$record = RecordState::clean($this->usersWithProfile()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);
		$reference = $this->changedToOneRelationState($record, $session);
		$session->getRelations()->add($reference);

		$session->flush();

		self::assertFalse($reference->hasChanges());
	}

	public function testFlushPersistsM2MRelationAddThroughDefaultPlanner(): void
	{
		[$users, $tags, $through] = $this->usersWithTags();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$session->getRecords()->add($owner);
		$owner->setValue('name', 'Ada Lovelace');
		$target = RecordState::clean($tags->getKey(3), ['id' => 3, 'label' => 'math']);
		$session->getRecords()->add($target);
		$collection = new ToManyRelationState($owner, 'tags');
		$collection->add($target);
		$session->getRelations()->add($collection);

		$session->flush();

		self::assertCount(2, $executor->getCommands());
		self::assertInstanceOf(UpdateCommand::class, $executor->getCommands()[0]);
		$relationCommand = $executor->getCommands()[1];
		if (! $relationCommand instanceof InsertCommand) {
			self::fail('Expected an insert command.');
		}

		self::assertSame($through, $relationCommand->getCollection());
		self::assertSame(['user_id' => 10, 'tag_id' => 3], $relationCommand->getValues());
		self::assertFalse($collection->hasChanges());
	}

	public function testFlushPersistsExplicitHasManyAttach(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Post', 'user_id' => null]);
		$session->getRecords()->add($child);
		$postRepresentation = $this->representation(['id' => 5, 'title' => 'Post', 'user_id' => null]);
		$ownerRepresentation = $this->representation(['name' => 'Owner']);
		$this->adoptWithRecord($session, $ownerRepresentation, $this->ownerTemplateSchemaWithPosts($users, $posts), $owner);
		$this->adoptWithRecord($session, $postRepresentation, $this->postTemplateSchemaFor($posts), $child);

		$session->relation($ownerRepresentation, 'posts')->attach($postRepresentation);
		$session->flush();

		$collection = $session->getRelations()->get($owner, 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $collection);
		self::assertSame([$child], $collection->getItems());
		self::assertFalse($collection->hasChanges());
		self::assertSame(10, $child->getValue('user_id'));
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame($posts, $command->getCollection());
		self::assertSame(['id' => 5], $command->getIdentity());
		self::assertSame(['user_id' => 10], $command->getChanges());
	}

	public function testFlushPersistsExplicitBelongsToSet(): void
	{
		[$posts, $users] = $this->postsWithDefaultBelongsToAuthor();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Post', 'author_id' => null]);
		$session->getRecords()->add($owner);
		$target = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$session->getRecords()->add($target);
		$authorRepresentation = $this->representation(['id' => 10, 'name' => 'Ada']);
		$ownerRepresentation = $this->representation(['title' => 'Post']);
		$this->adoptWithRecord($session, $authorRepresentation, $this->userTemplateSchemaFor($users), $target);
		$this->adoptWithRecord($session, $ownerRepresentation, $this->postTemplateSchemaWithAuthor($posts, $users), $owner);

		$session->relation($ownerRepresentation, 'author')->set($authorRepresentation);
		$session->flush();

		$reference = $session->getRelations()->get($owner, 'author');
		self::assertInstanceOf(ToOneRelationState::class, $reference);
		self::assertSame($target, $reference->getTarget());
		self::assertFalse($reference->hasChanges());
		self::assertSame(10, $owner->getValue('author_id'));
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame($posts, $command->getCollection());
		self::assertSame(['id' => 5], $command->getIdentity());
		self::assertSame(['author_id' => 10], $command->getChanges());
	}

	public function testFlushPersistsExplicitNullableBelongsToClear(): void
	{
		[$posts, $users] = $this->postsWithDefaultBelongsToAuthor();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Post', 'author_id' => 10]);
		$session->getRecords()->add($owner);
		$ownerRepresentation = $this->representation(['title' => 'Post']);
		$this->adoptWithRecord($session, $ownerRepresentation, $this->postTemplateSchemaWithAuthor($posts, $users), $owner);

		$session->relation($ownerRepresentation, 'author')->clear();
		$session->flush();

		$reference = $session->getRelations()->get($owner, 'author');
		self::assertInstanceOf(ToOneRelationState::class, $reference);
		self::assertNull($reference->getTarget());
		self::assertFalse($reference->hasChanges());
		self::assertNull($owner->getValue('author_id'));
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame($posts, $command->getCollection());
		self::assertSame(['id' => 5], $command->getIdentity());
		self::assertSame(['author_id' => null], $command->getChanges());
	}

	public function testFlushPersistsExplicitHasOneSet(): void
	{
		[$users, $profiles] = $this->usersWithDefaultHasOneProfile();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'label' => 'Profile', 'user_id' => null]);
		$session->getRecords()->add($target);
		$profileRepresentation = $this->representation(['id' => 5, 'label' => 'Profile', 'user_id' => null]);
		$ownerRepresentation = $this->representation(['name' => 'Owner']);
		$this->adoptWithRecord($session, $profileRepresentation, $this->profileTemplateSchemaFor($profiles), $target);
		$this->adoptWithRecord($session, $ownerRepresentation, $this->ownerTemplateSchemaWithProfile($users, $profiles), $owner);
		$session->getRelations()->add(ToOneRelationState::known($owner, 'profile'));

		$session->relation($ownerRepresentation, 'profile')->set($profileRepresentation);
		$session->flush();

		$reference = $session->getRelations()->get($owner, 'profile');
		self::assertInstanceOf(ToOneRelationState::class, $reference);
		self::assertSame($target, $reference->getTarget());
		self::assertFalse($reference->hasChanges());
		self::assertSame(10, $target->getValue('user_id'));
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command.');
		}

		self::assertSame($profiles, $command->getCollection());
		self::assertSame(['id' => 5], $command->getIdentity());
		self::assertSame(['user_id' => 10], $command->getChanges());
	}

	public function testSyncSynchronizesAllRepresentationStatesWithoutFlushingCommands(): void
	{
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);
		$representation = $this->representation(['name' => 'A2']);
		$this->adoptWithRecord($session, $representation, $this->templateSchema(), $record);

		$result = $session->sync();

		self::assertSame('A2', $record->getValue('name'));
		self::assertTrue($result->hasChanges());
		self::assertSame([], $executor->getCommands());
		self::assertTrue($record->isDirty());
	}

	public function testAttachStagedCreatedTargetTracksAndSynchronizesItWithoutImplicitDtoSync(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$session = new Session(new RecordingCommandExecutor());
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$postRepresentation = $this->representation(['id' => null, 'title' => 'Post', 'user_id' => null]);
		$session->create($postRepresentation, $this->postTemplateSchemaFor($posts));
		$ownerRepresentation = $this->representation(['name' => 'Owner']);
		$this->adoptWithRecord($session, $ownerRepresentation, $this->ownerTemplateSchemaWithPosts($users, $posts), $owner);

		$session->relation($ownerRepresentation, 'posts')->attach($postRepresentation);
		$result = $session->sync($ownerRepresentation);

		self::assertInstanceOf(RepresentationState::class, $session->getRepresentations()->get($postRepresentation));
		self::assertCount(1, $result->getRelationChanges());
	}

	public function testFlushSucceedsAfterAttachingStagedNewRelatedObject(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$postRepresentation = $this->representation(['id' => null, 'title' => 'Post', 'user_id' => null]);
		$session->create($postRepresentation, $this->postTemplateSchemaFor($posts));
		$ownerRepresentation = $this->representation(['name' => 'Owner']);
		$this->adoptWithRecord($session, $ownerRepresentation, $this->ownerTemplateSchemaWithPosts($users, $posts), $owner);

		$session->relation($ownerRepresentation, 'posts')->attach($postRepresentation);
		$session->flush();

		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(InsertCommand::class, $executor->getCommands()[0]);
	}

	public function testRemoveAfterUpdateGraphAdoptsExistingChildProducesDeleteOnFlush(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$postRepresentation = $this->representation(['id' => 5, 'title' => 'Existing title', 'user_id' => 10]);
		$session->update($postRepresentation);
		$ownerRepresentation = $this->representation(['id' => 10, 'name' => 'Owner', 'posts' => [$postRepresentation]]);
		$ownerSchema = $this->userTemplateSchemaFor($users);
		$ownerSchema->addRelation(new RepresentationRelationSchema('posts', $users, 'posts', $this->postTemplateSchemaFor($posts), false));
		$session->update($ownerRepresentation, $ownerSchema);

		$session->sync($ownerRepresentation);
		$session->remove($postRepresentation);
		$session->flush();

		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof DeleteCommand) {
			self::fail('Expected a delete command.');
		}

		self::assertSame($posts, $command->getCollection());
		self::assertSame(['id' => 5], $command->getIdentity());
	}

	public function testSyncRepresentationStateWorksWithoutSchema(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$first = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($first);
		$firstRepresentation = $this->representation(['name' => 'A2']);
		$this->adoptWithRecord($session, $firstRepresentation, $this->templateSchema(), $first);

		$session->sync($firstRepresentation);

		self::assertSame('A2', $first->getValue('name'));
	}

	public function testSyncUnRepresentationStateWithoutSchemaThrowsSyncException(): void
	{
		$session = new Session(new RecordingCommandExecutor());

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('untracked');

		$session->sync(new stdClass());
	}

	public function testFlushStillPerformsSyncAutomaticallyAfterPublicSyncWasAdded(): void
	{
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$record = RecordState::clean($this->users()->getKey(10), ['id' => 10, 'name' => 'A1']);
		$session->getRecords()->add($record);
		$representation = $this->representation(['name' => 'A2']);
		$this->adoptWithRecord($session, $representation, $this->templateSchema(), $record);

		$session->flush();

		self::assertCount(1, $executor->getCommands());
		self::assertInstanceOf(UpdateCommand::class, $executor->getCommands()[0]);
	}

	public function testSyncWithoutObjectAndFlushIgnoreMutatedRelationsOnTrackedRoot(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$postRepresentation = $this->representation(['id' => 5, 'title' => 'Post', 'user_id' => null]);
		$ownerRepresentation = $this->representation(['name' => 'Owner', 'posts' => [$postRepresentation]]);
		$this->adoptWithRecord($session, $ownerRepresentation, $this->ownerTemplateSchemaWithPosts($users, $posts), $owner);

		$syncResult = $session->sync();
		$session->flush();

		self::assertFalse($syncResult->hasChanges());
		self::assertNull($session->getRepresentations()->get($postRepresentation));
		self::assertSame([], $session->getRelations()->getAll());
		self::assertSame([], $executor->getCommands());
	}

	public function testCallingSyncBeforeFlushDoesNotDuplicateRelationChanges(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Post', 'user_id' => null]);
		$session->getRecords()->add($child);
		$postRepresentation = $this->representation(['id' => 5, 'title' => 'Post', 'user_id' => null]);
		$ownerRepresentation = $this->representation(['name' => 'Owner']);
		$this->adoptWithRecord($session, $ownerRepresentation, $this->ownerTemplateSchemaWithPosts($users, $posts), $owner);
		$this->adoptWithRecord($session, $postRepresentation, $this->postTemplateSchemaFor($posts), $child);

		$session->relation($ownerRepresentation, 'posts')->attach($postRepresentation);
		$syncResult = $session->sync();
		$session->flush();

		self::assertCount(1, $syncResult->getRelationChanges());
		self::assertCount(1, $executor->getCommands());
		$collection = $session->getRelations()->get($owner, 'posts');
		self::assertInstanceOf(ToManyRelationState::class, $collection);
		self::assertSame([$child], $collection->getItems());
		self::assertFalse($collection->hasChanges());
	}

	public function testAddingNewChildToPartiallyLoadedHasManyFlushesWithoutDeletingUnknownChildren(): void
	{
		[$users, $posts] = $this->usersWithDefaultHasManyPosts();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$newChildRecord = RecordState::new($posts, ['title' => 'New child', 'user_id' => null]);
		$session->getRecords()->add($newChildRecord);
		$collection = new ToManyRelationState($owner, 'posts');
		$session->getRelations()->add($collection);

		$collection->add($newChildRecord);
		$session->flush();
		$session->flush();

		self::assertTrue($collection->isPartiallyLoaded());
		self::assertFalse($collection->hasChanges());
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof InsertCommand) {
			self::fail('Expected an insert command for the new child.');
		}

		self::assertSame($posts, $command->getCollection());
		self::assertSame(['title' => 'New child', 'user_id' => 10], $command->getValues());
	}

	public function testRemovingKnownChildFromPartiallyLoadedHasManyOnlyDetachesThatChild(): void
	{
		[$users, $posts] = $this->usersWithNullablePosts();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'title' => 'Known child', 'user_id' => 10]);
		$session->getRecords()->add($child);
		$collection = new ToManyRelationState(
			$owner,
			'posts',
			[$child],
		);
		$session->getRelations()->add($collection);

		$collection->remove($child);
		$session->flush();
		$session->flush();

		self::assertTrue($collection->isPartiallyLoaded());
		self::assertFalse($collection->hasChanges());
		self::assertSame([], $collection->getItems());
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof UpdateCommand) {
			self::fail('Expected an update command detaching only the known child.');
		}

		self::assertSame($posts, $command->getCollection());
		self::assertSame(['id' => 5], $command->getIdentity());
		self::assertSame(['user_id' => null], $command->getChanges());
	}

	public function testNewRootWithExistingBelongsToAndMixedManyToManyItemsFlushesInDependencyOrder(): void
	{
		[$posts, $users, $tags, $through] = $this->postsWithAuthorAndTags();
		$executor = new RecordingCommandExecutor(results: [
			new CommandResult(1, ['id' => 50]),
			new CommandResult(1, ['id' => 7]),
			new CommandResult(1),
			new CommandResult(1),
		]);
		$session = new Session($executor);
		$author = $session->identify($users, ['id' => 10]);
		$existingTag = $session->identify($tags, ['id' => 3]);
		$newTag = $this->representation(['id' => null, 'label' => 'New']);
		$post = $this->representation([
			'id' => null,
			'title' => 'Draft',
			'author_id' => null,
			'author' => $author,
			'tags' => [$existingTag, $newTag],
		]);

		$session->sync($post, $this->postSchemaWithAuthorAndTags($posts, $users, $tags));
		$session->flush();

		self::assertCount(4, $executor->getCommands());
		$postInsert = $executor->getCommands()[0];
		$newTagInsert = $executor->getCommands()[1];
		$existingTagLink = $executor->getCommands()[2];
		$newTagLink = $executor->getCommands()[3];
		self::assertInstanceOf(InsertCommand::class, $postInsert);
		self::assertSame($posts, $postInsert->getCollection());
		self::assertSame(['title' => 'Draft', 'author_id' => 10], $postInsert->getValues());
		self::assertInstanceOf(InsertCommand::class, $newTagInsert);
		self::assertSame($tags, $newTagInsert->getCollection());
		self::assertSame(['label' => 'New'], $newTagInsert->getValues());
		self::assertInstanceOf(InsertCommand::class, $existingTagLink);
		self::assertSame($through, $existingTagLink->getCollection());
		self::assertSame(['post_id' => 50, 'tag_id' => 3], $existingTagLink->getValues());
		self::assertInstanceOf(InsertCommand::class, $newTagLink);
		self::assertSame($through, $newTagLink->getCollection());
		self::assertSame(['post_id' => 50, 'tag_id' => 7], $newTagLink->getValues());
	}

	public function testAddingNewChildToPartiallyLoadedCompositeHasManyFlushesWithoutDeletingUnknownChildren(): void
	{
		[$owners, $children] = $this->compositeOwnersWithChildren();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($owners->getKey(['tenant_id' => 7, 'user_id' => 10]), [
			'tenant_id' => 7,
			'user_id' => 10,
			'name' => 'Owner',
		]);
		$session->getRecords()->add($owner);
		$newChildRecord = RecordState::new($children, [
			'label' => 'Composite child',
			'tenant_ref' => null,
			'user_ref' => null,
		]);
		$session->getRecords()->add($newChildRecord);
		$collection = new ToManyRelationState($owner, 'children');
		$session->getRelations()->add($collection);

		$collection->add($newChildRecord);
		$session->flush();
		$session->flush();

		self::assertTrue($collection->isPartiallyLoaded());
		self::assertFalse($collection->hasChanges());
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof InsertCommand) {
			self::fail('Expected an insert command for the new composite child.');
		}

		self::assertSame($children, $command->getCollection());
		self::assertSame(['label' => 'Composite child', 'tenant_ref' => 7, 'user_ref' => 10], $command->getValues());
	}

	public function testRemovingIdentifiedChildFromUnloadedManyToManyUnlinksWithoutLoadingCollection(): void
	{
		[$users, $tags, $through] = $this->usersWithTags();
		$executor = new RecordingCommandExecutor();
		$session = new Session($executor);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Owner']);
		$session->getRecords()->add($owner);
		$tag = $session->identify($tags, 3);
		$collection = new ToManyRelationState($owner, 'tags');
		$session->getRelations()->add($collection);

		$session->relation($owner, 'tags')->detach($tag);
		$session->flush();
		$session->flush();

		self::assertFalse($collection->isFullyLoaded());
		self::assertFalse($collection->hasChanges());
		self::assertCount(1, $executor->getCommands());
		$command = $executor->getCommands()[0];
		if (! $command instanceof DeleteCommand) {
			self::fail('Expected a through delete command.');
		}

		self::assertSame($through, $command->getCollection());
		self::assertSame(['user_id' => 10, 'tag_id' => 3], $command->getIdentity());
	}

	public function testSessionSourceDoesNotMentionDeferredOrmRuntimeConcepts(): void
	{
		$source = file_get_contents(__DIR__ . '/../../src/ORM/Session.php');

		self::assertIsString($source);
		self::assertStringNotContainsString('EntityManager', $source);
		self::assertStringNotContainsString('UnitOfWork', $source);
		self::assertStringNotContainsString('Repository', $source);
		self::assertStringNotContainsString('Transaction', $source);
		self::assertStringNotContainsString('SQL', $source);
		self::assertStringNotContainsString('Database', $source);
	}

	private function templateSchema(): RepresentationSchema
	{
		$schema = new RepresentationSchema($this->users());
		$schema->addField(new RepresentationFieldSchema('name', $this->users(), 'name'));

		return $schema;
	}

	private function ownerTemplateSchemaWithPosts(CollectionInterface $users, CollectionInterface $posts): RepresentationSchema
	{
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$schema->addRelation(new RepresentationRelationSchema(
			'posts',
			$users,
			'posts',
			$this->postTemplateSchemaFor($posts),
			false
		));

		return $schema;
	}

	private function ownerTemplateSchemaWithProfile(CollectionInterface $users, CollectionInterface $profiles): RepresentationSchema
	{
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$schema->addRelation(new RepresentationRelationSchema(
			'profile',
			$users,
			'profile',
			$this->profileTemplateSchemaFor($profiles)
		));

		return $schema;
	}

	private function postTemplateSchemaWithAuthor(CollectionInterface $posts, CollectionInterface $users): RepresentationSchema
	{
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));
		$schema->addRelation(new RepresentationRelationSchema(
			'author',
			$posts,
			'author',
			$this->userTemplateSchemaFor($users)
		));

		return $schema;
	}

	private function userTemplateSchemaFor(CollectionInterface $users): RepresentationSchema
	{
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('id', $users, 'id'));
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));

		return $schema;
	}

	private function postTemplateSchemaFor(CollectionInterface $posts): RepresentationSchema
	{
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('id', $posts, 'id'));
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));
		$schema->addField(new RepresentationFieldSchema('user_id', $posts, 'user_id'));

		return $schema;
	}

	private function profileTemplateSchemaFor(CollectionInterface $profiles): RepresentationSchema
	{
		$schema = new RepresentationSchema($profiles);
		$schema->addField(new RepresentationFieldSchema('id', $profiles, 'id'));
		$schema->addField(new RepresentationFieldSchema('label', $profiles, 'label'));
		$schema->addField(new RepresentationFieldSchema('user_id', $profiles, 'user_id'));

		return $schema;
	}

	private function changedToManyRelationState(RecordState $owner, ?Session $session = null): ToManyRelationState
	{
		$posts = $this->posts();
		$target = $session !== null
			? RecordState::clean($posts->getKey(900), ['id' => 900])
			: RecordState::new($posts);
		$session?->getRecords()->add($target);
		$collection = new ToManyRelationState($owner, 'posts');
		$collection->add($target);

		return $collection;
	}

	private function changedToOneRelationState(RecordState $owner, ?Session $session = null): ToOneRelationState
	{
		$profiles = $this->profiles();
		$target = $session !== null
			? RecordState::clean($profiles->getKey(900), ['id' => 900])
			: RecordState::new($profiles);
		$session?->getRecords()->add($target);
		$reference = new ToOneRelationState($owner, 'profile');
		$reference->set($target);

		return $reference;
	}

	private function schemaFor(RecordState $record): RepresentationSchema
	{
		$schema = new RepresentationSchema($record->getCollection());
		foreach (array_keys($record->getValues()) as $field) {
			$field = (string) $field;
			$schema->addField(new RepresentationFieldSchema($field, $record->getCollection(), $field));
		}

		return $schema;
	}

	private function tagTemplateSchemaFor(CollectionInterface $tags): RepresentationSchema
	{
		$schema = new RepresentationSchema($tags);
		$schema->addField(new RepresentationFieldSchema('id', $tags, 'id'));
		$schema->addField(new RepresentationFieldSchema('label', $tags, 'label'));

		return $schema;
	}

	private function postSchemaWithAuthorAndTags(
		CollectionInterface $posts,
		CollectionInterface $users,
		CollectionInterface $tags,
	): RepresentationSchema {
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('id', $posts, 'id'));
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));
		$schema->addField(new RepresentationFieldSchema('author_id', $posts, 'author_id'));
		$schema->addRelation(new RepresentationRelationSchema(
			'author',
			$posts,
			'author',
			$this->userTemplateSchemaFor($users)
		));
		$schema->addRelation(new RepresentationRelationSchema(
			'tags',
			$posts,
			'tags',
			$this->tagTemplateSchemaFor($tags),
			false
		));

		return $schema;
	}

	private function compositeChildSchemaFor(CollectionInterface $children): RepresentationSchema
	{
		$schema = new RepresentationSchema($children);
		$schema->addField(new RepresentationFieldSchema('label', $children, 'label'));
		$schema->addField(new RepresentationFieldSchema('tenant_ref', $children, 'tenant_ref'));
		$schema->addField(new RepresentationFieldSchema('user_ref', $children, 'user_ref'));

		return $schema;
	}

	private function usersWithPosts(): CollectionInterface
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('title', 'string')->end()->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('id')
			->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		return $users;
	}

	private function usersWithProfile(): CollectionInterface
	{
		$definitions = new Definitions();
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end()->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasOne('profile', 'profiles')
			->innerKey('id')
			->outerKey('user_id')
			->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		return $users;
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function usersWithTags(): array
	{
		$definitions = new Definitions();
		$definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->end();
		$definitions->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('tags');

		self::assertInstanceOf(M2MRelation::class, $relation);
		$tags = $registry->getCollection('tags');
		$through = $registry->getCollection('user_tag');
		self::assertInstanceOf(CollectionInterface::class, $tags);
		self::assertInstanceOf(CollectionInterface::class, $through);

		return [$users, $tags, $through];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function usersWithNullablePosts(): array
	{
		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end()
			->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->nullable(true);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		self::assertInstanceOf(CollectionInterface::class, $posts);

		return [$users, $posts];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface, 2: CollectionInterface, 3: CollectionInterface}
	 */
	private function postsWithAuthorAndTags(): array
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->end();
		$definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->end();
		$definitions->collection('post_tag')
			->field('post_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('author_id', 'int')->end();
		$posts->belongsTo('author', 'users')->innerKey('author_id')->outerKey('id');
		$posts->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('post_tag')
				->innerKey('post_id')
				->outerKey('tag_id')
				->end();
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$relation = $posts->getRelation('tags');

		self::assertInstanceOf(M2MRelation::class, $relation);
		$users = $registry->getCollection('users');
		$tags = $registry->getCollection('tags');
		$through = $registry->getCollection('post_tag');
		self::assertInstanceOf(CollectionInterface::class, $users);
		self::assertInstanceOf(CollectionInterface::class, $tags);
		self::assertInstanceOf(CollectionInterface::class, $through);

		return [$posts, $users, $tags, $through];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function compositeOwnersWithChildren(): array
	{
		$definitions = new Definitions();
		$children = $definitions->collection('children')
			->primaryKey('tenant_ref', 'user_ref')
			->field('label', 'string')->end()
			->field('tenant_ref', 'int')->end()
			->field('user_ref', 'int')->end();
		$owners = $definitions->collection('owners')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('name', 'string')->end();
		$owners->hasMany('children', 'children')
			->innerKey(['tenant_id', 'user_id'])
			->outerKey(['tenant_ref', 'user_ref']);
		$registry = $definitions->build();
		$children = $registry->getCollection('children');
		$owners = $registry->getCollection('owners');

		return [$owners, $children];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function usersWithDefaultHasManyPosts(): array
	{
		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end()
			->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		self::assertInstanceOf(CollectionInterface::class, $posts);

		return [$users, $posts];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function usersWithDefaultHasOneProfile(): array
	{
		$definitions = new Definitions();
		$definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->end()
			->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$profiles = $registry->getCollection('profiles');
		self::assertInstanceOf(CollectionInterface::class, $profiles);

		return [$users, $profiles];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function postsWithDefaultBelongsToAuthor(): array
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->end();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('author_id', 'int')->end();
		$posts->belongsTo('author', 'users')->innerKey('author_id')->outerKey('id');
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);

		return [$posts, $users];
	}

	private function compositeMemberships(): CollectionInterface
	{
		return (new Definitions())
			->collection('memberships')
			->primaryKey('user_id', 'group_id')
			->field('user_id', 'int')->end()
			->field('group_id', 'int')->end()
			->end()->build()->getCollection('memberships');
	}
}

final class SessionMappedUser
{
	/** @param list<object> $posts */
	public function __construct(
		private int $id,
		private string $displayName,
		private ?object $profile = null,
		private array $posts = [],
	) {
	}

	public function getId(): int
	{
		return $this->id;
	}

	public function getName(): string
	{
		return $this->displayName;
	}

	public function getProfile(): ?object
	{
		return $this->profile;
	}

	/** @return list<object> */
	public function getPosts(): array
	{
		return $this->posts;
	}

	public function rename(string $name): void
	{
		$this->displayName = $name;
	}
}

final class SessionUserMapper implements MapperInterface
{
	public static function canMap(mixed $source, MappingOptions $options): bool
	{
		return $source instanceof SessionMappedUser;
	}

	public function map(MappingBranch $context): mixed
	{
		/** @var SessionMappedUser $user */
		$user = $context->getSource();
		$context->write('id', $user->getId());
		$context->write('name', $user->getName());
		$context->write('profile', $user->getProfile());
		$context->write('posts', $user->getPosts());

		return $context->getResult();
	}
}
