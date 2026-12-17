<?php

declare(strict_types=1);

namespace Benchmarks\ON\Data\Definition;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Display\MutableRawDisplay;
use ON\Data\Definition\Field\Generator\NowGenerator;
use ON\Data\Definition\Field\Generator\UuidGenerator;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Interface\MutableDatetimeInterface;
use ON\Data\Definition\Interface\MutableDropdownInterface;
use ON\Data\Definition\Interface\MutableTextareaInterface;
use ON\Data\Definition\Plugin\MutableCycleCollectionPlugin;
use ON\Data\Definition\Plugin\MutableUiDefinitionPlugin;
use ON\Data\Definition\Relation\ForeignKeyAction;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ReflectionReference;
use RuntimeException;

/**
 * Deterministic, realistic multi-module schema fixture for Registry baselines.
 *
 * Each module defines 6 interconnected collections (accounts, users, profiles,
 * tags, tasks, task_tags) covering scalar/composite primary keys, generators,
 * validation, indexes, BelongsTo (including auto-generated local keys), HasMany,
 * HasOne, M2M with through junctions, nested metadata, UiDefinitionPlugin, and
 * CycleCollectionPlugin.
 */
final class DefinitionSchemaFixture
{
	public static function author(int $modules): Definitions
	{
		$definitions = new Definitions();

		for ($module = 1; $module <= $modules; $module++) {
			self::defineModule($definitions, $module);
		}

		return $definitions;
	}

	/**
	 * Probe target used for cold first collection + field access benchmarks.
	 * Uses the final module so late-key lookup in the collections map is exercised.
	 */
	public static function firstAccessTarget(int $modules): LookupTarget
	{
		$prefix = self::modulePrefix($modules);

		return new LookupTarget(
			collection: $prefix . 'users',
			field: 'role',
			relation: 'account',
			hasUiPlugin: true,
		);
	}

	/**
	 * Deterministic lookup set distributed across the schema for hot lookup loops.
	 *
	 * @return non-empty-list<LookupTarget>
	 */
	public static function repeatedLookupTargets(int $modules): array
	{
		$moduleSlots = [1, 3, 5, 7, 9, $modules];

		$prefixes = array_map(static fn (int $n) => self::modulePrefix(min($n, $modules)), $moduleSlots);

		return [
			new LookupTarget($prefixes[0] . 'accounts', 'plan', 'users', true),
			new LookupTarget($prefixes[1] . 'users', 'role', 'account', true),
			new LookupTarget($prefixes[2] . 'profiles', 'headline', 'user', false),
			new LookupTarget($prefixes[3] . 'tasks', 'status', 'tags', true),
			new LookupTarget($prefixes[4] . 'tags', 'name', 'tasks', false),
			new LookupTarget($prefixes[5] . 'task_tags', 'sort_order', 'task', false),
		];
	}

	/**
	 * Verify that an array tree contains zero PHP reference aliases (IS_REFERENCE).
	 *
	 * Passing by value preserves existing IS_REFERENCE entries inside the array
	 * without creating new temporary references while traversing.
	 *
	 * @param array<array-key, mixed> $data
	 */
	public static function assertDetached(array $data, string $path = 'root'): void
	{
		foreach ($data as $key => $value) {
			if (ReflectionReference::fromArrayElement($data, $key) !== null) {
				throw new RuntimeException(sprintf(
					'PHP reference alias contamination detected at %s[%s].',
					$path,
					(string) $key,
				));
			}

			if (is_array($value)) {
				self::assertDetached($value, sprintf('%s[%s]', $path, (string) $key));
			}
		}
	}

	private static function modulePrefix(int $module): string
	{
		return sprintf('mod%02d_', $module);
	}

