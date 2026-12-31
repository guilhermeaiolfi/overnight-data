<?php

declare(strict_types=1);

namespace Tests\ON\Data\Database\Query;

use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\SoftDeletePermission;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\ORM\Persistence\Session;
use ON\Data\Query\JoinType;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Database\Database;
use ON\Database\Query\Expr;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[RequiresPhpExtension('pdo_sqlite')]
final class SchemaQualifiedTableTest extends TestCase
{
	private Database $database;
	private CollectionInterface $posts;
	private CollectionInterface $mainPosts;
	private Session $session;

	#[TestWith([''])]
	#[TestWith(['app_'])]
	public function testSoftDeleteUsesTheTargetTableQualifier(string $prefix): void
	{
		$this->preparePosts($prefix, softDeletes: true);
		$this->session->delete($this->session->identify($this->posts, 1));

		self::assertTrue($this->session->flush());
		self::assertSame([['id' => 1]], $this->database->fetchAll("SELECT id FROM crm.{$prefix}posts WHERE deleted_at IS NOT NULL"));
		self::assertSame([], $this->database->fetchAll("SELECT id FROM main.{$prefix}posts WHERE deleted_at IS NOT NULL"));
		self::assertSame([], $this->session->query($this->posts)->fetchAll());

		$this->session->perform($this->posts, SoftDeletePermission::Restore, 1);
		self::assertTrue($this->session->flush());
		self::assertSame([1], array_column($this->session->query($this->posts)->fetchAll(), 'id'));
	}

	public function testDirectBulkAcceptsTargetFields(): void
	{
		$this->preparePosts();
		$table = $this->database->table('crm.posts');
		$bulk = $this->session->bulk($this->posts);
		$bulk->where(
			$bulk->field('title')->eq('Draft'),
			$table->field('id')->eq(1),
			Expr::column('id', 'crm.posts')->gt(0),
			Expr::column('id', 'crm.app_posts')->lt(2),
		)->update(['title' => 'Published']);

		self::assertSame($table->field('id')->qualifier, $bulk->field('id')->qualifier);
		self::assertTrue($this->session->flush());
		self::assertSame([['id' => 1, 'post_title' => 'Published'], ['id' => 2, 'post_title' => 'Second']], $this->database->fetchAll('SELECT id, post_title FROM crm.app_posts ORDER BY id'));
		self::assertSame([['post_title' => 'Main']], $this->database->fetchAll('SELECT post_title FROM main.app_posts'));
	}

	public function testDirectBulkFromSelectAppliesRootScopeToSoftDelete(): void
	{
		$this->preparePosts(softDeletes: true);
		$query = $this->session->query($this->posts);
		$query->where($query->field('id')->gt(0));
		$this->session->bulk($query)->delete();

		self::assertTrue($this->session->flush());
		self::assertSame([['id' => 1]], $this->database->fetchAll('SELECT id FROM crm.app_posts WHERE deleted_at IS NOT NULL'));
		self::assertSame([], $this->database->fetchAll('SELECT id FROM main.app_posts WHERE deleted_at IS NOT NULL'));
	}

	public function testSelectAndJoinedBulkDistinguishHomonymousTables(): void
	{
		$this->preparePosts();
		$query = $this->session->query($this->posts);
		$main = $query->join($this->mainPosts, JoinType::INNER, 'main.posts');
		$main->on($main->field('id')->eq($query->field('id')));
		$query->select($query->field('title'), $main->field('title')->as('mainTitle'))
			->where($main->field('title')->eq('Main'));

		self::assertSame([['title' => 'Draft', 'mainTitle' => 'Main']], $query->fetchAll());

		$this->session->bulk($query)->update(['title' => 'Joined']);
		self::assertTrue($this->session->flush());
		self::assertSame([['post_title' => 'Joined'], ['post_title' => 'Second']], $this->database->fetchAll('SELECT post_title FROM crm.app_posts ORDER BY id'));
		self::assertSame([['post_title' => 'Main']], $this->database->fetchAll('SELECT post_title FROM main.app_posts'));
	}

	private function preparePosts(string $prefix = 'app_', bool $softDeletes = false): void
	{
		$this->database = Database::sqliteMemory($prefix);
		$this->database->sql("ATTACH DATABASE ':memory:' AS crm");
		$this->database->sql("CREATE TABLE main.{$prefix}posts (id INTEGER PRIMARY KEY, post_title TEXT, deleted_at TEXT)");
		$this->database->sql("CREATE TABLE crm.{$prefix}posts (id INTEGER PRIMARY KEY, post_title TEXT, deleted_at TEXT)");
		$this->database->sql("INSERT INTO main.{$prefix}posts VALUES (1, 'Main', NULL)");
		$this->database->sql("INSERT INTO crm.{$prefix}posts VALUES (1, 'Draft', NULL), (2, 'Second', NULL)");

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->table('crm.posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('title', 'string')->column('post_title');
		$posts->field('deletedAt', 'datetime')->column('deleted_at')->nullable(true);
		if ($softDeletes) {
			$posts->use(SoftDeletes::class, ['field' => 'deletedAt']);
		}
		$mainPosts = $definitions->collection('mainPosts')->table('main.posts')->primaryKey('id');
		$mainPosts->field('id', 'int');
		$mainPosts->field('title', 'string')->column('post_title');
		$services = BuiltinBehaviors::resolver();
		$registry = $definitions->build($services);
		$this->posts = $registry->getCollection('posts');
		$this->mainPosts = $registry->getCollection('mainPosts');
		$scope = new Scope('policy.visible', static fn (SelectQuery $query) => $query->field('id')->eq(1), required: true);
		$scopes = ScopeSet::empty()->with($this->posts, $scope);
		$this->session = new Session($this->database, $registry, services: $services, scopeContext: new ScopeContext($scopes));
	}
}
