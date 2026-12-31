<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query;

use InvalidArgumentException;
use ON\Data\Definition\Definitions;
use function ON\Data\Query\query;
use ON\Data\Query\Selection\SelectionItem;
use ON\Data\Query\Selection\SelectionList;
use ON\Data\Query\Selection\SelectionTag;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Database\Query\Tag\TagSet;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\Fixture\TagPrefixCases;

final class SelectionTagTest extends TestCase
{
	public function testOnlyDottedAliasesDistinguishResolvedGroupsFromRoutablePaths(): void
	{
		$query = $this->makeUsersQuery();
		$list = new SelectionList();
		$list->add(
			new SelectionItem($query->title->as('label'), tags: 'first', resolved: true),
			new SelectionItem($query->title->as('label'), tags: 'second'),
		);
		self::assertSame(['first', 'second'], $list->getAll()[0]->getTags());

		$group = new SelectionItem($query->title->as('details.title'), resolved: true);
		$list->add($group->withTags('first')->withMeta(['key' => 1]));
		$list->add($group->withExpression($query->title->as('details.title'))->withTags('second'));
		self::assertSame(['first', 'second'], $list->getAll()[1]->getTags());
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Query expression alias 'details.title' is already selected.");
		$list->add(new SelectionItem($query->title->as('details.title')));
	}

	public function testExpandedStarLosesOnlyItsDefaultMarkerAndCombinesExplicitTags(): void
	{
		$query = $this->makeUsersQuery();
		$copy = $query->copy();
		$copy->getSelections()->expandStar($copy, ['title']);
		self::assertSame(['on.user'], $copy->getSelections()->getAll()[0]->getTags());
		self::assertTrue($query->getSelections()->hasDefault());

		$query->reselect(
			$query->selection($query->all())->tag([SelectionTag::DEFAULT, 'api']),
			$query->selection('title')->tag('card'),
		);
		$query->getSelections()->expandStar($query, ['title']);
		self::assertCount(1, $query->getSelections());
		self::assertSame(['api', 'card'], $query->getSelections()->getAll()[0]->getTags());
	}

	public function testDefaultSelectionTagPromotesWhenExplicitlySelectedAndMergesOnDeduplication(): void
	{
		$query = $this->makeUsersQuery();
		$list = new SelectionList();

		$list->setDefault(new SelectionItem($query->title));
		$defaultStar = $list->getAll()[0];
		self::assertSame(['on.default'], $defaultStar->getTags());
		self::assertTrue($list->hasDefault());

		// Promoting default expression removes on.default and applies the incoming tag + metadata.
		$list->add(new SelectionItem($query->title, tags: 'restapi.request.field', meta: ['source' => 'request']));
		$promoted = $list->getAll()[0];
		self::assertFalse($list->hasDefault());
		self::assertSame(['restapi.request.field'], $promoted->getTags());
		self::assertSame(['source' => 'request'], $promoted->getMeta());

		// Adding same expression under another tag deduplicates and merges tags + metadata.
		$list->add(new SelectionItem($query->title, tags: 'on.relation_key', meta: ['internal' => true]));
		$merged = $list->getAll()[0];
		self::assertCount(1, $list->getAll());
		self::assertSame(['restapi.request.field', 'on.relation_key'], $merged->getTags());
		self::assertSame(['source' => 'request', 'internal' => true], $merged->getMeta());

		// Detach-and-prune: removing on.relation_key leaves title alive because restapi.request.field remains.
		$list->removeByTag('on.relation_key');
		self::assertCount(1, $list->getAll());
		self::assertSame(['restapi.request.field'], $list->getAll()[0]->getTags());

		// Removing remaining prefix drops the entry and updates namedExpressions.
		$list->add(new SelectionItem(x()->literal(1)->as('extra'), tags: 'restapi.request.extra'));
		self::assertTrue($list->hasNamedExpression('extra'));
		$list->removeByPrefix('restapi.request');
		self::assertCount(0, $list->getAll());
		self::assertFalse($list->hasNamedExpression('extra'));
	}

