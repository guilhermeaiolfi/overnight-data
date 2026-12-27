<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\State;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use function ON\Data\Query\x;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\ExpressionNode;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RelationNode;
use ON\Data\Schema\RepresentationFieldRole;
use ON\Data\Schema\RepresentationSchema;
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

	public function testAddFieldAndGetFieldByPath(): void
	{
		$schema = new RepresentationSchema($this->users());
		$fieldSchema = $this->fieldSchema('name');

		$schema->addField($fieldSchema);

		self::assertTrue($schema->hasField('name'));
		self::assertSame($fieldSchema, $schema->getField('name'));
		self::assertSame([$fieldSchema], $schema->getFields());
	}

	public function testAddRelationAndGetRelationByPath(): void
	{
		$schema = new RepresentationSchema($this->users());
		$relation = $this->relationSchema('posts');

		$schema->addRelation($relation);

		self::assertTrue($schema->hasRelation('posts'));
		self::assertSame($relation, $schema->getRelation('posts'));
		self::assertSame([$relation], $schema->getRelations());
	}

	public function testRelatedSchemaIsRootedAtRelatedCollection(): void
	{
		$schema = new RepresentationSchema($this->users());
		$relation = $this->relationSchema('posts');
		$schema->addRelation($relation);

		self::assertSame('posts', $relation->getRelatedSchema()->getCollectionName());
	}

	public function testHasPathWorksAcrossFieldsAndRelations(): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->addField($this->fieldSchema('name'));
		$schema->addRelation($this->relationSchema('posts'));

		self::assertTrue($schema->hasPath('name'));
		self::assertTrue($schema->hasPath('posts'));
		self::assertFalse($schema->hasPath('missing'));
	}

	public function testGetPathsPreservesInsertionOrderForFieldsAndRelations(): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->addField($this->fieldSchema('name'));
		$schema->addRelation($this->relationSchema('posts'));
		$schema->addField($this->fieldSchema('email'));

		self::assertSame(['name', 'posts', 'email'], $schema->getPaths());
	}

	public function testAddExpressionAndPathCollisionAcrossKinds(): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->addField($this->fieldSchema('name'));
		$schema->addExpression(new ExpressionNode(
			'lineTotal',
			x()->literal(1),
		));

		self::assertTrue($schema->hasExpression('lineTotal'));
		self::assertTrue($schema->hasPath('lineTotal'));
		self::assertSame(['name', 'lineTotal'], $schema->getPaths());
		self::assertFalse($schema->getExpression('lineTotal')->isWritable());

		$this->expectException(InvalidSchemaException::class);
		$schema->addRelation($this->relationSchema('lineTotal'));
	}

	public function testSourcesAreMemoizedUntilFieldsChange(): void
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$schema->addField(new FieldNode('name', $users, 'name'));
		$first = $schema->getSources();
		$second = $schema->getSources();
		self::assertSame($first, $second);

		$schema->addField(new FieldNode('email', $users, 'email'));
		$third = $schema->getSources();
		self::assertNotSame($first, $third);
		self::assertCount(1, $third);
		self::assertTrue($third[0]->hasField('email'));
	}

	public function testDuplicateFieldPathThrows(): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->addField($this->fieldSchema('name'));

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('name');
		$schema->addField($this->fieldSchema('name'));
	}

	public function testDuplicateRelationPathThrows(): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->addRelation($this->relationSchema('posts'));

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('posts');
		$schema->addRelation($this->relationSchema('posts'));
	}

	public function testDuplicatePathAcrossFieldAndRelationThrows(): void
	{
		$schema = new RepresentationSchema($this->users());
		$schema->addField($this->fieldSchema('posts'));

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('posts');
		$schema->addRelation($this->relationSchema('posts'));
	}

	public function testWritableFilterWorks(): void
	{
		$schema = new RepresentationSchema($this->users());
		$writable = $this->fieldSchema('name');
		$schema->addField($writable);
		$schema->addField($this->fieldSchema('upperName', false));

		self::assertSame([$writable], $schema->getWritableFieldSchemas());
	}

	public function testRelationSchemasAreNotReturnedByFieldFilters(): void
	{
		$schema = new RepresentationSchema($this->users());
		$writable = $this->fieldSchema('name');
		$readOnly = $this->fieldSchema('upperName', false);
		$schema->addField($writable);
		$schema->addField($readOnly);
		$schema->addRelation($this->relationSchema('posts'));

		self::assertSame([$writable], $schema->getWritableFieldSchemas());
	}

	public function testFieldInsertionOrderIsPreserved(): void
	{
		$schema = new RepresentationSchema($this->users());
		$name = $this->fieldSchema('name');
		$email = $this->fieldSchema('email');

		$schema->addField($name);
		$schema->addField($email);

		self::assertSame([$name, $email], $schema->getFields());
	}

	public function testFieldRoleFiltersSplitPublicAndImplicitWithoutHandFiltering(): void
	{
		$schema = new RepresentationSchema($this->users());
		$name = $this->fieldSchema('name');
		$id = $this->fieldSchema('id', role: RepresentationFieldRole::Implicit);
		$email = $this->fieldSchema('email');
		$schema->addField($name);
		$schema->addField($id);
		$schema->addField($email);
		$schema->addRelation($this->relationSchema('posts'));
		$schema->addExpression(new ExpressionNode(
			'lineTotal',
			x()->literal(1),
		));

		self::assertSame([$name, $id, $email], $schema->getFields());
		self::assertSame([$name, $email], $schema->getPublicFields());
		self::assertSame([$id], $schema->getImplicitFields());
		self::assertSame([$name, $email], $schema->getFieldsByRole(RepresentationFieldRole::Public));
		self::assertSame(['name', 'email'], $schema->getFieldPathsByRole(RepresentationFieldRole::Public));
		self::assertSame(['id'], $schema->getFieldPathsByRole(RepresentationFieldRole::Implicit));
		self::assertSame(['name', 'email', 'lineTotal'], $schema->getPublicScalarPaths());
		self::assertSame(['id'], $schema->getImplicitScalarPaths());
		self::assertSame(
			[$email],
			$schema->filterFields(static fn (FieldNode $field): bool => $field->getPath() === 'email'),
		);
		self::assertSame(['name', 'id', 'email', 'posts', 'lineTotal'], $schema->getPaths());
		self::assertSame(['name', 'email', 'posts', 'lineTotal'], array_keys($schema->getNodes()));
	}

	public function testFlatHeterogeneousFieldsCanTargetCollectionsOtherThanRoot(): void
	{
		$users = $this->users();
		$companies = $this->posts();
		$schema = new RepresentationSchema($users);
		$root = new FieldNode('name', $users, 'name');
		$foreign = new FieldNode('companyName', $companies, 'title', sourcePath: ['company']);
		$schema->addField($root);
		$schema->addField($foreign);

		self::assertSame('users', $schema->getCollectionName());
		self::assertSame($root, $schema->getFieldForSource([], 'name'));
		self::assertSame($foreign, $schema->getFieldForSource(['company'], 'title'));
	}

	public function testFindsStructuralFieldForSourcePathAndField(): void
	{
		$users = $this->users();
		$field = new FieldNode('displayName', $users, 'name');
		$schema = new RepresentationSchema($users);
		$schema->addField($field);

		self::assertSame($field, $schema->getFieldForSource([], 'name'));
		self::assertTrue($schema->hasFieldForSource([], 'name'));
		self::assertFalse($schema->hasFieldForSource([], 'email'));
	}

	public function testSameTerminalCollectionFieldsStayDistinctBySourcePath(): void
	{
		$users = $this->users();
		$schema = new RepresentationSchema($users);
		$rootName = new FieldNode('name', $users, 'name');
		$managerName = new FieldNode('managerName', $users, 'name', sourcePath: ['manager']);
		$schema->addField($rootName);
		$schema->addField($managerName);

		self::assertSame($rootName, $schema->getFieldForSource([], 'name'));
		self::assertSame($managerName, $schema->getFieldForSource(['manager'], 'name'));
		self::assertNotSame(
			$schema->getFieldForSource([], 'name'),
			$schema->getFieldForSource(['manager'], 'name'),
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
			self::assertSame(['details.name'], $flatFirst->getPaths());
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
		$schema->addField(new FieldNode('first', $users, 'name', sourcePath: ['ref']));
		$schema->addField(new FieldNode('second', $posts, 'title', sourcePath: ['ref']));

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
		$schema->addField(new FieldNode('a', $built, 'name', sourcePath: ['alias'], sourceLinks: [$built->getRelation('first')]));
		$schema->addField(new FieldNode('b', $built, 'id', sourcePath: ['alias'], sourceLinks: [$built->getRelation('second')]));

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage("Conflicting structural links at path 'alias'.");

		$schema->getSources();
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
