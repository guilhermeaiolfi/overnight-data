<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation\Schema;

use InvalidArgumentException;
use ON\Data\Definition\Collection\CollectionInterface;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Relation\M2MRelation;
use ON\Data\Query\Schema\QueryRepresentationSchemaCompiler;
use ON\Data\Query\SelectQuery;
use ON\Data\Schema\RepresentationFieldSchema;
use ON\Data\Schema\RepresentationRelationSchema;
use ON\Data\Schema\RepresentationSchema;
use PHPUnit\Framework\TestCase;
use Tests\ON\Data\ORM\Support\OrmFixture;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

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

	public function testSessionUpdatesExistingDtoUsingQueryProjection(): void
	{
		$users = $this->users();
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$db->exec("INSERT INTO users VALUES (10, 'Before')");
		$session = $db->database->session();
		$query = $session->query($users);
		$schema = $query->select($query->id, $query->name)->projection();
		$dto = $this->representation(['id' => 10, 'name' => 'Ada']);

		$session->update($dto, $schema);
		self::assertTrue($session->flush());
		self::assertSame([['id' => 10, 'name' => 'Ada']], $db->sql->fetchAll('SELECT id, name FROM users'));
	}

	public function testAdoptionRetainsTheSuppliedRepresentationSchema(): void
	{
		$session = SqliteMemoryHarness::create()->database->session();
		$query = $session->query($this->users());
		$schema = $query->select($query->id, $query->name)->projection();
		$dto = $this->representation(['id' => 10, 'name' => 'Ada']);
		$session->adopt($dto, $schema);

		self::assertSame($schema, $session->representations->trackedOf($dto)?->schema);
		self::assertSame(['id', 'name'], $schema->getPaths());
	}

	public function testUpdateWithoutSchemaRejectsUntrackedDto(): void
	{
		$session = SqliteMemoryHarness::create()->database->session();
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Untracked DTO');
		$session->update($this->representation(['name' => 'Ada']));
	}

	public function testDetachWithIdentifyUnlinksM2MTargetWithoutDeletingIt(): void
	{
		[$users, $tags] = $this->usersWithTags();
		$db = SqliteMemoryHarness::create();
		$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT)');
		$db->exec('CREATE TABLE tags (id INTEGER PRIMARY KEY, label TEXT)');
		$db->exec('CREATE TABLE user_tag (user_id INTEGER, tag_id INTEGER)');
		$db->exec("INSERT INTO users VALUES (10, 'Ada')");
		$db->exec("INSERT INTO tags VALUES (3, 'PHP')");
		$db->exec('INSERT INTO user_tag VALUES (10, 3)');
		$session = $db->database->session();
		$owner = $this->representation(['id' => 10, 'name' => 'Ada']);
		$session->adopt($owner, $this->ownerSchemaWithTags($users, $tags));

		$session->relation($owner, 'tags')->detach($session->identify($tags, 3));
		self::assertTrue($session->flush());
		self::assertNull($db->fetchRow('SELECT tag_id FROM user_tag'));
		self::assertSame(['label' => 'PHP'], $db->fetchRow('SELECT label FROM tags WHERE id = 3'));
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
		$users->relation('tags', M2MRelation::class)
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
