<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Persistence;

use LogicException;
use ON\Data\Database\Exception\UnsupportedQueryException;
use ON\Data\DataRuntime;
use ON\Data\Definition\Build\DefinitionBuildContext;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Exception\RelationException;
use ON\Data\Definition\Registry;
use ON\Data\Definition\Relation\AbstractRelation;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\ReferenceSide;
use ON\Data\Definition\Relation\RelationCardinality;
use ON\Data\Definition\Relation\RelationInterface;
use ON\Data\Definition\Relation\RelationResultSourceInterface;
use ON\Data\Definition\Relation\RelationSchema;
use ON\Data\Definition\Relation\RelationSchemaResolverInterface;
use ON\Data\Definition\Relation\ResolvesRelationSchema;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Reconciliation\ReconciliationIssueKind;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Exception\RelationSelectionException;
use ON\Data\Query\Exception\UnknownQueryMemberException;
use ON\Data\Query\Expression\FieldRef;
use function ON\Data\Query\x;
use ON\Data\Schema\Computed;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RelationSelection;
use ON\Data\Schema\RepresentationSchema;
use ON\Database\Database;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

#[RequiresPhpExtension('pdo_sqlite')]
final class RelationFieldTest extends TestCase
{
	public function testGroupNamesOnlyAffectPresentation(): void
	{
		$pdo = new class ('sqlite::memory:') extends PDO {
			public array $statements = [];

			public function prepare(string $query, array $options = []): PDOStatement|false
			{
				$this->statements[] = $query;

				return parent::prepare($query, $options);
			}
		};
		[$query] = $this->fixture(db: Database::fromPdo($pdo));
		$query->tags->select('name', 'position');
		$pdo->statements = [];
		self::assertSame([['name' => 'PHP', 'position' => 1]], $query->fetchOne(1)['tags']);
		$flat = $pdo->statements;
		self::assertSame(1, substr_count(implode(' ', $flat), 'sort_position'));
		$pdo->statements = [];
		$tags = $query->tags;
		$tags->reselect('name', $tags->position->as('rank'), new ObjectSelection('details', 'position'));
		self::assertSame([['name' => 'PHP', 'rank' => 1, 'details' => ['position' => 1]]], $query->fetchOne(1)['tags']);
		self::assertSame($flat, $pdo->statements);
		$pdo->statements = [];
		$tags->reselect('name');
		$query->fetchOne(1);
		self::assertStringNotContainsString('sort_position', implode(' ', $pdo->statements));
		foreach (['@', 'membership'] as $key) {
			$pdo->statements = [];
			$query->tags->reselect('name', new ObjectSelection($key, 'position'));
			self::assertSame([['name' => 'PHP', $key => ['position' => 1]]], $query->fetchOne(1)['tags']);
			self::assertSame($flat, $pdo->statements);
		}
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testGroupedFieldsKeepTheirSourceAndWritePolicy(bool $writable): void
	{
		[$query, $session, $db] = $this->fixture($writable);
		$query->tags->select('name', new ObjectSelection('membership', 'position'));
		$schema = $query->getRepresentationSchema();
		$items = $schema->getRelation('tags')->getRelatedSchema();
		self::assertSame('post_tags', $items->getField('membership.position')->getCollectionName());
		self::assertSame($writable, $items->getField('membership.position')->isWritable());
		$reopened = DataRuntime::fromDatabase($db)->query($schema);
		self::assertSame([['name' => 'PHP', 'membership' => ['position' => 4]]], $reopened->fetchOne(2)['tags']);
		[$one, $two, $empty] = $query->to(stdClass::class)->writable($session)->fetchAll();
		self::assertSame([], $empty->tags);
		self::assertSame(1, $one->tags[0]->membership->position);
		$two->tags[0]->membership->position = 8;
		self::assertSame(! $writable, $session->flush(forceRollback: true));
		self::assertSame([1, 4], array_column($db->fetchAll('SELECT sort_position FROM post_tags ORDER BY post_id'), 'sort_position'));
		self::assertTrue($session->flush());
		self::assertSame([1, $writable ? 8 : 4], array_column($db->fetchAll('SELECT sort_position FROM post_tags ORDER BY post_id'), 'sort_position'));
		self::assertTrue($session->flush());
	}

	public function testRootBindsBothCardinalitiesAndReopensWithoutChangingTheOriginal(): void
	{
		[, , $db, $registry] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$schema = new RepresentationSchema($posts, [
			'id',
			new RelationSelection('author', ['name']),
			'tags' => [
				'name',
				'rank' => 'position',
				'creator' => ['label' => 'name'],
			],
		]);
		self::assertSame('', $schema->getPath());
		self::assertSame(['id', 'author', 'tags'], array_keys($schema->getNodes()));
		self::assertTrue($schema->getRelation('author')->isSingle());
		self::assertTrue($schema->getRelation('tags')->isMany());
		$rank = $schema->getRelation('tags')->getRelatedSchema()->getField('rank');
		self::assertSame('post_tags', $rank->getCollectionName());
		self::assertTrue($rank->isReadOnly());

		$runtime = DataRuntime::fromDatabase($db);
		$query = $runtime->query($schema);
		$query->select('authorId');
		$query->tags->reselect('position');
		$edited = $query->fetchOne(1);
		self::assertSame(20, $edited['authorId']);
		self::assertSame([['position' => 1, 'creator' => ['label' => 'Creator']]], $edited['tags']);
		self::assertSame([
			'id' => 1,
			'author' => ['name' => 'Ada'],
			'tags' => [['name' => 'PHP', 'rank' => 1, 'creator' => ['label' => 'Creator']]],
		], $runtime->query($schema)->fetchOne(1));

		$this->expectException(InvalidSchemaException::class);
		$schema->getRelation('author')->getRelatedSchema()->insert($rank);
	}

	public function testRelationDefinitionMustBelongToThisOwner(): void
	{
		[, , , $first] = $this->fixture();
		[, , , $second] = $this->fixture();
		$foreign = $second->getCollection('posts')->getRelation('tags');
		$this->expectException(InvalidSchemaException::class);
		new RepresentationSchema($first->getCollection('posts'), [new RelationSelection($foreign, ['name'])]);
	}

	public function testOneFieldRequestCanResolveAgainstIndependentRelations(): void
	{
		[, , $db, $registry] = $this->fixture();
		$name = 'name';
		$schema = new RepresentationSchema($registry->getCollection('posts'), [
			'author' => ['writer' => $name],
			'tags' => ['label' => $name],
		]);

		$writer = $schema->getRelation('author')->getRelatedSchema()->getField('writer');
		$label = $schema->getRelation('tags')->getRelatedSchema()->getField('label');
		self::assertSame('authors', $writer->getCollectionName());
		self::assertSame('tags', $label->getCollectionName());
		self::assertSame('name', $writer->getFieldName());
		self::assertSame('name', $label->getFieldName());
		self::assertSame([
			'author' => ['writer' => 'Ada'],
			'tags' => [['label' => 'PHP']],
		], DataRuntime::fromDatabase($db)->query($schema)->fetchOne(1));
	}

	public function testGroupedTreeAndLookupShareTheSameResolvedFields(): void
	{
		[, , , $registry] = $this->fixture(true);
		$schema = new RepresentationSchema($registry->getCollection('posts'), [
			'tags' => [
				'details' => new ObjectSelection([
					'label' => 'name',
					'meta' => new ObjectSelection(['rank' => 'position']),
				]),
			],
		]);
		$tags = $schema->getRelation('tags')->getRelatedSchema();
		$details = $tags->getNodes()['details'];
		self::assertSame($tags->getField('details.label'), $details->children['label']);
		self::assertSame($tags->getField('details.meta.rank'), $details->children['meta']->children['rank']);
		self::assertSame('post_tags', $tags->getField('details.meta.rank')->getCollectionName());
		self::assertTrue($tags->getField('details.meta.rank')->isWritable());
	}

	public function testNamedNodesGroupFieldsAcrossSourcesAndReconcileSharedTargets(): void
	{
		[, $session, $db, $registry] = $this->fixture(true);
		$posts = $registry->getCollection('posts');
		$tags = $registry->getCollection('tags');
		$membership = $registry->getCollection('post_tags');
		$schema = new RepresentationSchema($posts, [
			'id' => $posts->getField('id'),
			'authorName' => 'author.name',
			'tags' => new RelationSelection($posts->getRelation('tags'), [
				'membership' => new ObjectSelection([
					'label' => $tags->getField('name'),
					'meta' => new ObjectSelection(['rank' => $membership->getField('position')]),
				]),
			]),
		]);
		$query = DataRuntime::fromDatabase($db)->query($schema);
		self::assertSame(['id' => 1, 'authorName' => 'Ada', 'tags' => [['membership' => ['label' => 'PHP', 'meta' => ['rank' => 1]]]]], $query->fetchOne(1));
		[$first, $second] = $query->to(stdClass::class)->writable($session)->fetchAll();
		$first->tags[0]->membership->label = 'Shared';
		$second->tags[0]->membership->meta->rank = 7;
		self::assertTrue($session->flush());
		self::assertSame('Shared', $second->tags[0]->membership->label);
		self::assertSame(['name' => 'Shared'], $db->fetchOne('SELECT name FROM tags'));
		self::assertSame([1, 7], array_column($db->fetchAll('SELECT sort_position FROM post_tags ORDER BY post_id'), 'sort_position'));
		self::assertTrue($session->flush());
	}

	#[TestWith(['filter'])]
	#[TestWith(['order'])]
	public function testReferencesOutsideSelectionStillRequireMembershipReadPermission(string $clause): void
	{
		[, , $db, $registry] = $this->fixture();
		$query = DataRuntime::fromDatabase($db)->forUser('reader')->query($registry->getCollection('posts'));
		$tags = $query->tags;
		$tags->select('name');
		match ($clause) {
			'filter' => $tags->where($tags->position->eq(1)),
			'order' => $tags->orderBy($tags->position->asc()),
		};
		$this->expectException(AccessDeniedException::class);
		$query->fetchOne(1);
	}

	public function testGroupingCannotBypassMembershipReadPolicy(): void
	{
		[, , $db, $registry] = $this->fixture();
		$query = DataRuntime::fromDatabase($db)->forUser('reader')->query($registry->getCollection('posts'));
		$query->tags->select(new ObjectSelection('membership', 'name', new ObjectSelection('details', 'position')));
		$this->expectException(AccessDeniedException::class);
		$query->fetchOne(1);
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testReopenedAliasRetainsTheMembershipBinding(bool $writable): void
	{
		[, $session, $db, $registry] = $this->fixture($writable);
		$posts = $registry->getCollection('posts');
		$model = new RepresentationSchema($posts, [
			'id',
			'tags' => ['rank' => 'position'],
		]);
		$runtime = DataRuntime::fromDatabase($db);
		$query = $runtime->query($model);
		self::assertSame([['rank' => 1]], $query->fetchOne(1)['tags']);
		$reopened = $runtime->query($query->getRepresentationSchema());
		$post = $reopened->to(stdClass::class)->writable($session)->fetchOne(1);
		$post->tags[0]->rank = 6;
		self::assertTrue($session->flush());
		self::assertSame([['rank' => $writable ? 6 : 1]], $query->fetchOne(1)['tags']);

		$this->expectException(AccessDeniedException::class);
		$runtime->forUser('reader')->query($model)->fetchOne(1);
	}

	public function testNestedArrayGroupsPublishConfirmedValuesAndAdvanceBothBaselines(): void
	{
		[$query, $session, $db] = $this->fixture(true);
		$query->tags->select(new ObjectSelection('details', new ObjectSelection('values', 'name', 'position')));
		[$one, $two] = $query->to(stdClass::class)->writable($session)->fetchAll();
		$tag = $two->tags[0];
		$tag->details = ['values' => (array) $tag->details->values];
		$one->tags[0]->details->values->name = 'Shared';
		$tag->details['values']['position'] = 8;
		self::assertTrue($session->flush());
		self::assertSame(['name' => 'Shared', 'position' => 8], $tag->details['values']);
		$baseline = $session->representations->getRepresentation($tag)->getValues();
		self::assertSame('Shared', $baseline['details.values.name']);
		self::assertSame(8, $baseline['details.values.position']);
		self::assertTrue($session->flush());
		self::assertSame(['name' => 'Shared'], $db->fetchOne('SELECT name FROM tags'));
		self::assertSame([1, 8], array_column($db->fetchAll('SELECT sort_position FROM post_tags ORDER BY post_id'), 'sort_position'));
	}

	public function testGroupingRootIdentityAndToOneFieldKeepsIndependentRecords(): void
	{
		[, $session, $db, $registry] = $this->fixture();
		$query = DataRuntime::fromDatabase($db)->query($registry->getCollection('posts'));
		$query->select(new ObjectSelection('info', 'id', writer: 'author.name'));
		$copy = $query->copy();
		self::assertSame(['info' => ['id' => 1, 'writer' => 'Ada']], $copy->fetchOne(1));
		$reopened = DataRuntime::fromDatabase($db)->query($copy->getRepresentationSchema());
		$post = $reopened->to(stdClass::class)->writable($session)->fetchOne(1);
		$post->info->writer = 'Changed';
		self::assertTrue($session->flush());
		self::assertSame(['info' => ['id' => 1, 'writer' => 'Changed']], $copy->fetchOne(1));
	}

	public function testFieldDefinitionFromAnotherSourceCannotBindByCoincidentalName(): void
	{
		[$query, , , $registry] = $this->fixture();
		$author = $registry->getCollection('authors');
		$this->expectException(InvalidSchemaException::class);
		$query->tags->select(new ObjectSelection('membership', $author->getField('name')));
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testDottedAliasCannotShadowGroupedFields(bool $groupFirst): void
	{
		[$query] = $this->fixture();
		$group = new ObjectSelection('info', 'id');
		$alias = $query->id->as('info.id');
		$query->select(...($groupFirst ? [$group, $alias] : [$alias, $group]));
		$this->expectException(InvalidSchemaException::class);
		$query->getRepresentationSchema();
	}

	#[TestWith(['postId'])]
	#[TestWith(['sort_position'])]
	public function testGroupsRespectExposedLogicalNames(string $field): void
	{
		[$query] = $this->fixture();
		$this->expectException(InvalidSchemaException::class);
		$query->tags->select(new ObjectSelection('membership', $field));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testSharedTargetAndIndependentMemberships(bool $writable): void
	{
		[$query, $session, $db, $registry] = $this->fixture($writable);
		$query->tags->select('name');
		self::assertSame(['id' => 1, 'authorName' => 'Ada', 'tags' => [['name' => 'PHP']]], $query->fetchOne(1));
		$query->tags->select('name', 'position');
		$model = $query->getRepresentationSchema();
		$items = $model->getRelation('tags')->getRelatedSchema();
		self::assertSame('tags', $items->getField('name')->getCollectionName());
		self::assertSame('post_tags', $items->getField('position')->getCollectionName());
		self::assertSame($writable, $items->getField('position')->isWritable());
		$reopened = DataRuntime::fromDatabase($db)->query($model);
		self::assertSame([['name' => 'PHP', 'position' => 4]], $reopened->fetchOne(2)['tags']);

		$posts = $query->to(stdClass::class)->writable($session)->fetchAll();
		self::assertSame(['name' => 'PHP', 'position' => 1], (array) $posts[0]->tags[0]);
		self::assertSame(['name' => 'PHP', 'position' => 4], (array) $posts[1]->tags[0]);
		self::assertSame([], $posts[2]->tags);
		self::assertSame(1, $session->recordStore->query($registry->getCollection('tags'))->count());
		self::assertSame(2, $session->recordStore->query($registry->getCollection('post_tags'))->count());
		$posts[0]->tags[0]->name = 'Shared';
		$posts[1]->tags[0]->position = 7;
		self::assertTrue($session->flush());
		self::assertSame('Shared', $posts[1]->tags[0]->name);
		self::assertSame(['name' => 'Shared'], $db->fetchOne('SELECT name FROM tags'));
		self::assertSame([1, $writable ? 7 : 4], array_column($db->fetchAll('SELECT sort_position FROM post_tags ORDER BY post_id'), 'sort_position'));
		self::assertTrue($session->flush());
	}

	public function testReplacingSharedTargetKeepsEachMembershipOnRetry(): void
	{
		[$query, $session, $db] = $this->fixture(true);
		$query->tags->select('name', 'position');
		[$first, $second] = $query->to(stdClass::class)->writable($session)->fetchAll();
		$session->relation($first, 'tags')->replace([10]);
		$first->tags[0]->position = 6;
		self::assertFalse($session->flush(forceRollback: true));
		$first->tags[0]->position = 8;
		self::assertTrue($session->flush());
		self::assertSame([8, 4], array_column($db->fetchAll('SELECT sort_position FROM post_tags ORDER BY post_id'), 'sort_position'));
		self::assertSame(8, $first->tags[0]->position);
		self::assertSame(4, $second->tags[0]->position);
	}

	public function testAliasesAndPaginationKeepSeparateObservations(): void
	{
		[$query] = $this->fixture();
		$first = $query->relation('tags', as: 'firstTag');
		$empty = $query->relation('tags', as: 'filtered');
		$first->select('position')->limit(1);
		$empty->select('position')->where($empty->id->eq(12))->limit(1);
		$rows = $query->copy()->fetchAll();
		self::assertSame([[['position' => 1]], [['position' => 4]], []], array_column($rows, 'firstTag'));
		self::assertSame([[], [], []], array_column($rows, 'filtered'));
	}

	public function testFailureInLaterBranchPreservesMembershipBaselineForRetry(): void
	{
		[$query, $session, $db, $registry] = $this->fixture(true);
		$query->tags->select('name', 'position');
		$post = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$tracked = $session->representations->getRepresentation($post->tags[0]);
		$baseline = $tracked->getValues();
		$pivot = $registry->getCollection('post_tags');
		$link = $session->recordStore->find($pivot->getKey(['postId' => 1, 'tagId' => 10]));
		$db->sql('UPDATE post_tags SET sort_position = 6 WHERE post_id = 1');
		$query->tags->creator->select(new FailingLabel());

		try {
			$query->fetchOne(1);
			self::fail('The nested projection should fail.');
		} catch (RuntimeException $error) {
			self::assertSame('Invalid creator', $error->getMessage());
		}
		self::assertSame($tracked, $session->representations->getRepresentation($post->tags[0]));
		self::assertSame($baseline, $tracked->getValues());
		self::assertSame(1, $link->get('position'));
		$query->tags->creator->reselect('name');
		$retry = $query->fetchOne(1);
		self::assertSame(6, $retry->tags[0]->position);
		self::assertSame('Creator', $retry->tags[0]->creator->name);
		self::assertSame($link->getIdentity(), $session->recordStore->find($pivot->getKey(['postId' => 1, 'tagId' => 10]))->getIdentity());
	}

	public function testRepeatedDestinationUsesOccurrenceIdentityBeforePagination(): void
	{
		[$query, , $db] = $this->fixture(repeated: true);
		$db->sql('INSERT INTO post_tags VALUES (1, 10, 9, 2)');
		$query->tags->select('name', 'position');
		self::assertCount(2, $query->fetchOne(1)['tags']);
		$query->tags->offset(1)->limit(1);
		self::assertSame([['name' => 'PHP', 'position' => 9]], $query->fetchOne(1)['tags']);
		self::assertSame([], $query->fetchOne(2)['tags']);
	}

	#[TestWith([0, [9]])]
	#[TestWith([1, [1]])]
	#[TestWith([null, []])]
	public function testRemovingOccurrencesUsesTheirKeysAcrossRollbackAndMultipleProjections(?int $index, array $remaining): void
	{
		[$query, $session, $db] = $this->fixture(true, repeated: true);
		$db->sql('INSERT INTO post_tags VALUES (1, 10, 9, 2)');
		$query->tags->select('name', 'position');
		$query->to(stdClass::class)->writable($session);
		$one = $query->fetchOne(1);
		$other = $query->fetchOne(1);
		$positions = static fn () => array_column($db->fetchAll('SELECT sort_position FROM post_tags WHERE post_id = 1 ORDER BY slot'), 'sort_position');
		if ($index === null) {
			$one->tags = [];
		} else {
			array_splice($one->tags, $index, 1);
		}
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([1, 9], $positions());
		self::assertTrue($session->flush());
		self::assertSame($remaining, $positions());
		self::assertSame($remaining, array_column($one->tags, 'position'));
		self::assertSame($remaining, array_column($other->tags, 'position'));
		self::assertTrue($session->flush());
		self::assertSame($remaining, $positions());
		self::assertSame([['name' => 'PHP', 'position' => 4]], array_map('get_object_vars', $query->fetchOne(2)->tags));
	}

	public function testDetachUsesTheSelectedOccurrenceEvenFromAPartialRead(): void
	{
		[$query, $session, $db] = $this->fixture(true, repeated: true);
		$db->sql('INSERT INTO post_tags VALUES (1, 10, 9, 2)');
		$query->tags->select('name', $query->tags->position->as('rank'));
		$query->to(stdClass::class)->writable($session);
		$full = $query->fetchOne(1);
		$query->tags->offset(1)->limit(1);
		$partial = $query->fetchOne(1);
		self::assertSame([9], array_column($partial->tags, 'rank'));
		$session->relation($partial, 'tags')->detach($partial->tags[0]);
		self::assertTrue($session->flush());
		self::assertSame([], $partial->tags);
		self::assertSame([1], array_column($full->tags, 'rank'));
		self::assertTrue($session->flush());
		self::assertSame([['slot' => 1]], $db->fetchAll('SELECT slot FROM post_tags WHERE post_id=1'));
	}

	public function testDetachRejectsAMembershipFromAnotherOwner(): void
	{
		[$query, $session, $db] = $this->fixture(true);
		$query->tags->select('name', 'position');
		$query->to(stdClass::class)->writable($session);
		$one = $query->fetchOne(1);
		$other = $query->fetchOne(2);
		$session->relation($one, 'tags')->detach($other->tags[0]);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Membership does not match the relation endpoints.');

		try {
			$session->flush();
		} finally {
			self::assertCount(2, $db->fetchAll('SELECT * FROM post_tags'));
		}
	}

	public function testAttachCannotBorrowAnotherOwnersMembershipProjection(): void
	{
		[$query, $session, $db] = $this->fixture(true);
		$query->tags->select('name', 'position');
		$query->to(stdClass::class)->writable($session);
		$one = $query->fetchOne(1);
		$three = $query->fetchOne(3);
		$session->relation($three, 'tags')->attach(10);
		self::assertTrue($session->flush());
		self::assertSame([['tag_id' => 10]], $db->fetchAll('SELECT tag_id FROM post_tags WHERE post_id=3'));
		self::assertSame([], $three->tags);
		self::assertTrue($session->getLastReconciliation()->hasIssueFor($three, 'tags', ReconciliationIssueKind::UnrepresentableMember));
		self::assertSame(1, $one->tags[0]->position);
	}

	public function testTargetReplacementKeepsAllOccurrencesAndTheirEditableIdentities(): void
	{
		[$query, $session, $db] = $this->fixture(true, repeated: true);
		$db->sql('INSERT INTO post_tags VALUES (1, 10, 9, 2)');
		$query->tags->select('name', 'position');
		$one = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$original = $one->tags;
		$session->relation($one, 'tags')->replace([10]);
		$one->tags[1]->position = 8;
		self::assertTrue($session->flush());
		self::assertSame($original, $one->tags);
		self::assertSame([1, 8], array_column($one->tags, 'position'));
		array_shift($one->tags);
		self::assertTrue($session->flush());
		self::assertSame([['slot' => 2, 'sort_position' => 8]], $db->fetchAll('SELECT slot, sort_position FROM post_tags WHERE post_id=1'));
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testReplacementDoesNotRecreateARemovedOccurrence(bool $sameFlush): void
	{
		[$query, $session, $db] = $this->fixture(true, repeated: true);
		$db->sql('INSERT INTO post_tags VALUES (1, 10, 9, 2)');
		$query->tags->select('name', 'position');
		$one = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		if ($sameFlush) {
			$session->relation($one, 'tags')->replace([10]);
		}
		array_shift($one->tags);
		self::assertTrue($session->flush());
		$session->relation($one, 'tags')->replace([10]);
		self::assertTrue($session->flush());
		self::assertSame([['slot' => 2]], $db->fetchAll('SELECT slot FROM post_tags WHERE post_id=1'));
		self::assertSame([9], array_column($one->tags, 'position'));
		$session->relation($one, 'tags')->replace([]);
		self::assertTrue($session->flush());
		self::assertSame([], $one->tags);
		self::assertTrue($session->flush());
	}

	public function testSelectionRequiresAccessToTheOrigin(): void
	{
		[, , $db, $registry] = $this->fixture();
		$query = DataRuntime::fromDatabase($db)->forUser('reader')->query($registry->getCollection('posts'));
		$query->tags->select('name');
		self::assertSame([['name' => 'PHP']], $query->fetchOne(1)['tags']);
		$query->tags->select('position');
		$this->expectException(AccessDeniedException::class);
		$query->fetchOne(1);
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testFluentMembershipReferenceKeepsItsSourceAcrossCopiesAndReopening(bool $writable): void
	{
		[$query, $session, $db] = $this->fixture($writable);
		$tags = $query->tags;
		$position = $tags->position;
		$tags->select($tags->name, $position->as('rank'));
		self::assertSame([['name' => 'PHP', 'rank' => 1]], $query->copy()->fetchOne(1)['tags']);
		$runtime = DataRuntime::fromDatabase($db);
		$schema = $query->getRepresentationSchema();
		$post = $runtime->query($schema)->to(stdClass::class)->writable($session)->fetchOne(2);
		$post->tags[0]->rank = 7;
		self::assertTrue($session->flush());
		$tags->reselect($position);
		self::assertSame([['position' => $writable ? 7 : 4]], $query->fetchOne(2)['tags']);
		self::assertSame([['position' => 1]], $query->fetchOne(1)['tags']);

		$this->expectException(AccessDeniedException::class);
		$runtime->forUser('reader')->query($schema)->fetchOne(1);
	}

	#[TestWith(['postId'])]
	#[TestWith(['sort_position'])]
	public function testFluentMembershipReferencesRequireExplicitLogicalExposure(string $field): void
	{
		[$query] = $this->fixture();
		$this->expectException(UnknownQueryMemberException::class);
		$query->tags->select($query->tags->$field->as('rank'));
	}

	public function testTrackedFieldsUseTheMembershipLinkAndShareTheTargetRecord(): void
	{
		[$query, $session] = $this->fixture();
		$tags = $query->tags;
		$tags->select('name', $tags->position->as('rank'));
		[$one, $two] = $query->to(stdClass::class)->writable($session)->fetchAll();
		$first = $session->representations->getRepresentation($one->tags[0]);
		$second = $session->representations->getRepresentation($two->tags[0]);
		self::assertSame($first->getRootRecord(), $second->getRootRecord());
		self::assertSame('tags', $first->getRootRecord()->collection->getName());
		self::assertNotSame($first->getOccurrence(), $second->getOccurrence());
		foreach ([$first, $second] as $item) {
			$rank = $item->getSchema()->getField('rank');
			self::assertSame([], $rank->getSourcePath());
			self::assertSame(['tag'], $item->getSchema()->getField('name')->getSourcePath());
			self::assertSame($tags->getDefinition()->getRelationPath(), $tags->getRelationPath());
			self::assertSame($item->getRootRecord(), $item->getSourceFor('name'));
			self::assertSame('post_tags', $item->getOccurrence()->collection->getName());
			self::assertSame($item->getOccurrence(), $item->getSource($rank->getSourcePathKey()));
		}
	}

	public function testFlatSelectionCannotLoseAnIntermediateSource(): void
	{
		$defs = new Definitions();
		$posts = $defs->collection('posts')->primaryKey('id');
		$posts->field('id', 'int');
		$defs->collection('tags')->primaryKey('id')->field('id', 'int');
		$pivot = $defs->collection('featured')->primaryKey('postId');
		$pivot->field('postId', 'int');
		$pivot->field('tagId', 'int');
		$pivot->field('position', 'int');
		$pivot->belongsTo('tag', 'tags')->innerKey('tagId')->outerKey('id');
		$posts->relation('featuredTag', FeaturedTag::class)->collection('tags')->innerKey('id')->outerKey('id')
			->through('featured')->innerKey('postId')->outerKey('tagId')->expose('position');
		$owner = $defs->build()->getCollection('posts');
		$nested = new RepresentationSchema($owner, ['featuredTag' => ['position']]);
		self::assertSame([], $nested->getRelation('featuredTag')->getOccurrenceSource()->getPath());

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('own relation');
		new RepresentationSchema($owner, ['rank' => 'featuredTag.position']);
	}

	public function testFlatAliasesOfTheSameDefinitionKeepDifferentSourcePaths(): void
	{
		[$query] = $this->fixture();
		$first = $query->relation('author', 'firstAuthor');
		$second = $query->relation('author', 'secondAuthor');
		self::assertSame($first->getDefinition(), $second->getDefinition());
		$query->select($first->name->as('firstName'), $second->name->as('secondName'));
		$row = $query->fetchOne(1);
		self::assertSame('Ada', $row['firstName']);
		self::assertSame('Ada', $row['secondName']);
		$schema = $query->getRepresentationSchema();
		self::assertSame(['firstAuthor'], $schema->getField('firstName')->getSourcePath());
		self::assertSame(['secondAuthor'], $schema->getField('secondName')->getSourcePath());
		self::assertNotSame($schema->getSource(['firstAuthor']), $schema->getSource(['secondAuthor']));
	}

	public function testExplicitSourceLinksMustMatchTheNumberOfPathSegments(): void
	{
		[, , , $registry] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$this->expectException(InvalidSchemaException::class);
		new FieldNode('name', $registry->getCollection('tags'), 'name', sourceLinks: [$posts->getRelation('tags')]);
	}

	public function testDefinitionsResolveDirectAndRelatedMembersWithoutQueryObjects(): void
	{
		[, , , $registry] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$tags = $registry->getCollection('tags');
		$resolved = $posts->resolveMember('tags');
		self::assertSame([], $resolved->via);
		self::assertSame($tags->getField('name'), $tags->resolveMember('name')->member);
		self::assertNull($tags->resolveMember('missing'));
		$relation = $resolved->member;
		self::assertSame($posts->getRelation('tags'), $relation);
		$name = $relation->resolveMember('name');
		$creator = $relation->resolveMember('creator');
		self::assertSame($tags->getField('name'), $name->member);
		self::assertSame($tags->getRelation('creator'), $creator->member);
		self::assertSame([$relation->getResultRelation()], $name->via);
		self::assertSame($name->via, $creator->via);
		$position = $relation->resolveMember('position');
		self::assertSame([], $position->via);
		self::assertSame($registry->getCollection('post_tags')->getField('position'), $position->member);
		self::assertSame($relation, $position->exposedBy);
		self::assertFalse($position->writable);
		self::assertNull($relation->resolveMember('postId'));
	}

	public function testMembershipFieldsAreOrdinaryReferencesScopedToTheirBranch(): void
	{
		[$query] = $this->fixture();
		$a = $query->relation('tags', 'first');
		$b = $query->relation('tags', 'second');
		self::assertInstanceOf(FieldRef::class, $a->position);
		self::assertSame($a->position, $a->field('position'));
		self::assertSame($a->getDefinition(), $a->position->getSourceRelation());
		self::assertNotSame($a->position, $b->position);
		$a->select('position');
		$b->select($b->position->as('rank'));
		$copy = $query->copy();
		$row = $copy->fetchOne(2);
		self::assertSame([['position' => 4]], $row['first']);
		self::assertSame([['rank' => 4]], $row['second']);
	}

	#[TestWith(['expression'])]
	#[TestWith(['flatten'])]
	public function testMembershipFieldCannotBeMisqualifiedAsATargetColumn(string $use): void
	{
		[$query] = $this->fixture();
		$tags = $query->tags;
		$tags->select('name');
		$this->expectException(UnsupportedQueryException::class);
		match ($use) {
			'expression' => $tags->select($tags->position->sum()->as('total')),
			'flatten' => $query->select($tags->position),
		};
		$query->fetchAll();
	}

	#[TestWith([true])]
	#[TestWith([false])]
	public function testForeignKeyAliasSelectsTheRelatedIdentifierInEitherOrder(bool $relationFirst): void
	{
		[, $session, $db, $registry] = $this->fixture();
		$query = $session->query($registry->getCollection('posts'));
		if ($relationFirst) {
			$query->author->select('name');
		}
		$query->select('id', $query->authorId->as('author.code'));
		if (! $relationFirst) {
			$query->author->select('name')->separate();
		}
		$schema = $query->getRepresentationSchema();
		$code = $schema->getRelation('author')->getRelatedSchema()->getField('code');
		self::assertSame('authors', $code->getCollectionName());
		self::assertSame('id', $code->getFieldName());
		$expected = ['id' => 1, 'author' => ['name' => 'Ada', 'code' => 20]];
		self::assertSame($expected, $query->fetchOne(1));
		self::assertSame($expected, DataRuntime::fromDatabase($db)->query($schema)->fetchOne(1));

		$post = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		$post->author->name = 'Jane';
		$session->flush();
		self::assertSame(['name' => 'Jane'], $db->fetchOne('SELECT name FROM authors WHERE id=20'));
		$post->author->code = 21;
		$this->expectException(LogicException::class);
		$this->expectExceptionMessage('authors.id');
		$session->flush();
	}

	#[TestWith([false, false])]
	#[TestWith([false, true])]
	#[TestWith([true, false])]
	#[TestWith([true, true])]
	public function testScalarAndNestedAliasesConflictInEitherOrder(bool $groupFirst, bool $withRelation): void
	{
		[, $session, , $registry] = $this->fixture();
		$query = $session->query($registry->getCollection('posts'));
		$group = $query->id->as('details.code');
		$scalar = $query->authorId->as('details');
		$query->select(...($groupFirst ? [$group, $scalar] : [$scalar, $group]));
		if ($withRelation) {
			$query->author->select('name');
		}
		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage("Conflicting dotted-key path 'details'");
		if ($withRelation) {
			$query->getRepresentationSchema();
		} else {
			$query->where($query->id->eq(999))->fetchAll();
		}
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testQualifiedFieldNestsAcrossReadsAndFlush(bool $withTags): void
	{
		[, $session, $db, $registry] = $this->fixture();
		$query = $session->query($registry->getCollection('posts'));
		$query->select('id', $query->author->name, $query->authorId->as('details.reference'));
		$expected = ['id' => 1, 'details' => ['reference' => 20], 'author' => ['name' => 'Ada']];
		if ($withTags) {
			$query->tags->select('name');
			$expected['tags'] = [['name' => 'PHP']];
		}
		self::assertSame($expected, $query->fetchOne(1));
		$reopened = DataRuntime::fromDatabase($db)->query($query->getRepresentationSchema());
		self::assertTrue($reopened->getRepresentationSchema()->hasRelation('author'));
		self::assertSame($expected, $reopened->fetchOne(1));
		$post = $query->to(stdClass::class)->writable($session)->fetchOne(1);
		self::assertSame('Ada', $post->author->name);
		self::assertObjectNotHasProperty('author.name', $post);
		$session->flush();
		self::assertSame(['author_id' => 20], $db->fetchOne('SELECT author_id FROM posts WHERE id=1'));
		self::assertCount(3, $db->fetchAll('SELECT id FROM authors'));

		$session->update(['id' => 20, 'name' => 'Jane'], $registry->getCollection('authors'));
		$session->flush();
		self::assertSame('Jane', $post->author->name);
		self::assertObjectNotHasProperty('id', $post->author);
		$post->author->name = 'Jo';
		self::assertTrue($session->flush());
		self::assertSame(['name' => 'Jo'], $db->fetchOne('SELECT name FROM authors WHERE id=20'));
		self::assertSame(['author_id' => 20], $db->fetchOne('SELECT author_id FROM posts WHERE id=1'));
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testQualifiedFieldsMergeIntoTheSelectedRelation(bool $alias): void
	{
		[, $session, $db, $registry] = $this->fixture();
		$query = $session->query($registry->getCollection('posts'));
		$query->select('id', $query->author->name);
		if ($alias) {
			$query->select($query->authorId->as('author.code'));
		} else {
			$query->author->select($query->author->id->as('code'));
		}
		$expected = ['id' => 1, 'author' => $alias ? ['name' => 'Ada', 'code' => 20] : ['code' => 20, 'name' => 'Ada']];
		self::assertSame($expected, $query->fetchOne(1));
		self::assertSame($expected, DataRuntime::fromDatabase($db)->query($query->getRepresentationSchema())->fetchOne(1));
	}

	public function testQualifiedSchemaFieldsMergeWithTheRelationMapAndKeepExplicitAliases(): void
	{
		[, , $db, $registry] = $this->fixture();
		$schema = new RepresentationSchema($registry->getCollection('posts'), [
			'author.name',
			'author' => ['code' => 'id'],
			'authorName' => 'author.name',
			'details.writer' => 'author.name',
		]);
		self::assertSame(['name', 'code'], array_keys($schema->getRelation('author')->getRelatedSchema()->getNodes()));
		self::assertSame([
			'authorName' => 'Ada',
			'details' => ['writer' => 'Ada'],
			'author' => ['name' => 'Ada', 'code' => 20],
		], DataRuntime::fromDatabase($db)->query($schema)->fetchOne(1));
	}

	public function testConfiguredRelationsOnlyReturnSelectedFields(): void
	{
		[, $session, , $registry] = $this->fixture();
		$query = $session->query($registry->getCollection('posts'));
		$query->author->separate();
		$query->select('id', $query->authorId->as('author.code'));
		$query->author->where($query->author->name->eq('Ada'));
		self::assertSame(['id' => 1, 'author' => ['code' => 20]], $query->fetchOne(1));
		$query->tags->select('name', 'creator.name');
		self::assertSame([['name' => 'PHP', 'creator' => ['name' => 'Creator']]], $query->fetchOne(1)['tags']);
	}

	public function testExplicitAndAliasedChildrenShareOneObjectWhenReopened(): void
	{
		[, $session, $db, $registry] = $this->fixture();
		$query = $session->query($registry->getCollection('posts'));
		$query->select(new ObjectSelection('details', 'id'), $query->authorId->as('details.code'));
		$schema = $query->getRepresentationSchema();
		self::assertSame(['details'], array_keys($schema->getNodes()));
		self::assertSame(['id', 'code'], array_keys($schema->getNodes()['details']->children));
		$expected = ['details' => ['id' => 1, 'code' => 20]];
		self::assertSame($expected, $query->fetchOne(1));
		self::assertSame($expected, DataRuntime::fromDatabase($db)->query($schema)->fetchOne(1));
	}

	public function testHiddenPromotionCannotOverwriteAnAliasGroup(): void
	{
		[, $session, , $registry] = $this->fixture();
		$query = $session->query($registry->getCollection('posts'));
		$query->select('id', $query->id->as('creator.code'));
		$query->tags->hidden();
		$query->tags->creator->select('name');
		$this->expectException(RelationSelectionException::class);
		$query->getRepresentationSchema();
	}

	public function testAliasAloneLoadsOnlyTheRequestedFieldAndHonorsMissingTargets(): void
	{
		[, $session, $db, $registry] = $this->fixture();
		$db->sql('UPDATE posts SET author_id = 999 WHERE id=2');
		$db->sql('UPDATE posts SET author_id = NULL WHERE id=3');
		$query = $session->query($registry->getCollection('posts'));
		$query->select($query->authorId->as('author.code'))->orderBy($query->id->asc());
		self::assertSame([['author' => ['code' => 20]], ['author' => null], ['author' => null]], $query->fetchAll());
		$query->author->where($query->author->name->eq('Nobody'));
		self::assertSame(['author' => null], $query->fetchOne(1));
	}

	public function testForeignKeyAliasRequiresAccessToTheRelatedCollection(): void
	{
		[, , $db, $registry] = $this->fixture();
		$query = DataRuntime::fromDatabase($db)->forUser('reader')->query($registry->getCollection('posts'));
		self::assertSame(['authorId' => 20], $query->select('authorId')->fetchOne(1));
		$query->select($query->authorId->as('author.code'));
		$this->expectException(AccessDeniedException::class);
		$query->fetchOne(1);
	}

	#[TestWith(['author.description'])]
	#[TestWith(['tags.owner'])]
	public function testUnrelatedFieldCannotBeProjectedIntoARelation(string $path): void
	{
		[, $session, , $registry] = $this->fixture();
		$query = $session->query($registry->getCollection('posts'));
		$query->select($query->id->as($path));
		$this->expectException(RelationSelectionException::class);
		$this->expectExceptionMessage($path);
		$query->getRepresentationSchema();
	}

	public function testDottedAliasesAreNestedDuringHydrationSyncAndPublication(): void
	{
		[$query, $session, $db] = $this->fixture(true);
		$tags = $query->tags;
		$tags->select($tags->name->as('label.name'), $tags->position->as('membership.rank'));
		$expected = ['label' => ['name' => 'PHP'], 'membership' => ['rank' => 4]];
		self::assertSame([$expected], $query->fetchOne(2)['tags']);
		$query->to(stdClass::class)->writable($session);
		$second = $query->fetchOne(2)->tags[0];
		[$one, $two] = $query->fetchAll();
		self::assertSame('PHP', $second->label->name);
		self::assertSame(4, $second->membership->rank);
		$second->membership->rank = 8;
		$second->label->name = 'Shared';
		self::assertTrue($session->flush());
		self::assertSame('Shared', $one->tags[0]->label->name);
		self::assertSame(8, $two->tags[0]->membership->rank);
		self::assertSame([1, 8], array_column($db->fetchAll('SELECT sort_position FROM post_tags ORDER BY post_id'), 'sort_position'));
		self::assertSame(['name' => 'Shared'], $db->fetchOne('SELECT name FROM tags'));
	}

	public function testPresentationGroupCannotShadowDeclaredRelationOrAlias(): void
	{
		[, $session, , $registry] = $this->fixture();
		$posts = $registry->getCollection('posts');

		foreach (['schema', 'query', 'alias-first', 'group-first', 'projection-first'] as $case) {
			try {
				match ($case) {
					'schema' => new RepresentationSchema($posts, [new ObjectSelection('author', name: 'authorId')]),
					'query' => $session->query($posts)->select(new ObjectSelection('author', name: 'authorId'))->getRepresentationSchema(),
					'alias-first' => (static function () use ($session, $posts): void {
						$query = $session->query($posts);
						$query->relation('author', 'writer');
						$query->select(new ObjectSelection('writer', 'id'))->getRepresentationSchema();
					})(),
					'group-first', 'projection-first' => (static function () use ($session, $posts, $case): void {
						$query = $session->query($posts);
						$query->select(new ObjectSelection('writer', 'id'));
						if ($case === 'projection-first') {
							$query->getRepresentationSchema();
						}
						$query->relation('author', 'writer');
						$query->getRepresentationSchema();
					})(),
				};
				self::fail("Expected InvalidSchemaException for case '{$case}'.");
			} catch (InvalidSchemaException $error) {
				self::assertStringContainsString('conflicts with relation', $error->getMessage());
			}
		}
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testWildcardRejectsConflictingAliasesAndAllowsIdenticalFieldMatches(bool $withPolicy): void
	{
		[, , $db, $registry] = $this->fixture();
		$posts = $registry->getCollection('posts');
		$defs = new Definitions();
		$p = $defs->collection('posts')->primaryKey('id')->policy(AllowAllPolicy::class);
		$p->field('id', 'int');
		$p->field('authorId', 'int')->column('author_id');
		$a = $defs->collection('authors')->primaryKey('id')->policy(AllowAllPolicy::class);
		$a->field('id', 'int');
		$a->field('name', 'string');
		$p->belongsTo('author', 'authors')->innerKey('authorId')->outerKey('id');
		$allowedRegistry = $defs->build();
		$runtime = $withPolicy ? DataRuntime::fromDatabase($db)->forUser('editor') : DataRuntime::fromDatabase($db);
		$collection = $withPolicy ? $allowedRegistry->getCollection('posts') : $posts;

		$same = $runtime->query($collection);
		$same->author->select($same->author->all());
		$same->select('id', $same->authorId->as('author.id'));
		self::assertSame(['id' => 1, 'author' => ['id' => 20, 'name' => 'Ada']], $same->fetchOne(1));

		$conflict = $runtime->query($collection);
		$conflict->author->select($conflict->author->all());
		$conflict->select('id', $conflict->authorId->as('author.name'));

		try {
			$conflict->fetchOne(1);
			self::fail('Conflicting routed alias must not be shadowed by wildcard.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString("'name'", $error->getMessage());
		}

		$exprConflict = $runtime->query($collection);
		$exprConflict->select($exprConflict->all(), x()->literal(1)->as('authorId'));
		$this->expectException(InvalidSchemaException::class);
		$exprConflict->getRepresentationSchema();
	}

	public function testCopyKeepsAliasesEditableAndAllowsLateRelationAliasingIndependently(): void
	{
		[, $session, , $registry] = $this->fixture();
		$query = $session->query($registry->getCollection('posts'));
		$query->select('id', $query->selection($query->authorId->as('writer.code'))->tag('ui.code'));

		$copy = $query->copy();
		$copy->relation('author', 'writer')->select('name');

		self::assertFalse($query->getRepresentationSchema()->hasRelation('writer'));
		self::assertTrue($copy->getRepresentationSchema()->hasRelation('writer'));
		self::assertSame(['id' => 1, 'writer' => ['code' => 20]], $query->fetchOne(1));
		self::assertSame(['id' => 1, 'writer' => ['name' => 'Ada', 'code' => 20]], $copy->fetchOne(1));
		self::assertCount(1, $query->getSelections()->getByTag('ui.code'));

		$copy->getSelections()->removeByTag('ui.code');
		self::assertSame(['id' => 1, 'writer' => ['name' => 'Ada']], $copy->fetchOne(1));
		self::assertSame(['id' => 1, 'writer' => ['code' => 20]], $query->fetchOne(1));
	}

	public function testAuthorizedFetchWithCountsIsolatesJoinedLoaderAndRoutedAliases(): void
	{
		$pdo = new class ('sqlite::memory:') extends PDO {
			/** @var list<string> */
			public array $statements = [];

			public function prepare(string $query, array $options = []): PDOStatement|false
			{
				$this->statements[] = $query;

				return parent::prepare($query, $options);
			}
		};
		$db = Database::fromPdo($pdo);
		$this->fixture(db: $db);
		$defs = new Definitions();
		$posts = $defs->collection('posts')->primaryKey('id')->policy(AllowAllPolicy::class);
		$posts->field('id', 'int');
		$posts->field('authorId', 'int')->column('author_id');
		$authors = $defs->collection('authors')->primaryKey('id')->policy(AllowAllPolicy::class);
		$authors->field('id', 'int');
		$authors->field('name', 'string');
		$posts->belongsTo('author', 'authors')->innerKey('authorId')->outerKey('id');
		$registry = $defs->build();

		$query = DataRuntime::fromDatabase($db)->forUser('editor')->query($registry->getCollection('posts'));
		$query->select('id', $query->authorId->as('author.code'))->orderBy($query->id->asc())->limit(1);
		$query->author->join()->select('name');

		$pdo->statements = [];
		$result = $query->fetchWithCounts();
		self::assertSame(3, $result['counts']['total']);
		self::assertSame([
			['id' => 1, 'author' => ['name' => 'Ada', 'code' => 20]],
		], $result['rows']);
		self::assertCount(2, $pdo->statements);
		self::assertStringContainsString('JOIN', $pdo->statements[0]);
		self::assertStringNotContainsString('JOIN', $pdo->statements[1]);
		self::assertSame([], $query->getJoins());
		self::assertSame(3, $query->count());
	}

	public function testRoutedForeignKeyAuthorizesAgainstTargetKeyWhenSourceForeignKeyIsDenied(): void
	{
		[, , $db] = $this->fixture();
		$defs = new Definitions();
		$posts = $defs->collection('posts')->primaryKey('id')->policy(PostIdOnlyPolicy::class);
		$posts->field('id', 'int');
		$posts->field('authorId', 'int')->column('author_id');
		$authors = $defs->collection('authors')->primaryKey('id')->policy(AuthorIdOnlyPolicy::class);
		$authors->field('id', 'int');
		$authors->field('name', 'string');
		$posts->belongsTo('author', 'authors')->innerKey('authorId')->outerKey('id');
		$registry = $defs->build();

		$runtime = DataRuntime::fromDatabase($db)->forUser('reader');
		$routed = $runtime->query($registry->getCollection('posts'));
		$routed->select('id', $routed->authorId->as('author.code'));
		self::assertSame(['id' => 1, 'author' => ['code' => 20]], $routed->fetchOne(1));
		self::assertSame(3, $routed->count());

		$direct = $runtime->query($registry->getCollection('posts'));
		$direct->select('id', 'authorId');
		$this->expectException(AccessDeniedException::class);
		$direct->fetchOne(1);
	}

	public function testDerivedQueryNestsDottedOutputAliases(): void
	{
		[, , $db, $registry] = $this->fixture();
		$runtime = DataRuntime::fromDatabase($db);
		$posts = $registry->getCollection('posts');

		$inner = $runtime->query($posts);
		$inner->select($inner->id, $inner->authorId->as('author.code'))->orderBy($inner->id->asc());
		$outer = $runtime->query($inner->as('sub'));

		self::assertSame(['id' => 1, 'author' => ['code' => 20]], $outer->fetchOne());
	}

	public function testUnexposedFieldIsUnavailable(): void
	{
		[$query] = $this->fixture();
		$this->expectException(RelationSelectionException::class);
		$query->tags->select('postId');
	}

	#[TestWith(['postId'])]
	#[TestWith(['tagId'])]
	#[TestWith(['sort_position'])]
	public function testKeysCannotBeEditedAndPhysicalNamesCannotBeExposed(string $field): void
	{
		$this->expectException(RelationException::class);
		$this->fixture(true, $field);
	}

	public function testThreeStepCustomRelationPreservesExposedFieldOwnerAndPermissions(): void
	{
		$defs = new Definitions();
		$orders = $defs->collection('orders')->primaryKey('id')->policy(AllowAllPolicy::class);
		$orders->field('id', 'int');
		$shipments = $defs->collection('shipments')->primaryKey('id')->policy(AllowAllPolicy::class);
		$shipments->field('id', 'int');
		$shipments->field('orderId', 'int')->column('order_id');
		$products = $defs->collection('products')->primaryKey('id')->policy(AllowAllPolicy::class);
		$products->field('id', 'int');
		$products->field('name', 'string');
		$items = $defs->collection('shipment_items')->primaryKey('shipmentId', 'productId')->policy(ShipmentKeysPolicy::class);
		$items->field('shipmentId', 'int')->column('shipment_id');
		$items->field('productId', 'int')->column('product_id');
		$items->field('note', 'string')->column('item_note');
		$items->belongsTo('product', 'products')->innerKey('productId')->outerKey('id');
		$shipments->manyToMany('items', 'products')->innerKey('id')->outerKey('id')
			->through('shipment_items')->innerKey('shipmentId')->outerKey('productId')
			->expose('note');
		$orders->relation('deliveredProducts', DeliveredProductsRelation::class)
			->collection('products')->innerKey('id')->outerKey('orderId');

		$registry = $defs->build();
		$ordersCol = $registry->getCollection('orders');
		$shipmentsCol = $registry->getCollection('shipments');
		$itemsCol = $registry->getCollection('shipment_items');
		$delivered = $ordersCol->getRelation('deliveredProducts');
		$step1 = $shipmentsCol->getRelation('items');

		$resolved = $delivered->resolveMember('note');
		self::assertSame($itemsCol->getField('note'), $resolved->member);
		self::assertSame([$step1], $resolved->via);
		self::assertSame($step1, $resolved->exposedBy);

		$schema = new RepresentationSchema($ordersCol, ['id', 'deliveredProducts' => ['name', 'note']]);
		$itemSchema = $schema->getRelation('deliveredProducts')->getRelatedSchema();
		$noteField = $itemSchema->getField('note');
		self::assertSame($itemsCol, $noteField->getCollection());
		self::assertSame(['items'], $noteField->getSourcePath());
		self::assertSame([$step1], $noteField->getSourceLinks());
		self::assertNull($noteField->getSelectionPath());

		$db = Database::sqliteMemory();
		$db->sql('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
		$db->sql('INSERT INTO orders VALUES (1)');
		$query = DataRuntime::fromDatabase($db)->forUser('reader')->query($ordersCol);
		$query->select('id');
		$query->deliveredProducts->select('name', 'note');

		$this->expectException(AccessDeniedException::class);
		$query->fetchOne(1);
	}

	private function fixture(bool $writable = false, string $field = 'position', bool $repeated = false, ?Database $db = null): array
	{
		$defs = new Definitions();
		$posts = $defs->collection('posts')->primaryKey('id')->policy(AllowAllPolicy::class);
		$posts->field('id', 'int');
		$posts->field('authorId', 'int')->column('author_id');
		$authors = $defs->collection('authors')->primaryKey('id');
		$authors->field('id', 'int');
		$authors->field('name', 'string');
		$posts->belongsTo('author', 'authors')->innerKey('authorId')->outerKey('id');
		$tags = $defs->collection('tags')->primaryKey('id')->policy(AllowAllPolicy::class);
		$tags->field('id', 'int');
		$tags->field('name', 'string');
		$tags->field('creatorId', 'int')->column('creator_id');
		$tags->belongsTo('creator', 'authors')->innerKey('creatorId')->outerKey('id');
		$pivot = $defs->collection('post_tags')->primaryKey(...($repeated ? ['postId', 'tagId', 'slot'] : ['postId', 'tagId']));
		if ($repeated) {
			$pivot->field('slot', 'int');
		}
		$pivot->field('postId', 'int')->column('post_id');
		$pivot->field('tagId', 'int')->column('tag_id');
		$pivot->field('position', 'int')->column('sort_position');
		$pivot->belongsTo('tag', 'tags')->innerKey('tagId')->outerKey('id');
		$through = $posts->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('post_tags')->innerKey('postId')->outerKey('tagId');
		if ($writable) {
			$through->expose($field, writable: true);
		} else {
			$through->expose($field);
		}
		$registry = Registry::fromArray($defs->build()->toArray());
		$db ??= Database::sqliteMemory();
		$db->sql('CREATE TABLE posts (id INTEGER PRIMARY KEY, author_id INTEGER)');
		$db->sql('CREATE TABLE authors (id INTEGER PRIMARY KEY, name TEXT)');
		$db->sql('CREATE TABLE tags (id INTEGER PRIMARY KEY, name TEXT, creator_id INTEGER)');
		$db->sql($repeated
			? 'CREATE TABLE post_tags (post_id INTEGER, tag_id INTEGER, sort_position INTEGER, slot INTEGER DEFAULT 1, PRIMARY KEY(post_id, tag_id, slot))'
			: 'CREATE TABLE post_tags (post_id INTEGER, tag_id INTEGER, sort_position INTEGER, PRIMARY KEY(post_id, tag_id))');
		$db->sql('INSERT INTO posts VALUES (1, 20), (2, 21), (3, 20)');
		$db->sql("INSERT INTO authors VALUES (20, 'Ada'), (21, 'Ana'), (100, 'Creator')");
		$db->sql("INSERT INTO tags VALUES (10, 'PHP', 100)");
		$db->sql('INSERT INTO post_tags (post_id, tag_id, sort_position) VALUES (1, 10, 1), (2, 10, 4)');
		$session = new Session($db, $registry);
		$query = $session->query($registry->getCollection('posts'));
		$query->select($query->id, $query->author->name->as('authorName'))->orderBy($query->id->asc());

		return [$query, $session, $db, $registry];
	}
}

final readonly class FailingLabel extends Computed
{
	public function name(): string
	{
		return 'label';
	}

	public function inputs(): array
	{
		return ['name'];
	}

	public function get(array $values): never
	{
		throw new RuntimeException('Invalid creator');
	}
}

final class FeaturedTag extends M2MRelation
{
	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::SINGLE;
	}
}

final class DeliveredProductsRelation extends AbstractRelation implements RelationResultSourceInterface, RelationSchemaResolverInterface
{
	use ResolvesRelationSchema;

	public function getCardinality(): RelationCardinality
	{
		return RelationCardinality::MANY;
	}

	public function getResultRelation(): RelationInterface
	{
		return $this->collectionLookup()->getCollection('shipments')->getRelation('items');
	}

	public function hasResultFilter(): bool
	{
		return false;
	}

	public function validate(DefinitionBuildContext $context): void
	{
		$this->requireCollectionParent(static::class);
	}

	protected function createSchema(array $sourceValues): RelationSchema
	{
		return new RelationSchema(
			$this->requireCollectionParent(static::class),
			$this->collectionLookup()->getCollection('shipments'),
			$this->getKeyPairing(),
			RelationCardinality::MANY,
			ReferenceSide::TARGET,
		);
	}
}

final class PostIdOnlyPolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return true;
	}

	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function readableFields(OperationContext $context): array
	{
		return ['id', 'author'];
	}
}

final class AuthorIdOnlyPolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return true;
	}

	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function readableFields(OperationContext $context): array
	{
		return ['id'];
	}
}

final class ShipmentKeysPolicy extends AbstractPolicy
{
	public function list(OperationContext $context): bool
	{
		return true;
	}

	public function readableFields(OperationContext $context): array
	{
		return ['shipmentId', 'productId'];
	}
}
