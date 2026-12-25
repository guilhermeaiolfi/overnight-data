<?php

declare(strict_types=1);

namespace Tests\ON\Data\Policy;

use InvalidArgumentException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\Collection;
use ON\Data\Definition\DefinitionMetadata;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\UnbuiltDefinitionException;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Policy\PolicyGate;
use ON\Data\Policy\PolicyResolver;
use ON\Data\Support\SimpleServiceResolver;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use stdClass;

final class PolicyGateTest extends TestCase
{
	#[RequiresPhpExtension('pdo_sqlite')]
	public function testAllAliasesMustBeAllowedForTheSameValue(): void
	{
		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->policy(RolePolicy::class)->primaryKey('id');
		$articles->field('id', 'int');
		$articles->field('title', 'string')->column('caption');
		$articles->field('internalTitle', 'string')->column('caption');
		$collection = $definitions->build()->getCollection('articles');
		$db = Database::sqliteMemory();
		$db->sql("CREATE TABLE articles (id INTEGER PRIMARY KEY, caption TEXT)");
		$db->sql("INSERT INTO articles VALUES (1, 'Hidden')");
		$editor = ['role' => 'editor'];
		$runtime = DataRuntime::fromDatabase($db);
		$query = $runtime->forUser($editor)->query($collection);
		self::assertSame([['id' => 1]], $query->fetchAll());
		self::assertSame([['title' => 'Hidden']], $runtime->forUser(['role' => 'admin'])->query($collection)->select('title')->fetchAll());
		self::assertFalse((new PolicyGate())->can(new OperationContext($collection, Action::Update, $editor, data: ['title' => 'Changed'])));

		$this->expectException(AccessDeniedException::class);
		$query->select($query->title->as('label'))->fetchAll();
	}

