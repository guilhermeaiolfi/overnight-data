<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\State;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use function ON\Data\Query\x;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\ExpressionNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationFieldRole;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\SelectionContext;
use ON\Data\Schema\SelectionInterface;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;

final class RepresentationSchemaTest extends TestCase
{
	use OrmFixture;

	public function testRequiresRootCollection(): void
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);

		self::assertSame($users, $schema->getCollection());
		self::assertSame('users', $schema->getCollectionName());
	}

	public function testInsertedNodesKeepTheirPathsAndTypes(): void
	{
		$schema = new RepresentationSchema($this->users());
		$fieldSchema = $this->fieldSchema('name');
		$email = $this->fieldSchema('email');
		$relation = $this->relationSchema('posts');
		$schema->insert($fieldSchema);
		$schema->insert($relation);
		$schema->insert($email);

		self::assertSame(['name', 'posts', 'email'], array_keys($schema->getNodes()));
		self::assertTrue($schema->hasPath('name'));
		self::assertTrue($schema->hasPath('posts'));
		self::assertFalse($schema->hasPath('missing'));
		self::assertTrue($schema->hasField('name'));
		self::assertSame($fieldSchema, $schema->getField('name'));
		self::assertSame([$fieldSchema, $email], $schema->getFields());
		self::assertTrue($schema->hasRelation('posts'));
		self::assertSame($relation, $schema->getRelation('posts'));
		self::assertSame([$relation], $schema->getRelations());
		self::assertSame('posts', $relation->getRelatedSchema()->getCollectionName());
	}

	public function testExpressionPathCannotBeReusedByARelation(): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->insert($this->fieldSchema('name'));
		$schema->insert(new ExpressionNode(
			'lineTotal',
			x()->literal(1),
		));

		self::assertTrue($schema->hasExpression('lineTotal'));
		self::assertTrue($schema->hasPath('lineTotal'));
		self::assertSame(['name', 'lineTotal'], array_keys($schema->getNodes()));
		self::assertFalse($schema->getExpression('lineTotal')->isWritable());

		$this->expectException(InvalidSchemaException::class);
		$schema->insert($this->relationSchema('lineTotal'));
	}

	public function testSourcesAreMemoizedUntilFieldsChange(): void
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('name', $users, 'name'));
		$first = $schema->getSources();
		$second = $schema->getSources();
		self::assertSame($first, $second);

		$schema->insert(new FieldNode('email', $users, 'email'));
		$third = $schema->getSources();
		self::assertNotSame($first, $third);
		self::assertCount(1, $third);
		self::assertTrue($third[0]->hasField('email'));
	}

	public function testDuplicateFieldPathThrows(): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->insert($this->fieldSchema('name'));

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('name');
		$schema->insert($this->fieldSchema('name'));
	}

	public function testDuplicateRelationPathThrows(): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->insert($this->relationSchema('posts'));

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('posts');
		$schema->insert($this->relationSchema('posts'));
	}

	public function testDuplicatePathAcrossFieldAndRelationThrows(): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->insert($this->fieldSchema('posts'));

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('posts');
		$schema->insert($this->relationSchema('posts'));
	}

	public function testWritableFilterWorks(): void
	{
		$schema = new RepresentationSchema($this->users());
		$writable = $this->fieldSchema('name');
		$schema->insert($writable);
		$schema->insert($this->fieldSchema('upperName', false));

		self::assertSame([$writable], $schema->getFields(writable: true));
	}

	public function testRelationSchemasAreNotReturnedByFieldFilters(): void
	{
		$schema = new RepresentationSchema($this->users());
		$writable = $this->fieldSchema('name');
		$readOnly = $this->fieldSchema('upperName', false);
		$schema->insert($writable);
		$schema->insert($readOnly);
		$schema->insert($this->relationSchema('posts'));

		self::assertSame([$writable], $schema->getFields(writable: true));
	}

	public function testFieldInsertionOrderIsPreserved(): void
	{
		$schema = new RepresentationSchema($this->users());
		$name = $this->fieldSchema('name');
		$email = $this->fieldSchema('email');

		$schema->insert($name);
		$schema->insert($email);

		self::assertSame([$name, $email], $schema->getFields());
	}

	public function testFieldRoleFiltersSplitPublicAndImplicitWithoutHandFiltering(): void
	{
		$schema = new RepresentationSchema($this->users());
		$name = $this->fieldSchema('name');
		$id = $this->fieldSchema('id', role: RepresentationFieldRole::Implicit);
		$email = $this->fieldSchema('email');
		$schema->insert($name);
		$schema->insert($id);
		$schema->insert($email);
		$schema->insert($this->relationSchema('posts'));
		$schema->insert(new ExpressionNode(
			'lineTotal',
			x()->literal(1),
		));

		self::assertSame([$name, $id, $email], $schema->getFields());
		self::assertSame([$name, $email], $schema->getFields(RepresentationFieldRole::Public));
		self::assertSame([$id], $schema->getFields(RepresentationFieldRole::Implicit));
		self::assertSame([$name, $email], $schema->getFields(RepresentationFieldRole::Public));
		self::assertSame(['name', 'email'], array_map(static fn (FieldNode $field): string => $field->getPath(), $schema->getFields(RepresentationFieldRole::Public)));
		self::assertSame(['id'], array_map(static fn (FieldNode $field): string => $field->getPath(), $schema->getFields(RepresentationFieldRole::Implicit)));
		self::assertSame(['name', 'email', 'posts', 'lineTotal'], array_keys($schema->getNodes()));
		self::assertSame(['name', 'id', 'email', 'posts', 'lineTotal'], array_keys($schema->getBindings()));
	}

	public function testFlatHeterogeneousFieldsCanTargetCollectionsOtherThanRoot(): void
	{
		$users = $this->users();
		$companies = $this->posts();
		$schema = new RepresentationSchema($users);
		$root = new FieldNode('name', $users, 'name');
		$foreign = new FieldNode('companyName', $companies, 'title', sourcePath: ['company']);
		$schema->insert($root);
		$schema->insert($foreign);

		self::assertSame('users', $schema->getCollectionName());
		self::assertSame($root, $schema->getSource([])?->getBinding('name'));
		self::assertSame($foreign, $schema->getSource(['company'])?->getBinding('title'));
	}

	public function testFindsStructuralFieldForSourcePathAndField(): void
	{
		$users = $this->users();
		$field = new FieldNode('displayName', $users, 'name');
		$schema = new RepresentationSchema($users);
		$schema->insert($field);

		self::assertSame($field, $schema->getSource([])?->getBinding('name'));
		self::assertTrue($schema->getSource([])?->hasField('name') ?? false);
		self::assertFalse($schema->getSource([])?->hasField('email') ?? false);
	}

	public function testSameTerminalCollectionFieldsStayDistinctBySourcePath(): void
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$rootName = new FieldNode('name', $users, 'name');
		$managerName = new FieldNode('managerName', $users, 'name', sourcePath: ['manager']);
		$schema->insert($rootName);
		$schema->insert($managerName);

		self::assertSame($rootName, $schema->getSource([])?->getBinding('name'));
		self::assertSame($managerName, $schema->getSource(['manager'])?->getBinding('name'));
		self::assertNotSame(
			$schema->getSource([])?->getBinding('name'),
			$schema->getSource(['manager'])?->getBinding('name'),
		);
	}

	public function testFieldSchemaSourcePathKeyUsesSharedEncoder(): void
	{
		self::assertSame('', FieldNode::sourcePathKey([]));
		self::assertSame('manager.profile', FieldNode::sourcePathKey(['manager', 'profile']));
	}

	public function testCopyScalarSelectionsReusesGroupsWithoutSharingMutations(): void
	{
		$users = $this->users();
		$original = new RepresentationSchema($users);
		$original->insert(new FieldNode('details.name', $users, 'name'), ['details', 'name']);
		$original->seal();

		$copy = $original->copyScalarSelections();
		self::assertSame($original->getNodes()['details'], $copy->getNodes()['details']);

		$copy->insert(new FieldNode('details.email', $users, 'email'), ['details', 'email']);
		self::assertSame(['name'], array_keys($original->getNodes()['details']->children));
		self::assertSame(['name', 'email'], array_keys($copy->getNodes()['details']->children));
		self::assertFalse($original->hasField('details.email'));
		self::assertTrue($copy->hasField('details.email'));
	}

	public function testRejectedGroupEditLeavesTheSchemaReadable(): void
	{
		$schema = new RepresentationSchema($this->users());
		$group = new ObjectSelection('details', 'name');
		$schema->addSelection($group);
		$field = $schema->getField('details.name');

		try {
			$schema->addSelection($group);
			self::fail('A duplicate child must be rejected.');
		} catch (InvalidSchemaException) {
			self::assertSame(['name' => $field], $schema->getNodes()['details']->children);
		}
	}

	#[TestWith([['details', 'name']])]
	#[TestWith([['details', 'name', 'display']])]
	public function testFlatLiteralDottedKeyConflictsWithGroupedPathInEitherOrder(array $segments): void
	{
		$users = $this->users();
		$grouped = new FieldNode(implode('.', $segments), $users, 'email');

		$flatFirst = new RepresentationSchema($users);
		$flatFirst->insert(new FieldNode('details.name', $users, 'name'));

		try {
			$flatFirst->insert($grouped, $segments);
			self::fail('A group or leaf must not shadow an existing flat literal dotted path.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString('details.name', $error->getMessage());
			self::assertSame(['details.name'], array_keys($flatFirst->getNodes()));
		}

		$groupFirst = new RepresentationSchema($users);
		$groupFirst->insert($grouped, $segments);
		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('details.name');
		$groupFirst->insert(new FieldNode('details.name', $users, 'name'));
	}

	public function testRejectsConflictingSourceCollectionsAtSamePath(): void
	{
		$users = $this->users();
		$posts = $this->posts();
		$schema = new RepresentationSchema($users);
		$schema->insert(new FieldNode('first', $users, 'name', sourcePath: ['ref']));
		$schema->insert(new FieldNode('second', $posts, 'title', sourcePath: ['ref']));

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage("Conflicting source collections at path 'ref'.");

		$schema->getSources();
	}

	public function testRejectsConflictingStructuralLinksAtSamePath(): void
	{
		$definitions = new Definitions();
		$users = $definitions->collection('users')->primaryKey('id');
		$users->field('id', 'int');
		$users->field('name', 'string');
		$users->field('firstId', 'int');
		$users->field('secondId', 'int');
		$users->belongsTo('first', 'users')->innerKey('firstId')->outerKey('id');
		$users->belongsTo('second', 'users')->innerKey('secondId')->outerKey('id');
		$built = $definitions->build()->getCollection('users');

		$schema = new RepresentationSchema($built);
		$schema->insert(new FieldNode('a', $built, 'name', sourcePath: ['alias'], sourceLinks: [$built->getRelation('first')]));
		$schema->insert(new FieldNode('b', $built, 'id', sourcePath: ['alias'], sourceLinks: [$built->getRelation('second')]));

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage("Conflicting structural links at path 'alias'.");

		$schema->getSources();
	}

	#[TestWith([false])]
	#[TestWith([true])]
	public function testAtomicAddSelectionLeavesSchemaUnchangedOnFailure(bool $inspectBetween): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->addSelection(new ObjectSelection('card', 'name'));
		if ($inspectBetween) {
			self::assertSame(['card', 'card.name'], array_keys($schema->getBindings()));
		}

		try {
			$schema->addSelection(new ObjectSelection('card', 'id', 'name'));
			self::fail('Expected duplicate card.name to be rejected.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString('card.name', $error->getMessage());
		}

		self::assertSame(['card', 'card.name'], array_keys($schema->getBindings()));
		self::assertFalse($schema->hasPath('card.id'));
		self::assertTrue($schema->hasField('card.name'));
	}

	public function testAtomicInsertObjectNodeCustomSelectionAndWithAdditionalFields(): void
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$schema->addSelection(new ObjectSelection('card', 'name'));

		try {
			$schema->insert(new ObjectNode('card', [
				'id' => new FieldNode('card.id', $users, 'id'),
				'name' => new FieldNode('card.name', $users, 'name'),
			]));
			self::fail('Expected ObjectNode collision to be rejected atomically.');
		} catch (InvalidSchemaException) {
			self::assertSame(['card', 'card.name'], array_keys($schema->getBindings()));
			self::assertFalse($schema->hasPath('card.id'));
		}

		try {
			$schema->addSelection(new class () implements SelectionInterface {
				public function compile(SelectionContext $context): array
				{
					return [
						$context->field('email', 'extra'),
						$context->object('card', ['id', 'name']),
					];
				}
			});
			self::fail('Expected multi-output selection collision to be rejected atomically.');
		} catch (InvalidSchemaException) {
			self::assertSame(['card', 'card.name'], array_keys($schema->getBindings()));
			self::assertFalse($schema->hasPath('extra'));
			self::assertFalse($schema->hasPath('card.id'));
		}

		$schema->seal();

		try {
			$schema->withAdditionalFields(
				new FieldNode('extra', $users, 'email'),
				new FieldNode('card', $users, 'name'),
			);
			self::fail('Expected withAdditionalFields() collision against ObjectNode.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString("Conflicting dotted-key path 'card'", $error->getMessage());
			self::assertSame(['card', 'card.name'], array_keys($schema->getBindings()));
		}

		$extended = $schema->withAdditionalFields(new FieldNode('extra', $users, 'email'));
		self::assertSame(['card', 'card.name'], array_keys($schema->getBindings()));
		self::assertSame(['card', 'card.name', 'extra'], array_keys($extended->getBindings()));
	}

	public function testSealAndFinishProjectionRecursivelyFreezeNestedSchemas(): void
	{
		$sealed = new RepresentationSchema($this->users());
		$sealedChild = new RepresentationSchema($this->posts());
		$sealedChild->insert(new FieldNode('title', $this->posts(), 'title'));
		$sealed->insert(new RelationNode('posts', $this->users(), 'posts', $sealedChild));
		$sealed->seal();

		try {
			$sealedChild->insert(new FieldNode('id', $this->posts(), 'id'));
			self::fail('Expected sealed nested schema to be immutable.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString('immutable', $error->getMessage());
		}

		$resolved = new RepresentationSchema($this->users());
		$resolvedChild = new RepresentationSchema($this->posts());
		$resolvedChild->insert(new FieldNode('title', $this->posts(), 'title'));
		$resolved->insert(new RelationNode('posts', $this->users(), 'posts', $resolvedChild));
		$resolved->finishProjection();

		try {
			$resolvedChild->insert(new FieldNode('id', $this->posts(), 'id'));
			self::fail('Expected nested schema frozen by finishProjection() to be immutable.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString('immutable', $error->getMessage());
		}
	}

	public function testWideDottedLabelsAndDeepGroupsPreserveOrderAndReads(): void
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$expectedKeys = [];

		for ($i = 0; $i < 210; ++$i) {
			$path = "col_{$i}.field_{$i}";
			$schema->insert(new FieldNode($path, $users, 'name'));
			$expectedKeys[] = $path;
		}

		$segments = [];
		for ($depth = 0; $depth < 12; ++$depth) {
			$segments[] = "g{$depth}";
			$expectedKeys[] = implode('.', $segments);
		}
		$segments[] = 'leaf';
		$leafPath = implode('.', $segments);
		$expectedKeys[] = $leafPath;
		$schema->insert(new FieldNode($leafPath, $users, 'email'), $segments);

		self::assertTrue($schema->hasPath('col_0.field_0'));
		self::assertTrue($schema->hasPath('col_209.field_209'));
		self::assertTrue($schema->hasPath($leafPath));
		self::assertFalse($schema->hasPath('col_0'));

		$firstBindings = array_keys($schema->getBindings());
		self::assertSame($expectedKeys, $firstBindings);
		self::assertSame($firstBindings, array_keys($schema->getBindings()));
		self::assertSame($segments, $schema->getGroupedValuePaths()[$leafPath]);
		self::assertArrayNotHasKey('col_0.field_0', $schema->getGroupedPaths());
	}

	private function fieldSchema(
		string $path,
		bool $writable = true,
		RepresentationFieldRole $role = RepresentationFieldRole::Public,
	): FieldNode {
		return new FieldNode($path, $this->users(), $path, $writable, role: $role);
	}

	private function relationSchema(string $path): RelationNode
	{
		return new RelationNode(
			$path,
			$this->users(),
			$path,
			new RepresentationSchema($this->relatedCollection($path)),
		);
	}

	private function relatedCollection(string $relationName): CollectionInterface
	{
		return match ($relationName) {
			'profile' => $this->profiles(),
			default => $this->posts(),
		};
	}
}
