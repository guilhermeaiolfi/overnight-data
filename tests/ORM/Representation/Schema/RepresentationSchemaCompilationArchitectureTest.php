<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation\Schema;

use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Definition\Relation\MutableM2MRelation;
use ON\Data\ORM\Exception\SyncException;
use ON\Data\ORM\Record\RecordState;
use ON\Data\ORM\Relation\ToManyRelationState;
use ON\Data\ORM\Representation\State\RepresentationState;
use ON\Data\ORM\Session;
use ON\Data\Query\Schema\QueryRepresentationSchemaCompiler;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Support\RecordingCommandExecutor;

final class RepresentationSchemaCompilationArchitectureTest extends TestCase
{
	use OrmFixture;

	public function testRemovedLegacyProjectionIdentityProviderApiDoesNotExist(): void
	{
		$root = dirname(__DIR__, 4);

		self::assertDirectoryDoesNotExist($root . '/src/ORM/Binding');
		self::assertFileDoesNotExist($root . '/src/ORM/ManualProjection/ManualProjectionIdentityProvider.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Compiler/ProjectionSourceResolver.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Shape/RepresentationSourceResolverInterface.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Shape/ResolvedRepresentationSource.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Shape/RepresentationFieldShape.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Query/QueryRepresentationSourceResolver.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Query/RootRepresentationSourceResolver.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Query/QueryRepresentationSelectionNormalizer.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Shape/RepresentationSchemaAssembler.php');
		self::assertDirectoryDoesNotExist($root . '/src/ORM/Representation/Schema/Shape');
	}

	public function testDeclarationWrapperClassesDoNotExist(): void
	{
		$root = dirname(__DIR__, 4);

		self::assertFileDoesNotExist($root . '/src/ORM/ManualProjection/ProjectionSourceDeclaration.php');
		self::assertFileDoesNotExist($root . '/src/ORM/ManualProjection/ProjectionPathDeclaration.php');
	}

	public function testLegacyManualProjectionNamespaceDoesNotExist(): void
	{
		$root = dirname(__DIR__, 4);

		self::assertDirectoryDoesNotExist($root . '/src/ORM/ManualProjection');
	}

	public function testSelectQueryCompilerDoesNotReferenceManualRepresentationSchema(): void
	{
		$root = dirname(__DIR__, 4) . '/src/Query/Schema';
		$files = glob($root . '/*.php') ?: [];
		self::assertNotEmpty($files);

		foreach ($files as $path) {
			$contents = (string) file_get_contents($path);

			self::assertStringNotContainsString('ON\Data\ORM\Representation\Schema\Manual', $contents, $path);
		}
	}

	public function testCompilerResolvesAliasedSelectionsToFieldSchemas(): void
	{
		$users = $this->users();
		$query = new SelectQuery($users);
		$query->select($query->name->as('display_name'));

		$schema = (new QueryRepresentationSchemaCompiler())->compile($query);

		self::assertTrue($schema->hasField('display_name'));
		self::assertSame('name', $schema->getField('display_name')->getFieldName());
		self::assertSame('users', $schema->getField('display_name')->getCollectionName());
		self::assertSame([], $schema->getField('display_name')->getSourcePath());
	}

	public function testRemovedShapeResolverLayerDoesNotExist(): void
	{
		$root = dirname(__DIR__, 4);

		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Shape/RepresentationFieldShape.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Shape/RepresentationSourceResolverInterface.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Query/QueryRepresentationSourceResolver.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Query/QueryRepresentationSelectionNormalizer.php');
		self::assertFileDoesNotExist($root . '/src/ORM/Representation/Schema/Shape/RepresentationSchemaAssembler.php');
		self::assertDirectoryDoesNotExist($root . '/src/ORM/Representation/Schema/Shape');
	}

	public function testSessionDoesNotExposeDurableProjectionStores(): void
	{
		$methods = get_class_methods(Session::class);

		foreach ([
			'getProjectionSources',
			'getProjectionRecords',
			'getProjectionRelations',
			'trackProjectionSource',
			'trackProjectionRelation',
			'projection',
			'detach',
		] as $method) {
			self::assertNotContains($method, $methods);
		}

		self::assertContains('getRecords', $methods);
		self::assertContains('getRepresentations', $methods);
		self::assertContains('getRelations', $methods);
		self::assertContains('update', $methods);
		self::assertContains('schemaOf', $methods);
		self::assertContains('relation', $methods);
	}

	public function testSelectQueryProjectionReturnsCompiledRepresentationSchema(): void
	{
		$users = $this->users();
		$query = new SelectQuery($users);
		$query->select($query->name->as('display_name'));

		$schema = $query->projection();

		self::assertInstanceOf(RepresentationSchema::class, $schema);
		self::assertSame('users', $schema->getCollectionName());
		self::assertTrue($schema->hasField('display_name'));
		self::assertFalse($schema->hasField('name'));
		self::assertSame('name', $schema->getField('display_name')->getFieldName());
		self::assertTrue($schema->hasField('id'));
		self::assertTrue($schema->getField('id')->isReadOnly());
	}

