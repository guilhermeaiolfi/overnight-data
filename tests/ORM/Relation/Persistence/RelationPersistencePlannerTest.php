<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Relation\Persistence;

use ON\Data\Database\Pdo\PdoConnection;
use ON\Data\Database\Sql\SqlCommandExecutor;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\ORM\Exception\RelationPersistenceException;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Exception\UnexpectedAffectedRowsException;
use ON\Data\ORM\Persistence\ChangeSet;
use ON\Data\ORM\Persistence\CommandExecutor;
use ON\Data\ORM\Persistence\FlushCompiler;
use ON\Data\ORM\Persistence\FlushExecutor;
use ON\Data\ORM\Persistence\FlushPlan;
use ON\Data\ORM\Persistence\RowEffect;
use ON\Data\ORM\Persistence\RowEffectOperation;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Relation\RelationChange;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Relation\ToManyRelationChange;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Relation\ToOneRelationState;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\CustomMutableRelation;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Support\Relation\RecordingRelationPersistencePlanner;

final class RelationPersistencePlannerTest extends TestCase
{
	use OrmFixture;

	protected function setUp(): void
	{
		RecordingRelationPersistencePlanner::reset();
	}

	public function testNoChangedRelationsReturnsEmptyPlan(): void
	{
		$plan = $this->compile();

		self::assertSame([], $plan->getChangeSet()->getRelationChanges());
		self::assertSame([], $plan->getWrites());
	}

	public function testChangedRelationWithNoPlannerThrows(): void
	{
		$users = $this->registryWithRelation(useCustomRelation: true)->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);
		$owner = RecordState::new($users);
		$records = new RecordStateStore();
		$records->add($owner);
		$collection = $this->changedToManyRelationState($owner, $records);
		$manyStates = new RelationStateStore();
		$manyStates->add($collection);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('no configured persistence planner');

