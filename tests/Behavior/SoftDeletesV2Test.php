<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\SoftDeletePermission;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\DataRuntime;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Hook\PlanHook;
use ON\Data\ORM\Hook\Planning;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeOperation;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use function ON\Data\Query\x;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class SoftDeletesV2Test extends TestCase
{
	private Database $database;
	private DataRuntime $runtime;
	private CollectionInterface $posts;

	protected function setUp(): void
	{
		$services = BuiltinBehaviors::resolver();
		$definitions = new Definitions();
		$definitions->collection('posts')->primaryKey('id')
			->field('id', 'int')->end()
			->field('tenant', 'int')->end()
			->field('title', 'string')->end()
			->policy(SoftDeletesV2Policy::class);
		$definitions->use(SoftDeletes::class);

		$this->posts = $definitions->build($services)->getCollection('posts');
		$this->database = Database::sqliteMemory();
		$this->database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, tenant INTEGER, title TEXT, deleted_at TEXT)');
		$this->database->sql("INSERT INTO posts VALUES (1, 1, 'Visible', NULL), (2, 2, 'Other tenant', NULL), (3, 1, 'Protected', NULL)");
		$this->runtime = DataRuntime::fromDatabase($this->database, services: $services);
	}

	public function testBulkDeletesAreLogicalAndUseTheOrdinaryDeletePermission(): void
	{
		$editor = $this->runtime->forUser('editor');
		$viewer = $this->runtime->forUser(SoftDeletePermission::ViewTrashed);
		$session = $editor->session();
		$session->bulk($session->query($this->posts))->all()->delete();
		self::assertTrue($session->flush());

		self::assertCount(3, $this->database->fetchAll('SELECT id FROM posts'));
		self::assertSame(
			[['title' => 'Visible']],
			SoftDeletes::trashed($viewer, $this->posts)->withoutScope('scope.trashed')->fetchAll(),
		);
		self::assertSame([], $editor->query($this->posts)->withoutScope('scope.live')->fetchAll());
		self::assertSame([['id' => 2]], $this->database->fetchAll('SELECT id FROM posts WHERE deleted_at IS NULL'));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($viewer, $this->posts, 1));
	}

	public function testRestoreAndPurgeAreScopedAndRejectUserPayloads(): void
	{
		$this->database->sql("UPDATE posts SET deleted_at = '2026-01-01 00:00:00'");
		$restorer = $this->runtime->forUser(SoftDeletePermission::Restore);
		$purger = $this->runtime->forUser(SoftDeletePermission::ForceDelete);

		foreach ([SoftDeletePermission::Restore, SoftDeletePermission::ForceDelete] as $permission) {
			$session = $this->runtime->forUser($permission)->session();
			$session->perform($this->posts, $permission, 1, ['deleted_at' => null, 'title' => 'Forged']);
			$this->assertDenied($session->flush(...));
		}

		$this->assertDenied(fn () => SoftDeletes::restore($restorer, $this->posts, 2));
		$this->assertDenied(fn () => SoftDeletes::restore($restorer, $this->posts, 3));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($purger, $this->posts, 2));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($purger, $this->posts, 3));
		self::assertTrue(SoftDeletes::restore($restorer, $this->posts, 1));
		self::assertSame(['title' => 'Visible', 'deleted_at' => null], $this->database->fetchOne('SELECT title, deleted_at FROM posts WHERE id = 1'));
		$this->assertDenied(fn () => SoftDeletes::forceDelete($purger, $this->posts, 1));

		$this->database->sql("UPDATE posts SET deleted_at = '2026-01-01 00:00:00' WHERE id = 1");
		self::assertTrue(SoftDeletes::forceDelete($purger, $this->posts, 1));
		self::assertNull($this->database->fetchOne('SELECT id FROM posts WHERE id = 1'));
	}

	public function testWriteResultMustRemainInsideRequiredScopes(): void
	{
		$this->database->sql("UPDATE posts SET deleted_at = '2026-01-01 00:00:00' WHERE id = 1");
		$this->database->sql('CREATE TRIGGER move_tenant AFTER UPDATE OF deleted_at ON posts
			WHEN NEW.deleted_at IS NULL
			BEGIN UPDATE posts SET tenant = 2 WHERE id = NEW.id; END');
		$restorer = $this->runtime->forUser(SoftDeletePermission::Restore);

		$this->assertDenied(fn () => SoftDeletes::restore($restorer, $this->posts, 1));
		self::assertSame(
			['tenant' => 1, 'deleted_at' => '2026-01-01 00:00:00'],
			$this->database->fetchOne('SELECT tenant, deleted_at FROM posts WHERE id = 1'),
		);
	}

	public function testDirectBulkWritesAndUnplannedPhysicalDeletesAreRejected(): void
	{
		$editor = $this->runtime->forUser('editor');
		$session = $editor->session();
		$session->bulk($session->query($this->posts))->all()->update(['deleted_at' => null]);
		$this->assertDenied($session->flush(...));

		$session = $editor->session();
		$session->forCollection($this->posts)->on(PlanHook::Plan, static function (ChangeSet $change, Planning $planning): void {
			$planning->addCommand(Command::derived(ChangeOperation::Delete, $change->target, $change));
		});
		$session->delete($session->identify($this->posts, 1));
		$this->assertDenied($session->flush(...));
		self::assertSame(['id' => 1, 'deleted_at' => null], $this->database->fetchOne('SELECT id, deleted_at FROM posts WHERE id = 1'));
	}

	private function assertDenied(callable $operation): void
	{
		try {
			$operation();
			self::fail('The operation should have been denied.');
		} catch (AccessDeniedException $error) {
			self::assertFalse($error->isGuest());
		}
	}
}

final class SoftDeletesV2Policy extends AbstractPolicy
{
	public function before(OperationContext $context): ?bool
	{
		return $context->user === $context->permission ? true : null;
	}

	public function list(OperationContext $context): bool
	{
		return $context->user === 'editor';
	}

	public function delete(OperationContext $context): bool
	{
		return $context->user === 'editor';
	}

	public function update(OperationContext $context): bool
	{
		return $context->user === 'editor';
	}

	public function writableFields(OperationContext $context): array
	{
		return $context->user === 'editor' ? ['*'] : [];
	}

	public function readableFields(OperationContext $context): array
	{
		return $context->user === SoftDeletePermission::ViewTrashed ? ['title'] : ['*'];
	}

	public function scope(mixed $user, ScopeContext $scope): ?Scope
	{
		return new Scope('tenant', static fn ($source) => x()->and(
			$source->field('tenant')->eq(1),
			$user === 'editor' ? $source->field('id')->gt(0) : $source->field('title')->neq('Protected'),
		));
	}
}
