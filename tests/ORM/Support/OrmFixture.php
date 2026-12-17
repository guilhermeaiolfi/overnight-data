<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Support;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Record\RecordStateStore;
use ON\Data\ORM\Relation\RelationStateStore;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Representation\State\RepresentationStateStore;
use ON\Data\ORM\Session;
use ON\Data\ORM\SessionContext;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationSchema;
use stdClass;

trait OrmFixture
{
	/**
	 * @param array<string, mixed> $values
	 */
	protected function representation(array $values): stdClass
	{
		$representation = new stdClass();
		foreach ($values as $path => $value) {
			$representation->{$path} = $value;
		}

		return $representation;
	}

	protected function representations(RepresentationState ...$states): RepresentationStateStore
	{
		$store = new RepresentationStateStore();
		foreach ($states as $state) {
			RepresentationStateObjectRegistry::addTo($store, $state);
		}

		return $store;
	}

	protected function records(RecordState ...$records): RecordStateStore
	{
		$store = new RecordStateStore();
		foreach ($records as $record) {
			$store->add($record);
		}

		return $store;
	}

	protected function context(
		?RepresentationStateStore $representations = null,
		?RecordStateStore $records = null,
		?RelationStateStore $manyStates = null,
		?RelationStateStore $oneStates = null,
	): SessionContext {
		$relations = $manyStates ?? $oneStates ?? new RelationStateStore();
		if ($oneStates !== null && $oneStates !== $relations) {
			foreach ($oneStates->getAll() as $relation) {
				$relations->add($relation);
			}
		}

		return new SessionContext(
			$records,
			$representations,
			$relations
		);
	}

	protected function adoptWithRecord(
		Session $session,
		object $representation,
		RepresentationSchema $schema,
		RecordState $record,
	): RepresentationState {
		return $session->adopt(
			$representation,
			RepresentationState::fromRecords($schema, [
				RepresentationFieldSchema::sourcePathKey([]) => $record,
			]),
		);
	}

	protected function ormRegistry(): Registry
	{
		$definitions = new Definitions();
		$definitions->collection('users')
			->primaryKey('id')
			->field('tenant_id', 'int')->end()
			->field('id', 'int')->end()
			->field('name', 'string')->end()
			->field('email', 'string')->end()
			->field('user_id', 'int')->end()
			->field('manager_id', 'int')->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end()
			->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id')->end()
			->hasMany('reports', 'users')->innerKey('id')->outerKey('manager_id')->end()
			->belongsTo('manager', 'users')->innerKey('manager_id')->outerKey('id')->nullable(true)->end()
			->end();

		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('body', 'string')->end()
			->field('user_id', 'int')->end()
			->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id')->end()
			->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id')->end()
			->hasMany('tags', 'tags')->innerKey('id')->outerKey('post_id')->end()
			->end();

		$definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->end()
			->belongsTo('user', 'users')->innerKey('user_id')->outerKey('id')->end()
			->end();

		$definitions->collection('comments')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('body', 'string')->end()
			->field('post_id', 'int')->end()
			->end();

		$definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('post_id', 'int')->end()
			->end();

		return $definitions->build();
	}

	protected function users(): CollectionInterface
	{
		return $this->ormRegistry()->getCollection('users');
	}

	protected function posts(): CollectionInterface
	{
		return $this->ormRegistry()->getCollection('posts');
	}

	protected function profiles(): CollectionInterface
	{
		return $this->ormRegistry()->getCollection('profiles');
	}

	protected function comments(): CollectionInterface
	{
		return $this->ormRegistry()->getCollection('comments');
	}

	protected function userSchema(): RepresentationSchema
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));

		return $schema;
	}

	protected function userSchemaWithId(): RepresentationSchema
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('id', $users, 'id'));
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));

		return $schema;
	}

	protected function postSchema(): RepresentationSchema
	{
		$posts = $this->posts();
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));

		return $schema;
	}

	protected function postSchemaWithId(): RepresentationSchema
	{
		$posts = $this->posts();
		$schema = new RepresentationSchema($posts);
		$schema->addField(new RepresentationFieldSchema('id', $posts, 'id'));
		$schema->addField(new RepresentationFieldSchema('title', $posts, 'title'));

		return $schema;
	}

	protected function profileSchema(): RepresentationSchema
	{
		$profiles = $this->profiles();
		$schema = new RepresentationSchema($profiles);
		$schema->addField(new RepresentationFieldSchema('label', $profiles, 'label'));

		return $schema;
	}

	protected function commentSchema(): RepresentationSchema
	{
		$comments = $this->comments();
		$schema = new RepresentationSchema($comments);
		$schema->addField(new RepresentationFieldSchema('body', $comments, 'body'));

		return $schema;
	}

	protected function userSchemaFor(RecordState $record): RepresentationSchema
	{
		$schema = new RepresentationSchema($record->getCollection());
		$schema->addField(new RepresentationFieldSchema('name', $record->getCollection(), 'name'));

		return $schema;
	}

	protected function postSchemaFor(RecordState $record): RepresentationSchema
	{
		$schema = new RepresentationSchema($record->getCollection());
		$schema->addField(new RepresentationFieldSchema('title', $record->getCollection(), 'title'));

		return $schema;
	}

	/**
	 * @param list<RecordState> $records
	 */
	protected function tracked(
		object $representation,
		RepresentationSchema $schema,
		array $records = [],
	): RepresentationState {
		return RepresentationStateObjectRegistry::remember(
			$representation,
			RepresentationState::fromRecords($schema, $this->recordsForSources($schema, $records))
		);
	}

	/**
	 * @param list<RecordState> $records
	 * @return array<string, RecordState>
	 */
	protected function recordsForSources(RepresentationSchema $schema, array $records): array
	{
		$byCollection = [];
		foreach ($records as $record) {
			$byCollection[$record->getCollection()->getName()] ??= $record;
		}

		$bindings = [];
		foreach ($schema->getFields() as $field) {
			if (isset($byCollection[$field->getCollectionName()])) {
				$bindings[$field->getSourcePathKey()] = $byCollection[$field->getCollectionName()];
			}
		}
		if ($schema->getRelations() !== [] && isset($byCollection[$schema->getCollectionName()])) {
			$bindings[''] = $byCollection[$schema->getCollectionName()];
		}

		return $bindings;
	}
}
