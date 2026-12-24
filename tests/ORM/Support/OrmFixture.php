<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Support;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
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
}