	public function testSelectQueryTaggedAndWithSelectionTagsSurviveCopyAndDetachPrune(): void
	{
		$query = $this->makeUsersQuery();

		$query->select($query->selection($query->id)->tag('on.internal.relation_key'));
		$query->withSelectionTags('restapi.request', function (SelectQuery $q): void {
			$q->withSelectionTags('restapi.request.public', function (SelectQuery $q): void {
				$q->select($q->id, $q->name->as('display_name'));
			}, ['public' => true]);
		}, ['origin' => 'http']);

		self::assertTrue($query->hasSelectionTag('on.internal.relation_key'));
		self::assertTrue($query->hasSelectionPrefix('restapi.request'));
		self::assertCount(2, $query->getSelections()->getByTag('restapi.request.*'));

		$idItem = $query->getSelections()->getAll()[0];
		self::assertSame(
			['on.internal.relation_key', 'restapi.request', 'restapi.request.public'],
			$idItem->getTags(),
		);
		self::assertSame(['origin' => 'http', 'public' => true], $idItem->getMeta());

		$copy = $query->copy();
		$copiedId = $copy->getSelections()->getAll()[0];
		self::assertSame($idItem->getTags(), $copiedId->getTags());
		self::assertSame($idItem->getMeta(), $copiedId->getMeta());

		// Stripping on.internal preserves $copy->id since it is also user/restapi-requested.
		$copy->withoutSelectionPrefix(SelectionTag::INTERNAL);
		self::assertCount(2, $copy->getSelections()->getAll());
		self::assertTrue($copy->getSelections()->hasNamedExpression('display_name'));

		// Stripping restapi.request removes display_name AND id (no tags remain on either).
		$copy->withoutSelectionPrefix('restapi.request');
		self::assertCount(0, $copy->getSelections()->getAll());
		self::assertFalse($copy->getSelections()->hasNamedExpression('display_name'));
	}

	public function testRelationRefSelectTaggedAppendsWithoutWipingExistingSelections(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$users->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id')->end();

		$posts = $definitions->collection('posts');
		$posts->primaryKey('id');
		$posts->field('id', 'int');
		$posts->field('user_id', 'int');
		$posts->field('title', 'string');
		$registry = $definitions->build();

		$query = query($registry->getCollection('users'));
		$rel = $query->relation('posts');
		self::assertTrue($rel->hasDefaultSelection());

		$rel->select($rel->selection('title')->tag('restapi.request.field'));
		self::assertFalse($rel->hasDefaultSelection());

		$rel->select($rel->selection('user_id')->tag('on.internal:fk'));
		$items = $rel->getSelections()->getAll();
		self::assertCount(2, $items);
		self::assertSame(['restapi.request.field'], $items[0]->getTags());
		self::assertSame(['on.internal:fk'], $items[1]->getTags());

		$copy = $query->copy();
		$copiedRel = $copy->relation('posts');
		self::assertCount(2, $copiedRel->getSelections()->getAll());
		$copiedRel->withoutSelectionPrefix(SelectionTag::INTERNAL);
		self::assertCount(1, $copiedRel->getSelections()->getAll());
		self::assertSame('title', $copiedRel->getSelections()->getAll()[0]->getSelectionKey());
	}

	#[DataProviderExternal(TagPrefixCases::class, 'policy')]
	public function testPrefixDetachesOnlyMatchingSelectionContributions(string $tag, bool $matches): void
	{
		$query = $this->makeUsersQuery();
		$shared = TagSet::of([$tag, 'on.internal.fk']);
		$query->select($query->selection($query->id)->tag($shared), $query->selection($query->name)->tag($tag));

		$items = $query->getSelections()->getAll();
		self::assertSame($shared, $items[0]->getTagSet());
		self::assertSame($matches, $query->hasSelectionPrefix('policy'));
		self::assertSame($matches ? $items : [], $query->getSelections()->getByPrefix('policy'));

		$copy = $query->copy()->withoutSelectionPrefix('missing', 'policy');
		$remaining = $copy->getSelections()->getAll();
		self::assertCount($matches ? 1 : 2, $remaining);
		self::assertSame($matches ? ['on.internal.fk'] : $shared->all(), $remaining[0]->getTags());
		self::assertSame($items, $query->getSelections()->getAll());
	}

	public function testRejectsInvalidSharedTagSet(): void
	{
		$query = $this->makeUsersQuery();
		$this->expectException(InvalidArgumentException::class);
		$query->select($query->selection($query->name)->tag(TagSet::of('.invalid')));
	}

	private function makeUsersQuery(): SelectQuery
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users');
		$users->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('title', 'string');
		$registry = $definitions->build();

		return query($registry->getCollection('users'));
	}
}