	public function testSelectQueryProjectionMatchesQueryRepresentationSchemaCompiler(): void
	{
		$users = $this->users();
		$query = new SelectQuery($users);
		$query->select($query->id, $query->name);

		$viaProjection = $query->projection();
		$viaCompiler = (new QueryRepresentationSchemaCompiler())->compile($query);

		self::assertSame($viaCompiler->getPaths(), $viaProjection->getPaths());
		self::assertSame('name', $viaProjection->getField('name')->getFieldName());
	}

	public function testSessionUpdateFromSyncTracksDtoAsExisting(): void
	{
		$users = $this->users();
		$session = new Session(new RecordingCommandExecutor());
		$query = new SelectQuery($users);
		$query->select($query->id, $query->name);
		$map = $query->projection();
		$dto = $this->representation(['id' => 10, 'name' => 'Ada']);

		$builder = $session->update($dto, $map);
		$result = $session->sync($dto);

		self::assertSame($dto, $builder->getRepresentation());
		self::assertSame($map, $builder->getIntent()->getSchema());
		self::assertSame($users, $map->getCollection());
		// DTO values are applied as dirty during flat adopt; sync may be a no-op.
		self::assertFalse($result->hasChanges());

		$tracked = $session->getRepresentations()->get($dto);
		self::assertInstanceOf(RepresentationState::class, $tracked);
		$record = $tracked->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $record);
		self::assertTrue($record->isDirty());
		self::assertSame(['id' => 10], $record->getKey()?->getValues());
		self::assertSame('Ada', $record->getValue('name'));
	}

	public function testSchemaOfReturnsTrackedRepresentationSchema(): void
	{
		$session = new Session(new RecordingCommandExecutor());
		$users = $this->users();
		$schema = $this->userSchemaWithId();
		$dto = $this->representation(['id' => 10, 'name' => 'Ada']);
		$record = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$session->getRecords()->add($record);
		$this->adoptWithRecord($session, $dto, $schema, $record);

		self::assertSame($schema, $session->schemaOf($dto));
		self::assertSame(['id', 'name'], $session->schemaOf($dto)->getPaths());
	}

	public function testSchemaOfThrowsWhenRepresentationIsNotTracked(): void
	{
		$session = new Session(new RecordingCommandExecutor());

		$this->expectException(SyncException::class);
		$this->expectExceptionMessage('not tracked');

		$session->schemaOf($this->representation(['name' => 'Ada']));
	}

	public function testDetachWithIdentifyUnlinksM2MTargetWithoutDeletingIt(): void
	{
		[$users, $tags] = $this->usersWithTags();
		$session = new Session(new RecordingCommandExecutor());
		$ownerRecord = RecordState::clean($users->getKey(10), ['id' => 10, 'name' => 'Ada']);
		$session->getRecords()->add($ownerRecord);
		$owner = $this->representation(['id' => 10, 'name' => 'Ada']);
		$this->adoptWithRecord($session, $owner, $this->ownerSchemaWithTags($users, $tags), $ownerRecord);

		$tag = $session->identify($tags, ['id' => 3]);
		$session->relation($owner, 'tags')->detach($tag);

		$relation = $session->getRelations()->get($ownerRecord, 'tags');
		self::assertInstanceOf(ToManyRelationState::class, $relation);
		$removed = $relation->getRemoved();
		self::assertCount(1, $removed);
		$tagRecord = $session->getRepresentations()->get($tag)->getSingleRecord();
		self::assertInstanceOf(RecordState::class, $tagRecord);
		self::assertSame($tagRecord, $removed[0]);
		self::assertTrue($session->getRepresentations()->has($tag));
		self::assertFalse($tagRecord->isRemoved());
		self::assertTrue($tagRecord->isClean());
	}

	/**
	 * @return array{0: CollectionInterface, 1: CollectionInterface, 2: CollectionInterface}
	 */
	private function usersWithTags(): array
	{
		$definitions = new Definitions();
		$definitions->collection('tags')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->end();
		$definitions->collection('user_tag')
			->field('user_id', 'int')->end()
			->field('tag_id', 'int')->end()
			->end();
		$users = $definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();
		$users->relation('tags', MutableM2MRelation::class)
			->collection('tags')
			->innerKey('id')
			->outerKey('id')
			->through('user_tag')
				->innerKey('user_id')
				->outerKey('tag_id')
				->end();
		$registry = $definitions->build();
		$users = $registry->getCollection('users');
		$relation = $users->getRelation('tags');

		self::assertInstanceOf(M2MRelation::class, $relation);
		$tags = $registry->getCollection('tags');
		$through = $registry->getCollection('user_tag');
		self::assertInstanceOf(CollectionInterface::class, $tags);
		self::assertInstanceOf(CollectionInterface::class, $through);

		return [$users, $tags, $through];
	}

	private function ownerSchemaWithTags(CollectionInterface $users, CollectionInterface $tags): RepresentationSchema
	{
		$schema = new RepresentationSchema($users);
		$schema->addField(new RepresentationFieldSchema('id', $users, 'id'));
		$schema->addField(new RepresentationFieldSchema('name', $users, 'name'));
		$tagSchema = new RepresentationSchema($tags);
		$tagSchema->addField(new RepresentationFieldSchema('id', $tags, 'id'));
		$schema->addRelation(new RepresentationRelationSchema(
			'tags',
			$users,
			'tags',
			$tagSchema,
			false,
		));

		return $schema;
	}
}
