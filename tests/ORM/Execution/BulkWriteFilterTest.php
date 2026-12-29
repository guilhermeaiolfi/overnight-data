<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use InvalidArgumentException;
use LogicException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Persistence\SessionAccess;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\ChangeSet;
use ON\Data\ORM\Write\FieldRef;
use ON\Data\Query\Condition\ConditionTag;
use ON\Data\Query\FieldSourceInterface;
use ON\Data\Query\JoinType;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Database\Database;
use ON\Database\Exception\UnsafeWriteException;
use ON\Database\Query\Condition\ComparisonCondition;
use ON\Database\Query\Condition\ConditionList;
use ON\Database\Query\Expr;
use ON\Database\Query\Expression\ColumnExpr;
use ON\Database\Query\Tag\TagSet;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\TagPrefixCases;

#[RequiresPhpExtension('pdo_sqlite')]
final class BulkWriteFilterTest extends TestCase
{
	private Database $database;
	private CollectionInterface $posts;
	private Session $session;
	private ScopeContext $scope;

	protected function setUp(): void
	{
		$this->database = Database::sqliteMemory();
		$this->database->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT)');
		$this->database->sql("INSERT INTO posts VALUES (1, 'Draft'), (2, 'Draft')");

		$definitions = new Definitions();
		$posts = $definitions->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('title', 'string');
		$registry = $definitions->build();
		$this->posts = $registry->getCollection('posts');
		$scope = new Scope('policy.visible', static fn (FieldSourceInterface $source) => $source->field('id')->eq(1), required: true);
		$scopes = ScopeSet::empty()->with($this->posts, $scope);
		$this->scope = new ScopeContext($scopes);
		$this->session = new Session($this->database, $registry, scopeContext: $this->scope);
	}

	public function testLocalWriteScopeAppendsDirectConditionsAndPreservesTags(): void
	{
		$access = new SessionAccess($this->database, $this->scope, null, ConversionGateway::createDefault());
		$conditions = new ConditionList();
		$filter = Expr::column('title')->eq('Draft');
		$conditions->add($filter, 'filter.explicit', ['explicit' => true]);

		self::assertTrue($access->guard($this->posts, $this->scope, $conditions));

		[$explicit, $policy] = $conditions->getItems();
		self::assertSame($filter, $explicit->getCondition());
		self::assertSame(['explicit' => true], $explicit->getMeta());
		self::assertSame(['filter.explicit'], $explicit->getTagSet()->all());
		self::assertSame(['policy.visible', 'policy.session'], $policy->getTagSet()->all());
		$scope = $policy->getCondition();
		self::assertInstanceOf(ComparisonCondition::class, $scope);
		self::assertEquals(new ColumnExpr('id'), $scope->left);
	}

	public function testSameReadAndWritePredicateRetainsBothSetsOfTags(): void
	{
		$access = new SessionAccess($this->database, $this->scope, null, ConversionGateway::createDefault());
		$conditions = new ConditionList();
		$field = new FieldRef('posts', 'id', 'id', 'posts');
		$conditions->add($field->eq(1), ['policy.visible', 'scope.read'], ['source' => 'query']);

		self::assertTrue($access->guard($this->posts, $this->scope, $conditions));
		self::assertCount(1, $conditions);
		$item = $conditions->getItems()[0];
		self::assertTrue($item->hasAllTags('policy.visible', 'scope.read', 'policy.session'));
		self::assertSame(['source' => 'query'], $item->getMeta());
	}

	public function testScopeNameAloneCannotReplaceTheWriteGuard(): void
	{
		$access = new SessionAccess($this->database, $this->scope, null, ConversionGateway::createDefault());
		$conditions = new ConditionList();
		$id = new FieldRef('posts', 'id', 'id', 'posts');
		$conditions->add($id->eq(2), 'policy.visible');
		$conditions->add($id->eq('1'), 'policy.visible');
		$conditions->add($id->neq(1), 'policy.visible');
		$conditions->add((new FieldRef('posts', 'id', 'id', 'other'))->eq(1), 'policy.visible');
		$conditions->add(Expr::or($id->eq(1), $id->eq(2)), 'policy.visible');

		self::assertTrue($access->guard($this->posts, $this->scope, $conditions));
		self::assertCount(6, $conditions);
		self::assertEquals([Expr::column('id')->eq(1)], $conditions->getByTag('policy.session'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testScopeAloneCannotAuthorizeLogicalBulkDelete(bool $joined): void
	{
		$query = $this->query($joined);
		self::assertSame([['id' => 1]], $query->select($query->field('id'))->fetchAll());

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('requires explicit where() filter or all()');
		$this->session->bulk($query)->delete();
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testTaggedExplicitFilterAllowsLogicalBulkUpdateWithinTheScope(bool $joined): void
	{
		$query = $this->query($joined);
		$query->whereTagged('filter.draft', $query->field('title')->eq('Draft'));
		$this->session->bulk($query)->update(['title' => 'Published']);

		self::assertTrue($this->session->flush());
		self::assertSame([['title' => 'Published'], ['title' => 'Draft']], $this->database->fetchAll('SELECT title FROM posts ORDER BY id'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testScopeCannotMakeAnIneffectivePhysicalFilterSafe(bool $delete): void
	{
		$bulk = $this->session->bulk($this->posts);
		$id = $bulk->field('id');

		$this->expectException(UnsafeWriteException::class);
		$this->expectExceptionMessage('without an effective WHERE condition');

		if ($delete) {
			$bulk->where(Expr::not(Expr::and($id->in([]), $id->eq(1))), 'filter.empty')->delete();
		} else {
			$bulk->where(Expr::or($id->eq(2), $id->notIn([])), 'filter.empty')->update(['title' => 'Published']);
		}
		$this->session->flush();
	}

	public function testAllAllowsPhysicalBulkDeleteWithinTheScope(): void
	{
		$bulk = $this->session->bulk($this->posts);
		$bulk->where($bulk->field('id')->notIn([]))->all()->delete();

		self::assertTrue($this->session->flush());
		self::assertSame([['id' => 2]], $this->database->fetchAll('SELECT id FROM posts'));
	}

	public function testOrmPreservesColonPolicyEnforcementAndSharedTagSetAcrossCommandAndChangeSet(): void
	{
		$policyTagSet = TagSet::of('policy:tenant');

		$changeSet = ChangeSet::update($this->posts)->set('title', 'Updated');
		$changeSet->where($changeSet->field('id')->eq(1), tag: $policyTagSet);
		$fromChangeSet = Command::fromChangeSet($changeSet);
		self::assertSame($policyTagSet, $fromChangeSet->getConditions()->getItems()[0]->getTagSet());
		self::assertTrue($fromChangeSet->getConditions()->hasPrefix(ConditionTag::POLICY));

		$fromChangeSet->getConditions()->removeByPrefix(ConditionTag::POLICY);

		try {
			$fromChangeSet->freeze();
			self::fail('Expected freeze() to reject removal of policy:tenant from ChangeSet.');
		} catch (LogicException $e) {
			self::assertStringContainsString('Mandatory policy or structural condition was removed', $e->getMessage());
		}

		$direct = ChangeSet::update($this->posts)->set('title', 'Updated');
		$direct->where($direct->field('title')->eq('Draft'), 'filter.explicit');
		$command = Command::fromChangeSet($direct);
		$command->where($command->field('id')->eq(1), tag: 'policy:tenant');
		self::assertTrue($command->getConditions()->hasPrefix(ConditionTag::POLICY));
		$command->getConditions()->removeByTag('policy:*');

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Mandatory policy or structural condition was removed');
		$command->freeze();
	}

	#[DataProviderExternal(TagPrefixCases::class, 'policy')]
	public function testBulkTranslationPreservesPolicyPrefixes(string $tag, bool $matches): void
	{
		$session = new Session($this->database);
		$query = $session->query($this->posts);
		$query->whereTagged([$tag, 'filter.draft'], $query->field('id')->eq(1));
		self::assertSame($matches, $query->hasConditionPrefix(ConditionTag::POLICY));

		$session->on(CommandHook::Enrich, static function (Command $command) use ($tag, $matches): void {
			$conditions = $command->getConditions();
			self::assertSame($matches, $conditions->hasPrefix(ConditionTag::POLICY));
			self::assertSame($matches, $conditions->hasTag($tag));
			self::assertFalse($conditions->hasTag('filter.draft'));
			$conditions->removeByPrefix(ConditionTag::POLICY);
		});

		$other = $query->join($this->posts, JoinType::INNER, 'other');
		$other->on($other->field('id')->eq($query->field('id')));
		$session->bulk($query)->update(['title' => 'Published']);

		if ($matches) {
			$this->expectException(LogicException::class);
			$this->expectExceptionMessage('Mandatory policy or structural condition was removed');
		}
		self::assertTrue($session->flush());
		self::assertSame([['title' => 'Published'], ['title' => 'Draft']], $this->database->fetchAll('SELECT title FROM posts ORDER BY id'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testPolicyOnDirectFilterOrJoinRemainsMandatory(bool $joined): void
	{
		$session = new Session($this->database);
		$query = $session->query($this->posts);
		$query->where($query->field('title')->eq('Draft'));
		$tags = TagSet::of(['filter.visible', 'policy:tenant']);
		if ($joined) {
			$other = $query->join($this->posts, JoinType::INNER, 'other');
			$other->on($other->field('id')->eq($query->field('id')));
			$other->onTagged($tags, $other->field('id')->eq(1));
		} else {
			$query->whereTagged($tags, $query->field('id')->eq(1));
		}

		$session->on(CommandHook::Enrich, static function (Command $command): void {
			self::assertTrue($command->getConditions()->hasTag('policy:tenant'));
			$command->getConditions()->removeByPrefix(ConditionTag::POLICY);
		});

		$session->bulk($query)->update(['title' => 'Bypassed']);

		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('Mandatory policy or structural condition was removed');
		$session->flush();
	}

	public function testBulkBuilderOverLogicalQueryAcceptsSharedTagSetAndRejectsEmptyDotSegments(): void
	{
		$session = new Session($this->database);
		$query = $session->query($this->posts);
		$sharedTagSet = TagSet::of('filter.draft');
		$bulk = $session->bulk($query);
		$bulk->where($query->field('title')->eq('Draft'), $sharedTagSet)->update(['title' => 'Published']);

		self::assertTrue($session->flush());
		self::assertSame([['title' => 'Published'], ['title' => 'Published']], $this->database->fetchAll('SELECT title FROM posts ORDER BY id'));

		$invalidQuery = $session->query($this->posts);
		$this->expectException(InvalidArgumentException::class);
		$session->bulk($invalidQuery)->where($invalidQuery->field('id')->eq(1), TagSet::of('.invalid'));
	}

	private function query(bool $joined): SelectQuery
	{
		$query = $this->session->query($this->posts);
		if ($joined) {
			$other = $query->join($this->posts, JoinType::INNER, 'other');
			$other->on($other->field('id')->eq($query->field('id')));
		}

		return $query;
	}
}
