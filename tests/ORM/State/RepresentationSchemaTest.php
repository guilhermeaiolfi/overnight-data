<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\State;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use function ON\Data\Query\x;
use ON\Data\Schema\Computed;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\ExpressionNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectNode;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RelationNode;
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
		self::assertSame(['name' => $fieldSchema, 'email' => $email], $schema->getFields());
		self::assertTrue($schema->hasRelation('posts'));
		self::assertSame($relation, $schema->getRelation('posts'));
		self::assertSame([$relation], $schema->getRelations());
		self::assertSame('posts', $relation->getRelatedSchema()->getCollectionName());
	}

	public function testExpressionPathCannotBeReusedByARelation(): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->insert($this->fieldSchema('name'));
		$expression = new ExpressionNode(
			'lineTotal',
			x()->literal(1),
		);
		$schema->insert($expression);

		self::assertSame($expression, $schema->get('lineTotal'));
		self::assertTrue($schema->hasPath('lineTotal'));
		self::assertSame(['name', 'lineTotal'], array_keys($schema->getNodes()));
		self::assertFalse($expression->isWritable());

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

		self::assertSame(['name' => $writable], $schema->getFields(writable: true));
	}

	public function testRelationSchemasAreNotReturnedByFieldFilters(): void
	{
		$schema = new RepresentationSchema($this->users());
		$writable = $this->fieldSchema('name');
		$readOnly = $this->fieldSchema('upperName', false);
		$schema->insert($writable);
		$schema->insert($readOnly);
		$schema->insert($this->relationSchema('posts'));

		self::assertSame(['name' => $writable], $schema->getFields(writable: true));
	}

	public function testFieldInsertionOrderIsPreserved(): void
	{
		$schema = new RepresentationSchema($this->users());
		$name = $this->fieldSchema('name');
		$email = $this->fieldSchema('email');

		$schema->insert($name);
		$schema->insert($email);

		self::assertSame(['name' => $name, 'email' => $email], $schema->getFields());
	}

	public function testFieldRoleFiltersSplitPublicAndImplicitWithoutHandFiltering(): void
	{
		$schema = new RepresentationSchema($this->users());
		$name = $this->fieldSchema('name');
		$id = $this->fieldSchema('id', public: false);
		$email = $this->fieldSchema('email');
		$schema->insert($name);
		$schema->insert($id);
		$schema->insert($email);
		$schema->insert($this->relationSchema('posts'));
		$schema->insert(new ExpressionNode(
			'lineTotal',
			x()->literal(1),
		));

		self::assertSame(['name' => $name, 'id' => $id, 'email' => $email], $schema->getFields());
		self::assertSame(['name' => $name, 'email' => $email], $schema->getFields(public: true));
		self::assertSame(['id' => $id], $schema->getFields(public: false));
		self::assertSame(['name', 'email'], array_keys($schema->getFields(public: true)));
		self::assertSame(['id'], array_keys($schema->getFields(public: false)));
		self::assertSame(['name', 'email', 'posts', 'lineTotal'], array_keys($schema->getNodes()));
		self::assertSame(['name', 'id', 'email', 'posts', 'lineTotal'], array_keys($schema->getNodes(includeImplicit: true)));
		self::assertSame(['name', 'email', 'posts', 'lineTotal'], array_keys($schema->getNodes(flatten: true)));
		self::assertSame(['name', 'id', 'email', 'posts', 'lineTotal'], array_keys($schema->getNodes(flatten: true, includeImplicit: true)));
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
		$original->lock();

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
			self::assertSame(['card', 'card.name'], array_keys($schema->getNodes(flatten: true, includeImplicit: true)));
			self::assertSame(['card.name' => $schema->getField('card.name')], $schema->getFields(public: true));
			self::assertSame(['card.name' => ['card', 'name']], $schema->getGroupedPaths());
		}

		try {
			$schema->addSelection(new ObjectSelection('card', 'id', 'name'));
			self::fail('Expected duplicate card.name to be rejected.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString('card.name', $error->getMessage());
		}

		self::assertSame(['card', 'card.name'], array_keys($schema->getNodes(flatten: true, includeImplicit: true)));
		self::assertSame(['card.name' => ['card', 'name']], $schema->getGroupedPaths());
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
			self::assertSame(['card', 'card.name'], array_keys($schema->getNodes(flatten: true, includeImplicit: true)));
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
			self::assertSame(['card', 'card.name'], array_keys($schema->getNodes(flatten: true, includeImplicit: true)));
			self::assertFalse($schema->hasPath('extra'));
			self::assertFalse($schema->hasPath('card.id'));
		}

		$schema->lock();

		try {
			$schema->withAdditionalFields(
				new FieldNode('extra', $users, 'email'),
				new FieldNode('card', $users, 'name'),
			);
			self::fail('Expected withAdditionalFields() collision against ObjectNode.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString("Conflicting dotted-key path 'card'", $error->getMessage());
			self::assertSame(['card', 'card.name'], array_keys($schema->getNodes(flatten: true, includeImplicit: true)));
		}

		$extended = $schema->withAdditionalFields(new FieldNode('extra', $users, 'email'));
		self::assertSame(['card', 'card.name'], array_keys($schema->getNodes(flatten: true, includeImplicit: true)));
		self::assertSame(['card', 'card.name', 'extra'], array_keys($extended->getNodes(flatten: true, includeImplicit: true)));
	}

	public function testLockAndFinishProjectionRecursivelyFreezeNestedSchemas(): void
	{
		$locked = new RepresentationSchema($this->users());
		$lockedChild = new RepresentationSchema($this->posts());
		$lockedChild->insert(new FieldNode('title', $this->posts(), 'title'));
		$locked->insert(new RelationNode('posts', $this->users(), 'posts', $lockedChild));
		$locked->lock();

		try {
			$lockedChild->insert(new FieldNode('id', $this->posts(), 'id'));
			self::fail('Expected locked nested schema to be immutable.');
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

		$firstBindings = array_keys($schema->getNodes(flatten: true, includeImplicit: true));
		self::assertSame($expectedKeys, $firstBindings);
		self::assertSame($firstBindings, array_keys($schema->getNodes(flatten: true, includeImplicit: true)));
		self::assertSame([$leafPath => $segments], $schema->getGroupedPaths());
		self::assertArrayNotHasKey('g0', $schema->getGroupedPaths());
		self::assertArrayNotHasKey('g0.g1', $schema->getGroupedPaths());
		self::assertArrayNotHasKey('col_0.field_0', $schema->getGroupedPaths());
	}

	public function testGetReturnsNodeOrThrowsWhenMissing(): void
	{
		$schema = new RepresentationSchema($this->users());
		$name = $this->fieldSchema('name');
		$schema->insert($name);

		self::assertSame($name, $schema->get('name'));

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage("Representation schema does not contain path 'missing'.");
		$schema->get('missing');
	}

	public function testGetGroupedPathsIncludesOnlyLeafValueNodes(): void
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$computed = new readonly class () extends Computed {
			public function name(): string
			{
				return 'tag';
			}

			public function inputs(): array
			{
				return ['name'];
			}

			public function get(array $values): mixed
			{
				return $values['name'];
			}
		};

		$schema->insert(new FieldNode('flat.label', $users, 'name'));
		$schema->insert(new FieldNode('card.nested.name', $users, 'name'), ['card', 'nested', 'name']);
		$schema->insert(new ExpressionNode('card.expr', x()->literal(1)), ['card', 'expr']);
		$schema->addSelection(new ObjectSelection('card', $computed));

		self::assertSame([
			'card.nested.name' => ['card', 'nested', 'name'],
			'card.expr' => ['card', 'expr'],
			'card.tag' => ['card', 'tag'],
		], $schema->getGroupedPaths());
	}

	public function testGetNodesCoversAllFourFlattenAndImplicitCombinations(): void
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$schema->insert($this->fieldSchema('id', public: false));
		$schema->insert(new FieldNode('card.name', $users, 'name'), ['card', 'name']);
		$schema->insert(new FieldNode('card.secret', $users, 'email', public: false), ['card', 'secret']);

		self::assertSame(['card'], array_keys($schema->getNodes()));
		self::assertSame(['id', 'card'], array_keys($schema->getNodes(includeImplicit: true)));
		self::assertSame(['card', 'card.name'], array_keys($schema->getNodes(flatten: true)));
		self::assertSame(['id', 'card', 'card.name', 'card.secret'], array_keys($schema->getNodes(flatten: true, includeImplicit: true)));
	}

	public function testForDefaultsAndFieldNodeBindAndDefaults(): void
	{
		$users = $this->users();
		$defaults = FieldNode::defaults($users);
		self::assertNotEmpty($defaults);
		self::assertSame(
			array_map(static fn ($f): string => $f->getName(), iterator_to_array($users->getFields(), false)),
			array_map(static fn (FieldNode $f): string => $f->getPath(), $defaults),
		);

		$bound = FieldNode::bind($users, null, 'name', 'displayName');
		self::assertSame('displayName', $bound->getPath());
		self::assertSame('name', $bound->getFieldName());
		self::assertTrue($bound->isPublic());
		self::assertSame('', $bound->getSourcePathKey());

		$schema = RepresentationSchema::forDefaults($users);
		self::assertSame($defaults[0]->getPath(), array_key_first($schema->getFields(public: true)));
		self::assertTrue($schema->hasField('name'));
	}

	public function testObjectNodeCopiesChildrenByValueValidatesAndOwnsTreeOps(): void
	{
		$users = $this->users();
		$originalLeaf = new FieldNode('card.name', $users, 'name');
		$emailLeaf = new FieldNode('card.name', $users, 'email');

		foreach (['finishProjection', 'lock'] as $freezeMethod) {
			$leafRef = $originalLeaf;
			$children = ['name' => &$leafRef];
			$object = new ObjectNode('card', $children);
			$schema = new RepresentationSchema($users);
			$schema->insert($object);
			$schema->{$freezeMethod}();

			// Warm caches before attempting caller mutation through the captured reference.
			self::assertSame($originalLeaf, $schema->getField('card.name'));
			$leafRef = $emailLeaf;

			self::assertSame($originalLeaf, $schema->getNodes()['card']->children['name']);
			self::assertSame($originalLeaf, $schema->getField('card.name'));
			self::assertSame('name', $schema->getField('card.name')->getFieldName());
		}

		// Direct self-validation on ObjectNode::__construct().
		foreach ([
			'empty segment' => ['card', ['' => new FieldNode('card.', $users, 'name')]],
			'dotted segment' => ['card', ['a.b' => new FieldNode('card.a.b', $users, 'name')]],
			'non-string segment' => ['card', [0 => new FieldNode('card.0', $users, 'name')]],
			'non-value child' => ['card', ['posts' => $this->relationSchema('posts')]],
			'mismatched child path' => ['card', ['name' => new FieldNode('other.name', $users, 'name')]],
		] as $label => [$path, $badChildren]) {
			try {
				new ObjectNode($path, $badChildren);
				self::fail("Expected ObjectNode validation failure for {$label}.");
			} catch (InvalidSchemaException) {
				$this->addToAssertionCount(1);
			}
		}

		$wrapped = ObjectNode::wrap(['card', 'nested', 'name'], new FieldNode('card.nested.name', $users, 'name'));
		self::assertSame('card', $wrapped->getPath());
		self::assertSame($wrapped, $wrapped->find('card'));
		self::assertSame($wrapped->children['nested'], $wrapped->find('card.nested'));
		self::assertSame('name', $wrapped->find('card.nested.name')?->getFieldName());
		self::assertNull($wrapped->find('card.nested.missing'));
		self::assertNull($wrapped->find('other.nested.name'));

		$merged = $wrapped->merge(ObjectNode::wrap(['card', 'nested', 'email'], new FieldNode('card.nested.email', $users, 'email')));
		self::assertSame(['name', 'email'], array_keys($merged->find('card.nested')->children));

		try {
			$merged->merge(ObjectNode::wrap(['card', 'nested', 'name'], new FieldNode('card.nested.name', $users, 'email')));
			self::fail('Expected duplicate leaf merge conflict.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString('card.nested.name', $error->getMessage());
		}

		try {
			$merged->merge(new ObjectNode('card', ['nested' => new FieldNode('card.nested', $users, 'name')]));
			self::fail('Expected group/leaf merge conflict.');
		} catch (InvalidSchemaException $error) {
			self::assertStringContainsString("Conflicting dotted-key path 'card.nested'", $error->getMessage());
		}
	}

	public function testWithAdditionalFieldsPreservesMutabilityOfOpenAndSelfReferencingSchemas(): void
	{
		$users = $this->users();
		$posts = $this->posts();

		$parent = new RepresentationSchema($users);
		$child = new RepresentationSchema($posts);
		$child->insert(new FieldNode('title', $posts, 'title'));
		$parent->insert(new FieldNode('id', $users, 'id'));
		$parent->insert(new RelationNode('posts', $users, 'posts', $child));

		$extended = $parent->withAdditionalFields(new FieldNode('name', $users, 'name'));
		$child->insert(new FieldNode('id', $posts, 'id'));
		$parent->insert(new FieldNode('email', $users, 'email'));
		$extended->insert(new FieldNode('email', $users, 'email'));
		self::assertTrue($child->hasField('id'));
		self::assertTrue($parent->hasField('email'));
		self::assertTrue($extended->hasField('name'));
		self::assertTrue($extended->hasField('email'));

		$selfRef = new RepresentationSchema($users);
		$selfRef->insert(new FieldNode('id', $users, 'id'));
		$selfRef->insert(new RelationNode('manager', $users, 'manager', $selfRef));
		$selfExtended = $selfRef->withAdditionalFields(new FieldNode('name', $users, 'name'));
		$selfRef->insert(new FieldNode('email', $users, 'email'));
		self::assertTrue($selfRef->hasField('email'));
		self::assertTrue($selfExtended->hasField('name'));

		$locked = new RepresentationSchema($users);
		$locked->insert(new FieldNode('id', $users, 'id'));
		$locked->lock();
		$lockedExtended = $locked->withAdditionalFields(new FieldNode('name', $users, 'name'));
		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('immutable');
		$lockedExtended->insert(new FieldNode('email', $users, 'email'));
	}

	private function fieldSchema(
		string $path,
		bool $writable = true,
		bool $public = true,
	): FieldNode {
		return new FieldNode($path, $this->users(), $path, $writable, public: $public);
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