	private static function defineModule(Definitions $definitions, int $module): void
	{
		$prefix = self::modulePrefix($module);
		$domain = sprintf('module_%02d', $module);
		$entityNamespace = sprintf('Benchmarks\\Virtual\\Module%02d\\', $module);

		$accountsName = $prefix . 'accounts';
		$usersName = $prefix . 'users';
		$profilesName = $prefix . 'profiles';
		$tagsName = $prefix . 'tags';
		$tasksName = $prefix . 'tasks';
		$taskTagsName = $prefix . 'task_tags';

		$accounts = $definitions->collection($accountsName);
		$accounts
			->table($accountsName)->primaryKey('id')->description(sprintf('Tenant account root for %s.', $domain))
			->metadata('domain', $domain)
			->metadata('tier', $module === 1 ? 'core' : 'tenant')
			->metadata('audit', ['enabled' => true, 'retention_days' => 365])
			->extend(MutableCycleCollectionPlugin::class)->entity($entityNamespace . 'Account')
				->repository($entityNamespace . 'AccountRepository')->mapper($entityNamespace . 'AccountMapper')->end()
			->field('id', 'int')->unsigned(true)->autoIncrement(true)->end()
			->field('code', 'string')->maxLength(32)->required(true)
				->unique(true)->searchable(true)->description('Stable external account code')->end()
			->field('name', 'string')->maxLength(160)->required(true)->searchable(true)
				->validation('required|min:2', ['required' => 'Account name is required.'])->end()
			->field('slug', 'string')->maxLength(160)
				->unique(true)->indexed(true)->end()
			->field('plan', 'string')->maxLength(32)->default('starter')
				->metadata('group', 'billing')
				->extend(MutableUiDefinitionPlugin::class)
					->interface(MutableDropdownInterface::class)
						->choices([
							'starter' => 'Starter',
							'pro' => 'Pro',
							'enterprise' => 'Enterprise',
						])
						->allowOther(false)->allowNone(false)->end()
					->display(MutableRawDisplay::class)->type('badge')->end()
				->end()
			->end()
			->field('active', 'bool')->default(true)->indexed(true)->end()
			->field('credit_limit', 'float')->decimal(12, 2)->default(0.0)->end()
			->field('settings', 'json')->nullable(true)->filterable(false)->end()
			->field('created_at', 'datetime')->generator(NowGenerator::class, null, When::INSERT)->end()
			->field('updated_at', 'datetime')->nullable(true)->generator(NowGenerator::class, null, When::UPDATE)
				->end()
			->unique(['code'], $prefix . 'accounts_code_uq')
			->index(['active', 'plan'], $prefix . 'accounts_active_plan_idx');

		if ($module > 1) {
			$accounts->belongsTo('parent_account', 'mod01_accounts')->innerKey('parent_account_id')->outerKey('id')
				->nullable(true)->onDelete(ForeignKeyAction::SET_NULL)->end();
		}

		$users = $definitions->collection($usersName);
		$users
			->table($usersName)->primaryKey('id')->description(sprintf('Users belonging to %s accounts.', $domain))
			->metadata('domain', $domain)
			->metadata('pii', true)
			->metadata('search_weight', 10)
			->extend(MutableCycleCollectionPlugin::class)->entity($entityNamespace . 'User')
				->repository($entityNamespace . 'UserRepository')->mapper($entityNamespace . 'UserMapper')->end()
			->field('id', 'int')->unsigned(true)->autoIncrement(true)->end()
			->field('uuid', 'string')->maxLength(36)
				->unique(true)->generator(UuidGenerator::class, null, When::INSERT)->end()
			->field('account_id', 'int')->unsigned(true)->indexed(true)->end()
			->field('email', 'string')->maxLength(190)->required(true)->searchable(true)
				->validation('required|email', ['email' => 'Invalid email address.'])->end()
			->field('full_name', 'string')->column('full_name_text')->maxLength(160)->required(true)->searchable(true)
				->end()
			->field('role', 'string')->maxLength(32)->default('member')
				->metadata('category', 'access')
				->extend(MutableUiDefinitionPlugin::class)
					->interface(MutableDropdownInterface::class)
						->choices([
							'owner' => 'Owner',
							'admin' => 'Admin',
							'member' => 'Member',
						])
						->allowOther(false)->allowNone(false)->end()
					->display(MutableRawDisplay::class)->type('label')->end()
				->end()
			->end()
			->field('password_hash', 'string')->maxLength(255)->sensible(true)->filterable(false)->end()
			->field('locale', 'string')->maxLength(16)->default('en-US')->end()
			->field('bio', 'text')->nullable(true)
				->extend(MutableUiDefinitionPlugin::class)
					->interface(MutableTextareaInterface::class)->trim(true)->limit(2000)->end()
					->display(MutableRawDisplay::class)->type('text')->end()
				->end()
			->end()
			->field('last_login_at', 'datetime')->nullable(true)
				->extend(MutableUiDefinitionPlugin::class)
					->interface(MutableDatetimeInterface::class)->use24hFormat(true)->includeSeconds(false)->end()
					->display(MutableRawDisplay::class)->type('datetime')->end()
				->end()
			->end()
			->field('created_at', 'datetime')->generator(NowGenerator::class, null, When::INSERT)->end()
			->unique(['account_id', 'email'], $prefix . 'users_account_email_uq')
			->index(['role', 'last_login_at'], $prefix . 'users_role_login_idx');

		$users->belongsTo('account', $accountsName)->innerKey('account_id')->outerKey('id')->nullable(false)
			->onDelete(ForeignKeyAction::CASCADE)->end();

		$profiles = $definitions->collection($profilesName);
		$profiles
			->table($profilesName)->primaryKey('id')
			->metadata('domain', $domain)
			->metadata('visibility', 'internal')
			->extend(MutableCycleCollectionPlugin::class)->entity($entityNamespace . 'Profile')
				->repository($entityNamespace . 'ProfileRepository')->end()
			->field('id', 'int')->unsigned(true)->autoIncrement(true)->end()
			->field('headline', 'string')->maxLength(180)->nullable(true)->searchable(true)->end()
			->field('timezone', 'string')->maxLength(64)->default('UTC')->end()
			->field('avatar_url', 'string')->maxLength(512)->nullable(true)->end()
			->field('notifications_enabled', 'bool')->default(true)->end()
			->field('preferences', 'json')->nullable(true)->filterable(false)->end()
			->field('updated_at', 'datetime')->nullable(true)->end();

		// Intentionally relies on BelongsToRelation build step to generate user_id.
		$profiles->belongsTo('user', $usersName)->innerKey('user_id')->outerKey('id')->nullable(false)
			->onDelete(ForeignKeyAction::CASCADE)->end();

		$tags = $definitions->collection($tagsName);
		$tags
			->table($tagsName)->primaryKey('id')
			->metadata('domain', $domain)
			->metadata('color_coded', true)
			->extend(MutableCycleCollectionPlugin::class)->entity($entityNamespace . 'Tag')
				->repository($entityNamespace . 'TagRepository')->end()
			->field('id', 'int')->unsigned(true)->autoIncrement(true)->end()
			->field('account_id', 'int')->unsigned(true)->indexed(true)->end()
			->field('name', 'string')->maxLength(80)->required(true)->searchable(true)->end()
			->field('slug', 'string')->maxLength(80)->required(true)->end()
			->field('color', 'string')->maxLength(16)->default('#336699')->end()
			->field('description', 'string')->maxLength(255)->nullable(true)->end()
			->field('archived', 'bool')->default(false)->end()
			->unique(['account_id', 'slug'], $prefix . 'tags_account_slug_uq');

		$tags->belongsTo('account', $accountsName)->innerKey('account_id')->outerKey('id')->nullable(false)->end();

		$tasks = $definitions->collection($tasksName);
		$tasks
			->table($tasksName)->primaryKey('id')
			->metadata('domain', $domain)
			->metadata('workflow', ['statuses' => ['open', 'in_progress', 'done']])
			->extend(MutableCycleCollectionPlugin::class)->entity($entityNamespace . 'Task')
				->repository($entityNamespace . 'TaskRepository')->mapper($entityNamespace . 'TaskMapper')->end()
			->field('id', 'int')->unsigned(true)->autoIncrement(true)->end()
			->field('uuid', 'string')->maxLength(36)
				->unique(true)->generator(UuidGenerator::class, null, When::INSERT)->end()
			->field('account_id', 'int')->unsigned(true)->indexed(true)->end()
			->field('assignee_id', 'int')->unsigned(true)->nullable(true)->indexed(true)->end()
			->field('title', 'string')->maxLength(200)->required(true)->searchable(true)
				->validation('required|max:200', ['required' => 'Task title is required.'])->end()
			->field('status', 'string')->maxLength(32)->default('open')->indexed(true)
				->extend(MutableUiDefinitionPlugin::class)
					->interface(MutableDropdownInterface::class)
						->choices([
							'open' => 'Open',
							'in_progress' => 'In Progress',
							'done' => 'Done',
						])
						->allowOther(false)->allowNone(false)->end()
					->display(MutableRawDisplay::class)->type('badge')->end()
				->end()
			->end()
			->field('priority', 'int')->default(2)->indexed(true)->end()
			->field('estimate_hours', 'float')->decimal(6, 2)->nullable(true)->end()
			->field('due_at', 'datetime')->nullable(true)
				->extend(MutableUiDefinitionPlugin::class)
					->interface(MutableDatetimeInterface::class)->use24hFormat(true)->includeSeconds(false)->end()
					->display(MutableRawDisplay::class)->type('datetime')->end()
				->end()
			->end()
			->field('notes', 'text')->nullable(true)
				->extend(MutableUiDefinitionPlugin::class)
					->interface(MutableTextareaInterface::class)->trim(true)->limit(4000)->end()
					->display(MutableRawDisplay::class)->type('text')->end()
				->end()
			->end()
			->field('created_at', 'datetime')->generator(NowGenerator::class, null, When::INSERT)->end()
			->field('updated_at', 'datetime')->nullable(true)->end()
			->index(['account_id', 'status', 'priority'], $prefix . 'tasks_account_status_idx')
			->index(['assignee_id', 'due_at'], $prefix . 'tasks_assignee_due_idx');

		$tasks->belongsTo('account', $accountsName)->innerKey('account_id')->outerKey('id')->nullable(false)->end();

		$tasks->belongsTo('assignee', $usersName)->innerKey('assignee_id')->outerKey('id')->nullable(true)
			->onDelete(ForeignKeyAction::SET_NULL)->end();

		$taskTags = $definitions->collection($taskTagsName);
		$taskTags
			->table($taskTagsName)->primaryKey('task_id', 'tag_id')
			->metadata('domain', $domain)
			->metadata('junction', true)
			->extend(MutableCycleCollectionPlugin::class)->entity($entityNamespace . 'TaskTag')->end()
			->field('task_id', 'int')->unsigned(true)->end()
			->field('tag_id', 'int')->unsigned(true)->end()
			->field('sort_order', 'int')->default(0)->end()
			->field('assigned_at', 'datetime')->generator(NowGenerator::class, null, When::INSERT)->end();

		$taskTags->belongsTo('task', $tasksName)->innerKey('task_id')->outerKey('id')->nullable(false)
			->onDelete(ForeignKeyAction::CASCADE)->end();

		$taskTags->belongsTo('tag', $tagsName)->innerKey('tag_id')->outerKey('id')->nullable(false)
			->onDelete(ForeignKeyAction::CASCADE)->end();

		// Inverse and M2M relations declared once all target collections exist.
		$accounts->hasMany('users', $usersName)->innerKey('id')->outerKey('account_id')->end();

		$accounts->hasMany('tasks', $tasksName)->innerKey('id')->outerKey('account_id')
			->orderBy(['created_at' => 'DESC'])->end();

		$accounts->hasMany('tags', $tagsName)->innerKey('id')->outerKey('account_id')->end();

		$users->hasOne('profile', $profilesName)->innerKey('id')->outerKey('user_id')->exclusive(true)->end();

		$users->hasMany('assigned_tasks', $tasksName)->innerKey('id')->outerKey('assignee_id')
			->where(['status' => 'open'])->end();

		$tasks->relation('tags', MutableM2MRelation::class)->collection($tagsName)->innerKey('id')->outerKey('id')
			->through($taskTagsName)->innerKey('task_id')->outerKey('tag_id')->end()
			->metadata('ui_group', 'taxonomy')->end();

		$tags->relation('tasks', MutableM2MRelation::class)->collection($tasksName)->innerKey('id')->outerKey('id')
			->through($taskTagsName)->innerKey('tag_id')->outerKey('task_id')->end()
			->end();
	}
}