	public function testDeniesByDefaultWhenNoPolicyIsRegisteredOrPolicyInheritsDefaults(): void
	{
		$definitions = new Definitions();
		$definitions->collection('unprotected')
			->primaryKey('id')
			->field('id', 'int')->end();
		$definitions->collection('locked')
			->policy(DenyByDefaultPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->end();

		$registry = $definitions->build();
		$gate = new PolicyGate();

		$unprotected = $registry->getCollection('unprotected');
		$locked = $registry->getCollection('locked');
		self::assertNotNull($unprotected);
		self::assertNotNull($locked);

		foreach (Action::cases() as $action) {
			self::assertFalse($gate->can(new OperationContext($unprotected, $action, user: 'u1')));
			self::assertFalse($gate->can(new OperationContext($locked, $action, user: 'u1')));
		}

		self::assertFalse($gate->can(OperationContext::permission($locked, PolicyTestPermission::Approve, user: 'u1')));
	}

	public function testAccessDeniedExceptionIsTransportNeutralWithGuestFlagAndNoRetainedIdentity(): void
	{
		$definitions = new Definitions();
		$definitions->collection('secret')->primaryKey('id')->field('id', 'int')->end();
		$secret = $definitions->build()->getCollection('secret');
		self::assertNotNull($secret);

		$gate = new PolicyGate();

		try {
			$gate->authorize(new OperationContext($secret, Action::Get, user: null));
			self::fail('Expected AccessDeniedException for guest.');
		} catch (AccessDeniedException $exception) {
			self::assertTrue($exception->isGuest());
			self::assertSame(0, $exception->getCode());
			self::assertSame('Access denied.', $exception->getMessage());
		}

		$identity = new stdClass();
		$identity->token = 'top-secret';

		try {
			$gate->authorize(new OperationContext($secret, Action::Get, user: $identity));
			self::fail('Expected AccessDeniedException for authenticated user.');
		} catch (AccessDeniedException $exception) {
			self::assertFalse($exception->isGuest());
			self::assertSame(0, $exception->getCode());
		}

		// Verify the exception class declares only the boolean guest property (never retains identity).
		$reflection = new ReflectionClass(AccessDeniedException::class);
		$ownProperties = array_filter(
			$reflection->getProperties(),
			static fn ($prop): bool => $prop->getDeclaringClass()->getName() === AccessDeniedException::class,
		);
		self::assertCount(1, $ownProperties);
		self::assertSame('guest', array_values($ownProperties)[0]->getName());
	}

	public function testBeforeHookOverridesActionsAndCustomPermissionsWhilePreservingFieldChecks(): void
	{
		$definitions = new Definitions();
		$definitions->collection('articles')
			->policy(RolePolicy::class)
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('status', 'string')->end()
			->field('secret_notes', 'string')->hidden(true)->end();

		$articles = $definitions->build()->getCollection('articles');
		self::assertNotNull($articles);

		$gate = new PolicyGate();
		$admin = ['role' => 'admin'];
		$banned = ['role' => 'banned'];
		$editor = ['role' => 'editor'];

		// before() => true grants custom permission & CRUD
		self::assertTrue($gate->can(OperationContext::permission($articles, PolicyTestPermission::Approve, $admin)));
		self::assertTrue($gate->can(new OperationContext($articles, Action::Delete, $admin)));

		// before() => false denies even actions that would otherwise return true
		self::assertFalse($gate->can(new OperationContext($articles, Action::List, $banned)));

		// before() => null delegates to action methods and denies unrecognized permissions
		self::assertTrue($gate->can(new OperationContext($articles, Action::List, $editor, fields: ['id', 'title'])));
		self::assertFalse($gate->can(new OperationContext($articles, Action::Delete, $editor)));
		self::assertFalse($gate->can(OperationContext::permission($articles, PolicyTestPermission::Approve, $editor)));

		// Writable field enforcement
		self::assertTrue($gate->can(new OperationContext($articles, Action::Update, $editor, data: ['title' => 'New'])));
		self::assertFalse($gate->can(new OperationContext($articles, Action::Update, $editor, data: ['status' => 'published'])));

		// Readable field enforcement (hidden fields are never readable even with wildcard)
		self::assertFalse($gate->can(new OperationContext($articles, Action::List, $admin, fields: ['secret_notes'])));
		self::assertTrue($gate->can(new OperationContext($articles, Action::List, $admin, fields: ['*'])));
		self::assertFalse($gate->can(new OperationContext($articles, Action::List, $editor, fields: ['status'])));
		self::assertFalse($gate->can(new OperationContext($articles, Action::List, $admin, fields: [123])));
	}

	public function testRelationCoversGrantsNestedReadsAndCreatesWithStrictProvenance(): void
	{
		$definitions = new Definitions();
		$definitions->collection('orders')
			->policy(OrderCoversPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->end()
			->hasMany('items', 'order_items')->innerKey('id')->outerKey('order_id')->end()
			->hasOne('invoice', 'invoices')->innerKey('id')->outerKey('order_id')->end();

		$definitions->collection('order_items')
			->policy(DenyByDefaultPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('order_id', 'int')->end()
			->field('sku', 'string')->end();

		$definitions->collection('invoices')
			->policy(DenyByDefaultPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('order_id', 'int')->end()
			->field('number', 'string')->end();

		$registry = $definitions->build();
		$orders = $registry->getCollection('orders');
		$items = $registry->getCollection('order_items');
		$invoices = $registry->getCollection('invoices');
		self::assertNotNull($orders);
		self::assertNotNull($items);
		self::assertNotNull($invoices);

		$gate = new PolicyGate();
		$buyer = ['id' => 1, 'canOrder' => true];
		$stranger = ['id' => 2, 'canOrder' => false];

		// Direct access to child collections is denied.
		self::assertFalse($gate->can(new OperationContext($items, Action::List, $buyer)));
		self::assertFalse($gate->can(new OperationContext($invoices, Action::Get, $buyer)));

		// Covered by authorized parent read: to-many => List, to-one => Get.
		$parentGet = new OperationContext($orders, Action::Get, $buyer);
		self::assertTrue($gate->can(new OperationContext($items, Action::List, $buyer, parent: $parentGet, relation: 'items')));
		self::assertFalse($gate->can(new OperationContext($items, Action::Get, $buyer, parent: $parentGet, relation: 'items')));
		self::assertTrue($gate->can(new OperationContext($invoices, Action::Get, $buyer, parent: $parentGet, relation: 'invoice')));
		self::assertFalse($gate->can(new OperationContext($invoices, Action::List, $buyer, parent: $parentGet, relation: 'invoice')));

		// Covered by authorized parent create/update => child Create only.
		$parentCreate = new OperationContext($orders, Action::Create, $buyer);
		self::assertTrue($gate->can(new OperationContext($items, Action::Create, $buyer, parent: $parentCreate, relation: 'items')));
		self::assertFalse($gate->can(new OperationContext($items, Action::Delete, $buyer, parent: $parentCreate, relation: 'items')));

		// Mismatched user, wrong target collection, unknown relation, or denied parent all fail.
		self::assertFalse($gate->can(new OperationContext($items, Action::List, $stranger, parent: $parentGet, relation: 'items')));
		self::assertFalse($gate->can(new OperationContext($invoices, Action::List, $buyer, parent: $parentGet, relation: 'items')));
		self::assertFalse($gate->can(new OperationContext($items, Action::List, $buyer, parent: $parentGet, relation: 'missing')));

		$deniedParent = new OperationContext($orders, Action::Get, $stranger);
		self::assertFalse($gate->can(new OperationContext($items, Action::List, $stranger, parent: $deniedParent, relation: 'items')));

		// Readable fields include visible fields and relation names; nested selection arrays check string keys.
		$policies = new PolicyResolver();
		self::assertSame(['id', 'items', 'invoice'], $policies->readableFields($parentGet));
		self::assertTrue($gate->can(new OperationContext($orders, Action::Get, $buyer, fields: ['id', 'items' => ['sku']])));
		self::assertFalse($gate->can(new OperationContext($orders, Action::Get, $buyer, fields: ['unknown_rel' => ['id']])));
	}

	public function testPolicyResolverInjectsDependenciesAndRejectsUnbuiltOrCorruptedPolicies(): void
	{
		$acl = new PolicyTestAcl();
		$services = (new SimpleServiceResolver())
			->instance(PolicyTestAcl::class, $acl)
			->factory(
				AclBackedPolicy::class,
				static fn ($resolver): AclBackedPolicy => new AclBackedPolicy($resolver->resolve(PolicyTestAcl::class)),
			);

		$definitions = new Definitions();
		$unbuilt = $definitions->collection('news')
			->policy(AclBackedPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->end();

		$resolver = new PolicyResolver($services);

		try {
			$resolver->forCollection($unbuilt);
			self::fail('Expected unbuilt collection to throw UnbuiltDefinitionException.');
		} catch (UnbuiltDefinitionException) {
		}

		$news = $definitions->build()->getCollection('news');
		self::assertNotNull($news);

		$gate = new PolicyGate($resolver);
		self::assertTrue($gate->can(new OperationContext($news, Action::List, ['id' => 42])));
		self::assertFalse($gate->can(new OperationContext($news, Action::List, ['id' => 99])));

		// AllowAllPolicy resolves cleanly without explicit registration.
		$allowAllDefs = new Definitions();
		$allowAllDefs->collection('public')->policy(AllowAllPolicy::class)->primaryKey('id')->field('id', 'int')->end();
		$public = $allowAllDefs->build()->getCollection('public');
		self::assertNotNull($public);
		self::assertTrue((new PolicyGate())->can(new OperationContext($public, Action::Delete)));

		// Corrupted policy metadata in a cached registry array is rejected on access.
		$corruptedRegistry = Registry::fromArray([
			'kind' => Registry::FORMAT_KIND,
			'version' => Registry::FORMAT_VERSION,
			'collections' => [
				'broken' => [
					'class' => Collection::class,
					'values' => [
						'metadata' => [
							'data' => [
								'policy' => stdClass::class,
							],
						],
					],
				],
			],
		]);
		$broken = $corruptedRegistry->getCollection('broken');
		self::assertNotNull($broken);
		self::assertSame(stdClass::class, $broken->getMetadata(DefinitionMetadata::POLICY));

		$this->expectException(InvalidArgumentException::class);
		$resolver->forCollection($broken);
	}
}

enum PolicyTestPermission
{
	case Approve;
}

final class DenyByDefaultPolicy extends AbstractPolicy
{
}

final class RolePolicy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		$role = is_array($context->user) ? ($context->user['role'] ?? null) : null;

		return match ($role) {
			'admin' => true,
			'banned' => false,
			default => null,
		};
	}

	public function list(OperationContext $context): bool
	{
		return is_array($context->user) && ($context->user['role'] ?? null) === 'editor';
	}

	public function update(OperationContext $context): bool
	{
		return $this->list($context);
	}

	public function readableFields(OperationContext $context): array
	{
		if (is_array($context->user) && ($context->user['role'] ?? null) === 'admin') {
			return ['*'];
		}

		return ['id', 'title'];
	}

	public function writableFields(OperationContext $context): array
	{
		return ['title'];
	}
}

final class OrderCoversPolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return is_array($context->user) && ($context->user['canOrder'] ?? false) === true;
	}

	public function create(OperationContext $context): bool
	{
		return $this->get($context);
	}

	public function covers(OperationContext $context): array
	{
		return ['items', 'invoice'];
	}
}

final class PolicyTestAcl
{
	public function allows(int $userId): bool
	{
		return $userId === 42;
	}
}

final class AclBackedPolicy extends AbstractPolicy
{
	public function __construct(private readonly PolicyTestAcl $acl)
	{
	}

	public function list(OperationContext $context): bool
	{
		return is_array($context->user) && is_int($context->user['id'] ?? null) && $this->acl->allows($context->user['id']);
	}
}