		$this->compile($manyStates, records: $records);
	}

	public function testChangedRelationWithMissingDefinitionThrows(): void
	{
		$users = (new Definitions())->collection('users')->primaryKey('id')->field('id', 'int')->end()
			->end()->build()->getCollection('users');
		$owner = RecordState::new($users);
		$records = new RecordStateStore();
		$records->add($owner);
		$collection = $this->changedToManyRelationState($owner, $records);
		$manyStates = new RelationStateStore();
		$manyStates->add($collection);

		$this->expectException(RelationPersistenceException::class);
		$this->expectExceptionMessage('no relation definition');

		$this->compile($manyStates, records: $records);
	}

	public function testChangedRelationWithPlannerInvokesPlannerWithRelationAndRelationChange(): void
	{
		$registry = $this->registryWithRelation(RecordingRelationPersistencePlanner::class);
		$users = $registry->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);
		$owner = RecordState::new($users);
		$records = new RecordStateStore();
		$records->add($owner);
		$collection = $this->changedToManyRelationState($owner, $records);
		$manyStates = new RelationStateStore();
		$manyStates->add($collection);

		$plan = $this->compile($manyStates, records: $records);

		self::assertSame(1, RecordingRelationPersistencePlanner::$calls);
		self::assertCount(1, RecordingRelationPersistencePlanner::$collections);
		self::assertSame($owner->getStateHash(), RecordingRelationPersistencePlanner::$collections[0]->getOwner()->getStateHash());
		self::assertSame($users->getRelations()->get('posts'), RecordingRelationPersistencePlanner::$relations[0]);
		self::assertCount(1, $plan->getChangeSet()->getRelationChanges());
	}

	public function testPlannerCanEmitUniqueInsertEffects(): void
	{
		RecordingRelationPersistencePlanner::$addCommand = true;
		$registry = $this->registryWithRelation(RecordingRelationPersistencePlanner::class);
		$users = $registry->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);
		$owner = RecordState::clean($users->getKey(1), ['id' => 1, 'name' => 'Ada']);
		$records = new RecordStateStore();
		$records->add($owner);
		$manyStates = new RelationStateStore();
		$manyStates->add($this->changedToManyRelationState($owner, $records));

		$plan = $this->compile($manyStates, records: $records);

		self::assertCount(1, $plan->getWrites());
		self::assertSame(RowEffectOperation::Insert, $plan->getWrites()[0]->operation);
		self::assertSame(['id' => 999], $plan->getWrites()[0]->values);
	}

	public function testChangedReferenceIsPlanned(): void
	{
		$registry = $this->registryWithOneRelation(RecordingRelationPersistencePlanner::class);
		$users = $registry->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);
		$owner = RecordState::new($users);
		$records = new RecordStateStore();
		$records->add($owner);
		$reference = $this->changedToOneRelationState($owner, records: $records);
		$oneStates = new RelationStateStore();
		$oneStates->add($reference);

		$plan = $this->compile(oneStates: $oneStates, records: $records);

		self::assertSame(1, RecordingRelationPersistencePlanner::$calls);
		self::assertCount(1, $plan->getChangeSet()->getRelationChanges());
		self::assertSame($plan->getChangeSet()->getRelationChanges()[0], RecordingRelationPersistencePlanner::$changes[0]);
	}

	public function testChangedCollectionsAndReferencesFromUnifiedStoreArePlannedInStoreOrder(): void
	{
		$registry = $this->registryWithManyAndOneRelations();
		$users = $registry->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);
		$owner = RecordState::new($users);
		$records = new RecordStateStore();
		$records->add($owner);
		$collection = $this->changedToManyRelationState($owner, $records);
		$reference = $this->changedToOneRelationState($owner, records: $records);
		$relations = new RelationStateStore();
		$relations->add($collection);
		$relations->add($reference);

		$plan = $this->compile($relations, records: $records);

		self::assertCount(2, $plan->getChangeSet()->getRelationChanges());
		self::assertSame($plan->getChangeSet()->getRelationChanges(), RecordingRelationPersistencePlanner::$changes);
	}

	public function testSameOwnerAndRelationCannotBePlannedAsBothCollectionAndReference(): void
	{
		$users = $this->registryWithRelation(RecordingRelationPersistencePlanner::class)->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);
		$owner = RecordState::new($users);
		$relations = new RelationStateStore();
		$relations->add($this->changedToManyRelationState($owner));

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('already tracked');
		$this->expectExceptionMessage('posts');

		$relations->add($this->changedToOneRelationState($owner, 'posts'));
	}

	public function testUnchangedReferencesAreSkipped(): void
	{
		$registry = $this->registryWithOneRelation(RecordingRelationPersistencePlanner::class);
		$users = $registry->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);
		$owner = RecordState::new($users);
		$reference = new ToOneRelationState($owner, 'profile');
		$oneStates = new RelationStateStore();
		$oneStates->add($reference);

		$plan = $this->compile(oneStates: $oneStates, records: $this->records($owner));

		self::assertSame(0, RecordingRelationPersistencePlanner::$calls);
		self::assertSame([], $plan->getChangeSet()->getRelationChanges());
	}

	public function testChangedM2MRelationWithDefaultPlannerProducesThroughWrite(): void
	{
		[$users, $tags, $through] = $this->registryWithM2MRelation();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($tags->getKey(3), ['id' => 3]);
		$collection = new ToManyRelationState($owner, 'tags');
		$collection->add($target);
		$manyStates = new RelationStateStore();
		$manyStates->add($collection);

		$plan = $this->compile(
			$manyStates,
			records: $this->records($owner, $target),
		);

		self::assertCount(1, $plan->getWrites());
		$write = $plan->getWrites()[0];
		self::assertSame(RowEffectOperation::Insert, $write->operation);
		self::assertSame($through, $write->collection);
		self::assertSame(10, $write->values['user_id']->resolve());
		self::assertSame(3, $write->values['tag_id']->resolve());
	}

	public function testChangedHasManyRelationWithDefaultPlannerProducesChildUpdateWrite(): void
	{
		[$users, $posts] = $this->registryWithHasManyRelation();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$child = RecordState::clean($posts->getKey(5), ['id' => 5, 'user_id' => null]);
		$collection = new ToManyRelationState($owner, 'posts');
		$collection->add($child);
		$manyStates = new RelationStateStore();
		$manyStates->add($collection);

		$plan = $this->compile(
			$manyStates,
			records: $this->records($owner, $child),
		);

		// Pure planning does not mutate RecordState in place.
		self::assertNull($child->getValue('user_id'));
		self::assertCount(1, $plan->getWrites());
		self::assertSame(RowEffectOperation::Update, $plan->getWrites()[0]->operation);
		self::assertSame(10, $plan->getWrites()[0]->values['user_id']->resolve());
	}

	public function testChangedBelongsToReferenceWithDefaultPlannerProducesOwnerUpdateWrite(): void
	{
		[$posts, $users] = $this->registryWithBelongsToRelation();
		$owner = RecordState::clean($posts->getKey(5), ['id' => 5, 'author_id' => null]);
		$target = RecordState::clean($users->getKey(10), ['id' => 10]);
		$reference = new ToOneRelationState($owner, 'author');
		$reference->set($target);
		$oneStates = new RelationStateStore();
		$oneStates->add($reference);

		$plan = $this->compile(
			oneStates: $oneStates,
			records: $this->records($owner, $target),
		);

		self::assertNull($owner->getValue('author_id'));
		self::assertCount(1, $plan->getWrites());
		self::assertSame(10, $plan->getWrites()[0]->values['author_id']->resolve());
	}

	public function testChangedHasOneReferenceWithDefaultPlannerProducesTargetUpdateWrite(): void
	{
		[$users, $profiles] = $this->registryWithDefaultHasOneRelation();
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$target = RecordState::clean($profiles->getKey(5), ['id' => 5, 'user_id' => null]);
		$reference = ToOneRelationState::known($owner, 'profile');
		$reference->set($target);
		$oneStates = new RelationStateStore();
		$oneStates->add($reference);

		$plan = $this->compile(
			oneStates: $oneStates,
			records: $this->records($owner, $target),
		);

		self::assertNull($target->getValue('user_id'));
		self::assertCount(1, $plan->getWrites());
		self::assertSame(10, $plan->getWrites()[0]->values['user_id']->resolve());
	}

	public function testPlannerDoesNotClearToManyRelationStateChanges(): void
	{
		$registry = $this->registryWithRelation(RecordingRelationPersistencePlanner::class);
		$users = $registry->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$records = new RecordStateStore();
		$records->add($owner);
		$collection = $this->changedToManyRelationState($owner, $records);
		$manyStates = new RelationStateStore();
		$manyStates->add($collection);

		$this->compile($manyStates, records: $records);

		self::assertTrue($collection->hasChanges());
	}

	public function testCompileDoesNotExecuteCommands(): void
	{
		RecordingRelationPersistencePlanner::$addCommand = true;
		$registry = $this->registryWithRelation(RecordingRelationPersistencePlanner::class);
		$users = $registry->getCollection('users');
		self::assertInstanceOf(CollectionInterface::class, $users);
		$owner = RecordState::clean($users->getKey(10), ['id' => 10]);
		$records = new RecordStateStore();
		$records->add($owner);
		$manyStates = new RelationStateStore();
		$manyStates->add($this->changedToManyRelationState($owner, $records));

		$plan = $this->compile($manyStates, records: $records);

		self::assertCount(1, $plan->getWrites());
		self::assertSame(1, RecordingRelationPersistencePlanner::$calls);
	}

	public function testPlannerSourceStaysRelationGeneric(): void
	{
		$source = file_get_contents(__DIR__ . '/../../../../src/ORM/Relation/Persistence/RelationPersistencePlanner.php');

		self::assertIsString($source);
		self::assertStringNotContainsString('M2MRelation', $source);
		self::assertStringNotContainsString('HasManyRelation', $source);
		self::assertStringNotContainsString('HasOneRelation', $source);
		self::assertStringNotContainsString('BelongsToRelation', $source);
		self::assertStringNotContainsString('HasManyPersistencePlanner', $source);
		self::assertStringNotContainsString('HasOnePersistencePlanner', $source);
		self::assertStringNotContainsString('BelongsToPersistencePlanner', $source);
		self::assertStringNotContainsString('getThrough', $source);
		self::assertStringNotContainsString('InsertCommand', $source);
		self::assertStringNotContainsString('DeleteCommand', $source);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testPlannerRowEffectWhereConditionsMergeWithRecordEditsDuringFlush(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, user_id INTEGER)');
		$pdo->exec("INSERT INTO users VALUES (10, 'Alice')");
		$pdo->exec("INSERT INTO posts VALUES (1, 'Post 1', 10)");
		$pdo->exec("INSERT INTO posts VALUES (2, 'Stolen', 99)");

		$definitions = new Definitions();
		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('user_id')
			->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');
		self::assertInstanceOf(CollectionInterface::class, $posts);

		$owner = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Alice']);
		$ownedPost = RecordState::clean($posts->getKey(1), ['id' => 1, 'title' => 'Post 1', 'user_id' => 10]);
		$foreignPost = RecordState::clean($posts->getKey(2), ['id' => 2, 'title' => 'Stolen', 'user_id' => 99]);

		RecordingRelationPersistencePlanner::$effectsCallback = static function (
			RelationInterface $relation,
			RelationChange $change,
		): iterable {
			if (! $change instanceof ToManyRelationChange) {
				return [];
			}

			$effects = [];
			foreach ($change->getAdded() as $child) {
				$effect = RowEffect::update($child, ['title' => $child->getValue('title')]);
				$effects[] = $effect->where($effect->field('user_id')->eq($change->getOwner()->getValue('id')));
			}

			return $effects;
		};

		// Case 1: matching owner precondition allows update during flush.
		$ownedPost->setValue('title', 'Post 1 Renamed');
		$many = ToManyRelationState::partial($owner, 'posts');
		$many->add($ownedPost);

		$relations = new RelationStateStore();
		$relations->add($many);
		$records = new RecordStateStore();
		$records->add($owner);
		$records->add($ownedPost);

		$flusher = new FlushExecutor(new CommandExecutor(new SqlCommandExecutor(new PdoConnection($pdo))));
		$flusher->flush($this->context(records: $records, manyStates: $relations));

		self::assertSame('Post 1 Renamed', $pdo->query('SELECT title FROM posts WHERE id = 1')->fetchColumn());

		// Case 2: non-matching owner precondition causes affected-rows check to fail and rolls back.
		$foreignPost->setValue('title', 'Hijacked');
		$many->add($foreignPost);
		$records->add($foreignPost);

		try {
			$flusher->flush($this->context(records: $records, manyStates: $relations));
			self::fail('Expected UnexpectedAffectedRowsException when RowEffect guard fails.');
		} catch (UnexpectedAffectedRowsException) {
		}

		self::assertSame('Stolen', $pdo->query('SELECT title FROM posts WHERE id = 2')->fetchColumn());
		self::assertTrue($foreignPost->isDirty());
	}

	private function compile(
		?RelationStateStore $manyStates = null,
		?RelationStateStore $oneStates = null,
		?RecordStateStore $records = null,
		?RepresentationStateStore $representations = null,
	): FlushPlan {
		$relations = $manyStates ?? new RelationStateStore();
		if ($oneStates !== null && $oneStates !== $relations) {
			foreach ($oneStates->getAll() as $relation) {
				$relations->add($relation);
			}
		}

		$context = $this->context(
			$representations,
			$records,
			$relations,
		);

		return (new FlushCompiler())->compile(ChangeSet::capture($context));
	}

	private function registryWithRelation(?string $planner = null, bool $useCustomRelation = false): Registry
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('title', 'string')->end()->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$relation = $useCustomRelation
			? $users->relation('posts', CustomMutableRelation::class)->collection('posts')
			: $users->hasMany('posts', 'posts')->innerKey('id')->outerKey('id');
		if ($planner !== null) {
			$relation->persistencePlanner($planner);
		}

		return $definitions->build();
	}

	private function registryWithOneRelation(?string $planner = null): Registry
	{
		$definitions = new Definitions();
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end()->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$relation = $users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id');
		if ($planner !== null) {
			$relation->persistencePlanner($planner);
		}

		return $definitions->build();
	}

	private function registryWithManyAndOneRelations(): Registry
	{
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')->field('id', 'int')->end()->field('title', 'string')->end()->end();
		$definitions->collection('profiles')->primaryKey('id')->field('id', 'int')->end()->field('user_id', 'int')->end()->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->hasMany('posts', 'posts')
			->innerKey('id')
			->outerKey('id')
			->persistencePlanner(RecordingRelationPersistencePlanner::class);
		$users->hasOne('profile', 'profiles')
			->innerKey('id')
			->outerKey('user_id')
			->persistencePlanner(RecordingRelationPersistencePlanner::class);

		return $definitions->build();
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function registryWithHasManyRelation(): array
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$users = $registry->getCollection('users');

		return [$users, $posts];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function registryWithBelongsToRelation(): array
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_id', 'int')->end();
		$posts->belongsTo('author', 'users')->innerKey('author_id')->outerKey('id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');

		return [$posts, $users];
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface}
	 */
	private function registryWithDefaultHasOneRelation(): array
	{
		$definitions = new Definitions();
		$profiles = $definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_id', 'int')->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id');
		$registry = $definitions->build();
		$profiles = $registry->getCollection('profiles');
		$users = $registry->getCollection('users');

		return [$users, $profiles];
	}

	private function changedToManyRelationState(RecordState $owner, ?RecordStateStore $records = null): ToManyRelationState
	{
		$posts = $this->posts();
		$target = $records !== null
			? RecordState::clean($posts->getKey(900), ['id' => 900])
			: RecordState::new($posts);
		$records?->add($target);
		$collection = new ToManyRelationState($owner, 'posts');
		$collection->add($target);

		return $collection;
	}

	private function changedToOneRelationState(
		RecordState $owner,
		string $relationName = 'profile',
		?RecordStateStore $records = null,
	): ToOneRelationState {
		$posts = $this->posts();
		$target = $records !== null
			? RecordState::clean($posts->getKey(901), ['id' => 901])
			: RecordState::new($posts);
		$records?->add($target);
		$reference = new ToOneRelationState($owner, $relationName);
		$reference->set($target);

		return $reference;
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function registryWithM2MRelation(): array
	{
		$definitions = new Definitions();
		$definitions->collection('tags')->primaryKey('id')->field('id', 'int')->end()->end();
		$definitions->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end();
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

	private function schemaFor(RecordState $record): RepresentationSchema
	{
		$schema = new RepresentationSchema($record->getCollection());
		foreach (array_keys($record->getValues()) as $field) {
			$field = (string) $field;
			$schema->addField(new RepresentationFieldSchema($field, $record->getCollection(), $field));
		}

		return $schema;
	}
}
