<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use ON\Data\Definition\Definitions;
use ON\Data\ORM\Exception\StateException;
use ON\Data\ORM\Persistence\ChangeSet;
use ON\Data\ORM\Persistence\FlushCompiler;
use ON\Data\ORM\Persistence\FlushPlan;
use ON\Data\ORM\Persistence\FlushPlanValidator;
use ON\Data\ORM\Persistence\Validation\DeletionConflictRule;
use ON\Data\ORM\Persistence\Validation\FlushPlanRuleInterface;
use ON\Data\ORM\Persistence\Validation\ImmutablePrimaryKeyRule;
use ON\Data\ORM\Persistence\Validation\ResolvableKeyReferenceRule;
use ON\Data\ORM\Record\RecordLifecycle;
use ON\Data\ORM\Record\RecordSnapshot;
use ON\Data\ORM\Relation\ToOneRelationChange;
use ON\Data\Schema\RelationLoadKnowledge;
use PHPUnit\Framework\TestCase;

final class FlushPlanValidatorTest extends TestCase
{
	public function testDefaultRulesContainExpectedBuiltInRulesInOrder(): void
	{
		$rules = FlushPlanValidator::defaultRules();

		self::assertCount(3, $rules);
		self::assertInstanceOf(DeletionConflictRule::class, $rules[0]);
		self::assertInstanceOf(ImmutablePrimaryKeyRule::class, $rules[1]);
		self::assertInstanceOf(ResolvableKeyReferenceRule::class, $rules[2]);
	}

	public function testRemovingImmutablePrimaryKeyRuleAllowsCompilingPrimaryKeyUpdate(): void
	{
		$definitions = new Definitions();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end();
		$registry = $definitions->build();
		$posts = $registry->getCollection('posts');
		$post = new RecordSnapshot(
			$posts,
			$posts->getKey(5),
			$posts->getKey(5)->getHash(),
			RecordLifecycle::DIRTY,
			['id' => 5],
			['id' => 9],
		);

		$compiler = new FlushCompiler(
			validator: new FlushPlanValidator([
				new DeletionConflictRule(),
				new ResolvableKeyReferenceRule(),
			]),
		);

		$plan = $compiler->compile(new ChangeSet([$post]));

		self::assertCount(1, $plan->getWrites());
		self::assertSame(['id' => 9], $plan->getWrites()[0]->values);
	}

	public function testCustomFlushPlanRuleCanRejectCompiledPlan(): void
	{
		$definitions = new Definitions();
		$auditLogs = $definitions->collection('audit_logs')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('message', 'string')->end();
		$registry = $definitions->build();
		$auditLogs = $registry->getCollection('audit_logs');

		$customRule = new class () implements FlushPlanRuleInterface {
			public function validate(FlushPlan $plan): void
			{
				foreach ($plan->getWrites() as $write) {
					if ($write->collection->getName() === 'audit_logs') {
						throw new StateException('Writes to audit_logs are forbidden by policy.');
					}
				}
			}
		};

		$compiler = new FlushCompiler(
			validator: new FlushPlanValidator([
				...FlushPlanValidator::defaultRules(),
				$customRule,
			]),
		);

		$log = RecordSnapshot::new($auditLogs, ['id' => 1, 'message' => 'blocked']);

		$this->expectException(StateException::class);
		$this->expectExceptionMessage('Writes to audit_logs are forbidden by policy.');

		$compiler->compile(new ChangeSet([$log]));
	}

	public function testDeletionConflictRuleRejectsWriteReferencingRemovedRecord(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$posts = $definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('author_id', 'int')->end()
			->field('title', 'string')->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$posts = $registry->getCollection('posts');

		$author = new RecordSnapshot(
			$users,
			$users->getKey(7),
			$users->getKey(7)->getHash(),
			RecordLifecycle::REMOVED,
			['id' => 7, 'name' => 'Ada'],
			['id' => 7, 'name' => 'Ada'],
		);
		$post = RecordSnapshot::new($posts, ['id' => 10, 'author_id' => $author->getValueRef('id'), 'title' => 'Hi']);

		$withoutDeleteRule = new FlushCompiler(
			validator: new FlushPlanValidator([
				new ImmutablePrimaryKeyRule(),
				new ResolvableKeyReferenceRule(),
			]),
		);

		$plan = $withoutDeleteRule->compile(new ChangeSet([$author, $post]));
		self::assertCount(2, $plan->getWrites());

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("is marked for deletion while another relation writes to it");

		(new DeletionConflictRule())->validate($plan);
	}

	public function testResolvableKeyReferenceRuleRejectsMissingNonGeneratedSourceFieldOnExistingRecord(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('code', 'string')->nullable(true)->end();
		$profiles = $definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('user_code', 'string')->end();
		$users->hasOne('profile', 'profiles')
			->innerKey('code')
			->outerKey('user_code');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$profiles = $registry->getCollection('profiles');

		$owner = RecordSnapshot::clean($users->getKey(1), ['id' => 1]);
		$profile = RecordSnapshot::clean($profiles->getKey(9), ['id' => 9, 'user_code' => null]);

		$withoutResolvableRule = new FlushCompiler(
			validator: new FlushPlanValidator([
				new DeletionConflictRule(),
				new ImmutablePrimaryKeyRule(),
			]),
		);

		$plan = $withoutResolvableRule->compile(new ChangeSet(
			[],
			[
				new ToOneRelationChange(
					$owner,
					'profile',
					null,
					$profile,
					RelationLoadKnowledge::Full,
				),
			],
			[$owner, $profile],
		));

		self::assertCount(1, $plan->getWrites());

		$this->expectException(StateException::class);
		$this->expectExceptionMessage("missing required key field 'code'");

		(new ResolvableKeyReferenceRule())->validate($plan);
	}
}
