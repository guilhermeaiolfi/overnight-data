<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Representation\Schema;

use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Query\Expression\AliasedExpression;
use function ON\Data\Query\query;
use ON\Data\Query\Schema\QueryRepresentationSchemaCompiler;
use ON\Data\Query\SelectQuery;
use function ON\Data\Query\x;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\ExpressionNode;
use ON\Data\Schema\ObjectSelection;
use ON\Data\Schema\RepresentationSchema;
use ON\Data\Schema\RepresentationSource;
use PHPUnit\Framework\TestCase;

final class QueryRepresentationSchemaCompilerTest extends TestCase
{
	private QueryRepresentationSchemaCompiler $compiler;

	protected function setUp(): void
	{
		$this->compiler = new QueryRepresentationSchemaCompiler();
	}

	public function testCompilesSelectedRootScalarFields(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query->select($query->name));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->hasField('name'));
		self::assertTrue($schema->getField('name')->isWritable());
		self::assertFalse($schema->getField('name')->shouldSkipWhenMissing());
		self::assertSame('name', $schema->getField('name')->getFieldName());
	}

	public function testCompilesAliasedRootExpressions(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, function (SelectQuery $query) {
			$query->select(
				$query->name,
				x()->add($query->id, $query->id)->as('idSquared'),
			);
		});

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->hasField('name'));
		$idSquared = $schema->find('idSquared');
		self::assertInstanceOf(ExpressionNode::class, $idSquared);
		self::assertFalse($idSquared->isWritable());
		self::assertTrue($schema->hasPath('idSquared'));
		self::assertSame(['name', 'idSquared'], array_keys($schema->getNodes()));
	}

	public function testUsesAliasAsRepresentationPathWhenSelectedFieldIsAliased(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query->select($query->name->as('display_name')));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->hasField('display_name'));
		self::assertFalse($schema->hasField('name'));
		self::assertSame('name', $schema->getField('display_name')->getFieldName());
	}

	public function testIncludesMissingPrimaryKeyFieldsAsReadOnly(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query->select($query->name));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->hasField('id'));
		self::assertTrue($schema->getField('id')->isReadOnly());
		self::assertTrue($schema->getField('id')->isImplicit());
		self::assertFalse($schema->getField('id')->shouldSkipWhenMissing());
		self::assertTrue($schema->getField('name')->isWritable());
		self::assertTrue($schema->getField('name')->isPublic());
		self::assertSame(['name'], array_keys($schema->getNodes()));
		self::assertSame(['id'], array_keys($schema->getFields(public: false)));
		self::assertSame(['name' => $schema->getField('name')], $schema->getFields(public: true));
		self::assertSame(['id' => $schema->getField('id')], $schema->getFields(public: false));
	}

	public function testSupportsCompositePrimaryKeys(): void
	{
		$registry = $this->makeCompositePrimaryKeyRegistry();
		$memberships = $registry->getCollection('memberships');
		$query = query($memberships, fn (SelectQuery $query) => $query->select($query->role));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->hasField('tenant_id'));
		self::assertTrue($schema->hasField('user_id'));
		self::assertTrue($schema->getField('tenant_id')->isReadOnly());
		self::assertTrue($schema->getField('user_id')->isReadOnly());
		self::assertTrue($schema->getField('role')->isWritable());
	}

	public function testFallsBackToAllCollectionFieldsWhenRootQueryHasNoExplicitScalarSelection(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query->posts->load());

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->hasField('id'));
		self::assertTrue($schema->hasField('name'));
		self::assertTrue($schema->getField('id')->isWritable());
		self::assertTrue($schema->getField('name')->isWritable());
	}

	public function testCompilesRelationSourcedFlatFieldToRelatedCollection(): void
	{
		$registry = $this->makeRegistryWithCompany();
		$users = $registry->getCollection('users');
		$companies = $registry->getCollection('companies');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->id, $query->company->name->as('name')));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->hasField('id'));
		self::assertTrue($schema->hasField('name'));
		self::assertSame('users', $schema->getField('id')->getCollectionName());
		self::assertSame('companies', $schema->getField('name')->getCollectionName());
		self::assertSame('name', $schema->getField('name')->getFieldName());
		self::assertTrue($schema->getField('id')->isRootSource());
		self::assertSame(['company'], $schema->getField('name')->getSourcePath());

		$companyIdPath = $this->implicitSourceFieldPath($schema, ['company'], 'id');
		self::assertSame('company.id', $companyIdPath);
		self::assertTrue($schema->getField($companyIdPath)->isImplicit());
		self::assertCount(2, $query->getSelections()->getAll());
		$companySource = $this->sourceAt($schema->getSources(), ['company']);
		self::assertSame($companyIdPath, $companySource->getFieldPath('id'));
	}

	public function testCompileReturnsRepresentationSchemaWithoutInternalSelections(): void
	{
		$registry = $this->makeRegistryWithCompany();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->id, $query->company->name->as('name')));

		$schema = $this->compiler->compile($query);

		self::assertInstanceOf(RepresentationSchema::class, $schema);
		self::assertTrue($schema->hasField('id'));
		self::assertTrue($schema->hasField('name'));
		self::assertSame(['company'], $schema->getField('name')->getSourcePath());
		self::assertCount(2, $query->getSelections()->getAll());
	}

	public function testPreparePlanDoesNotAddInternalWhenCompileAddsSourcePrimaryKey(): void
	{
		$registry = $this->makeRegistryWithCompany();
		$users = $registry->getCollection('users');

		$schemaQuery = query($users, fn (SelectQuery $query) => $query
			->select($query->id, $query->company->name->as('name')));
		$schema = $this->compiler->compile($schemaQuery);
		self::assertSame('company.id', $this->implicitSourceFieldPath($schema, ['company'], 'id'));
		self::assertCount(2, $schemaQuery->getSelections()->getAll());

		$resultQuery = query($users, fn (SelectQuery $query) => $query
			->select($query->id, $query->company->name->as('name')));
		$schema = $this->compiler->compile($resultQuery);

		self::assertCount(2, $resultQuery->getSelections()->getAll());
		self::assertSame(
			$this->implicitSourceFieldPath($schema, ['company'], 'id'),
			$this->sourceAt($schema->getSources(), ['company'])->getFieldPath('id'),
		);
	}

	public function testCompileReturnsRepresentationSchemaWithSourcePathKeyedIdentities(): void
	{
		$registry = $this->makeRegistryWithCompany();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->id, $query->company->name->as('name')));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->getField('name')->getSourcePath() === ['company']);
		self::assertSame(
			$this->implicitSourceFieldPath($schema, ['company'], 'id'),
			$this->sourceAt($schema->getSources(), ['company'])->getFieldPath('id'),
		);
	}

	public function testCompileCarriesStructuralRepresentationSources(): void
	{
		$registry = $this->makeRegistryWithCompany();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select(
				$query->id,
				$query->company->name->as('companyName'),
				$query->company->id->as('companyId'),
			));

		$schema = $this->compiler->compile($query);
		$sources = $schema->getSources();

		self::assertCount(2, $sources);
		self::assertSame([], $sources[0]->getPath());
		self::assertSame(['company'], $sources[1]->getPath());
		self::assertSame('companies', $sources[1]->getCollection()->getName());
		self::assertTrue($sources[1]->hasField('name'));
		self::assertTrue($sources[1]->hasField('id'));
		self::assertFalse($sources[1]->hasField('companyName'));
		self::assertSame('companyName', $sources[1]->getFieldPath('name'));
		self::assertSame('companyId', $sources[1]->getFieldPath('id'));
		self::assertFalse($schema->getField('id')->shouldSkipWhenMissing());
		self::assertTrue($schema->getField('companyName')->shouldSkipWhenMissing());
	}

	public function testComputedExpressionsDoNotCreateRepresentationSourceFields(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query->select($query->name, $query->id->count()->as('post_count')));

		$schema = $this->compiler->compile($query);

		self::assertFalse($schema->hasField('post_count'));
		self::assertCount(1, $schema->getSources());
		self::assertNull($schema->getSources()[0]->getFieldPath('post_count'));
	}

	public function testSameTerminalCollectionFlatProjectionKeepsDistinctSourcePaths(): void
	{
		$registry = $this->makeRegistryWithManager();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name, $query->manager->name->as('managerName')));

		$schema = $this->compiler->compile($query);

		self::assertSame('users', $schema->getField('name')->getCollectionName());
		self::assertSame('users', $schema->getField('managerName')->getCollectionName());
		self::assertSame([], $schema->getField('name')->getSourcePath());
		self::assertSame(['manager'], $schema->getField('managerName')->getSourcePath());

		self::assertCount(2, $query->getSelections()->getAll());
		self::assertSame('manager.id', $this->implicitSourceFieldPath($schema, ['manager'], 'id'));
	}

	public function testInternalIdentityFieldPathsDoNotCollideWithVisibleAliases(): void
	{
		$registry = $this->makeRegistryWithCompany();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->company->name->as('company_name')));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->hasField('company_name'));
		self::assertTrue($schema->hasField('company.id'));
		self::assertTrue($schema->getField('company.id')->isImplicit());
		self::assertSame('id', $schema->getField('company.id')->getFieldName());
		self::assertSame(['company'], $schema->getField('company.id')->getSourcePath());
		self::assertSame('company.id', $this->implicitSourceFieldPath($schema, ['company'], 'id'));
		self::assertCount(1, $query->getSelections()->getAll());
	}

	public function testCompilesSelectedRootRelation(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name)
			->posts
			->select('title'));

		$schema = $this->compiler->compile($query);
		$posts = $schema->getRelation('posts');

		self::assertSame('posts', $posts->getPath());
		self::assertSame('users', $posts->getOwnerCollectionName());
		self::assertSame('posts', $posts->getRelationName());
		self::assertTrue($posts->isMany());
		self::assertTrue($posts->getRelatedSchema()->hasField('title'));
		self::assertTrue($posts->getRelatedSchema()->hasField('id'));
		self::assertTrue($posts->getRelatedSchema()->getField('id')->isReadOnly());
		self::assertFalse($posts->requiresQueryConstraints());
	}

	public function testCompilesNestedAliasedAndFlatFieldsOnRelationLevel(): void
	{
		$definitions = $this->makeDefinitions();
		$definitions->getCollection('posts')
			->belongsTo('author', 'users')->innerKey('user_id')->outerKey('id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$query = query($users, function (SelectQuery $query): void {
			$query->select($query->id);
			$query->posts->select(
				$query->posts->title->as('headline'),
				$query->posts->author->name->as('authorName'),
			);
		});

		$schema = $this->compiler->compile($query);
		$postsSchema = $schema->getRelation('posts')->getRelatedSchema();

		self::assertTrue($postsSchema->hasField('headline'));
		self::assertFalse($postsSchema->hasField('title'));
		self::assertSame('title', $postsSchema->getField('headline')->getFieldName());
		self::assertSame([], $postsSchema->getField('headline')->getSourcePath());
		self::assertFalse($postsSchema->getField('headline')->shouldSkipWhenMissing());

		self::assertTrue($postsSchema->hasField('authorName'));
		self::assertSame('name', $postsSchema->getField('authorName')->getFieldName());
		self::assertSame(['author'], $postsSchema->getField('authorName')->getSourcePath());
		self::assertSame('users', $postsSchema->getField('authorName')->getCollectionName());
		self::assertTrue($postsSchema->getField('authorName')->shouldSkipWhenMissing());
		self::assertTrue($postsSchema->hasField('author.id'));
		self::assertTrue($postsSchema->getField('author.id')->isImplicit());
		self::assertSame(['author'], $postsSchema->getField('author.id')->getSourcePath());
	}

	public function testCompilesNestedAliasedExpressionsOnRelationLevel(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');

		$query = query($users, function (SelectQuery $query): void {
			$query->select($query->id);
			$query->posts->select(
				$query->posts->title,
				x()->concat($query->posts->title, '!')->as('headlineBang'),
			);
		});

		$schema = $this->compiler->compile($query);
		$postsSchema = $schema->getRelation('posts')->getRelatedSchema();

		self::assertTrue($postsSchema->hasField('title'));
		$headlineBang = $postsSchema->find('headlineBang');
		self::assertInstanceOf(ExpressionNode::class, $headlineBang);
		self::assertFalse($headlineBang->isWritable());
		self::assertTrue($postsSchema->hasPath('headlineBang'));
		self::assertSame(['title', 'headlineBang'], array_keys($postsSchema->getNodes()));
	}

	public function testUnqualifiedRelationCoverageIsFull(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name)
			->posts
			->load());

		$schema = $this->compiler->compile($query);

		self::assertFalse($schema->getRelation('posts')->requiresQueryConstraints());
		self::assertSame(RelationCoverage::Full, $query->posts->getCoverage());
	}

	public function testRelationWhereMakesLoadKnowledgePartial(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, function (SelectQuery $query): void {
			$query->select($query->name);
			$query->posts->select('title')->where(x()->eq($query->posts->title, 'Hello'));
		});

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->getRelation('posts')->requiresQueryConstraints());
		self::assertSame(RelationCoverage::Partial, $query->posts->getCoverage());
	}

	public function testRelationLimitMakesLoadKnowledgePartial(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, function (SelectQuery $query): void {
			$query->select($query->name);
			$query->posts
				->select('id', 'title')
				->orderBy($query->posts->id->asc())
				->limit(1);
		});

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->getRelation('posts')->requiresQueryConstraints());
		self::assertSame(RelationCoverage::Partial, $query->posts->getCoverage());
	}

	public function testRelationWithLoadAndNoFieldsFallsBackToTargetDefinitionFields(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name)
			->posts
			->load());

		$schema = $this->compiler->compile($query);
		$posts = $schema->getRelation('posts')->getRelatedSchema();

		self::assertTrue($posts->hasField('id'));
		self::assertTrue($posts->hasField('title'));
		self::assertTrue($posts->hasField('user_id'));
		self::assertTrue($posts->getField('title')->isWritable());
	}

	public function testRelationLoadCompilesStructuralToManyRelation(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name)
			->posts
			->load());

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->getRelation('posts')->isMany());
	}

	public function testRelationWithLimitStillCompilesStructuralRelation(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name)
			->posts
			->load()
			->limit(5));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->getRelation('posts')->isMany());
	}

	public function testRelationWithOffsetStillCompilesStructuralRelation(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name)
			->posts
			->select('title')
			->offset(10));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->getRelation('posts')->isMany());
	}

	public function testRelationWithConditionsStillCompilesStructuralRelation(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, function (SelectQuery $query): void {
			$query->select($query->name);
			$query->posts->select('title')->where(x()->eq($query->posts->title, 'Hello'));
		});

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->getRelation('posts')->isMany());
	}

	public function testToOneRelationDerivesSingleCardinalityFromDefinition(): void
	{
		$registry = $this->makeRegistryWithProfile();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name)
			->profile
			->load());

		$schema = $this->compiler->compile($query);
		$profile = $schema->getRelation('profile');

		self::assertTrue($profile->isSingle());
	}

	public function testNestedRelationCompilesIntoNestedRelatedSchemaNotFlattenedRootPaths(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name)
			->posts
			->comments
			->select('body'));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->hasRelation('posts'));
		self::assertFalse($schema->hasRelation('posts.comments'));

		$postsSchema = $schema->getRelation('posts')->getRelatedSchema();
		self::assertTrue($postsSchema->hasRelation('comments'));
		self::assertFalse($postsSchema->hasRelation('posts.comments'));

		$commentsSchema = $postsSchema->getRelation('comments')->getRelatedSchema();
		self::assertTrue($commentsSchema->hasField('body'));
		self::assertTrue($commentsSchema->hasField('id'));
		self::assertTrue($commentsSchema->getField('id')->isReadOnly());
	}

	public function testNestedStarWithFlatAliasPreservesBothStarFieldsAndFlatAlias(): void
	{
		$definitions = $this->makeDefinitionsWithCompany();
		$posts = $definitions->getCollection('posts');
		$posts->belongsTo('company', 'companies')->innerKey('id')->outerKey('id');
		$registry = $definitions->build();
		$users = $registry->getCollection('users');

		$query = query($users);
		$query->select($query->id);
		$query->posts->select($query->posts->all(), $query->posts->company->name->as('x'));

		$schema = $this->compiler->compile($query);
		$postsSchema = $schema->getRelation('posts')->getRelatedSchema();

		self::assertTrue($postsSchema->hasField('id'));
		self::assertTrue($postsSchema->hasField('title'));
		self::assertTrue($postsSchema->hasField('user_id'));
		self::assertTrue($postsSchema->hasField('x'));
		self::assertSame(['company'], $postsSchema->getField('x')->getSourcePath());
		self::assertSame('company.id', $this->implicitSourceFieldPath($postsSchema, ['company'], 'id'));
	}

	public function testIgnoresUnsupportedExpressions(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query->select($query->name, $query->id->count()->as('post_count')));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->hasField('name'));
		self::assertFalse($schema->hasField('post_count'));
	}

	public function testExpressionOnlyRootSelectionDoesNotFallbackToDefaultFields(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query->select($query->id->count()->as('total')));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->hasField('id'));
		self::assertTrue($schema->getField('id')->isReadOnly());

		self::assertFalse($schema->hasField('name'));
	}

	public function testShapeBasedRootAndFlatFieldsPreserveWritabilityAndSourcePaths(): void
	{
		$registry = $this->makeRegistryWithManager();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name, $query->manager->name->as('managerName')));

		$schema = $this->compiler->compile($query);

		self::assertTrue($schema->getField('name')->isWritable());
		self::assertSame([], $schema->getField('name')->getSourcePath());
		self::assertSame('users', $schema->getField('name')->getCollectionName());

		self::assertTrue($schema->getField('managerName')->isWritable());
		self::assertSame(['manager'], $schema->getField('managerName')->getSourcePath());
		self::assertSame('users', $schema->getField('managerName')->getCollectionName());
		self::assertSame('name', $schema->getField('managerName')->getFieldName());

		self::assertTrue($schema->getField('id')->isReadOnly());
		self::assertSame([], $schema->getField('id')->getSourcePath());
	}

	public function testNestedDefaultRelationFieldsKeepPrimaryKeyWritable(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name)
			->posts
			->load());

		$schema = $this->compiler->compile($query);
		$posts = $schema->getRelation('posts')->getRelatedSchema();

		self::assertTrue($posts->getField('id')->isWritable());
		self::assertSame([], $posts->getField('id')->getSourcePath());
		self::assertSame('posts', $posts->getField('id')->getCollectionName());
	}

	public function testNestedExplicitRelationFieldsAddPrimaryKeyAsReadOnly(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query
			->select($query->name)
			->posts
			->select('title'));

		$schema = $this->compiler->compile($query);
		$posts = $schema->getRelation('posts')->getRelatedSchema();

		self::assertTrue($posts->getField('title')->isWritable());
		self::assertTrue($posts->getField('id')->isReadOnly());
		self::assertSame([], $posts->getField('title')->getSourcePath());
		self::assertSame([], $posts->getField('id')->getSourcePath());
		self::assertFalse($posts->hasField('user_id'));
	}

	public function testUnchangedSelectionsShareTheirResolvedSchema(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');
		$query = query($users, fn (SelectQuery $query) => $query->select($query->name));

		$first = $this->compiler->compile($query);
		$second = $this->compiler->compile($query);

		self::assertSame($first, $second);
	}

	/**
	 * @param list<string> $sourcePath
	 */
	private function implicitSourceFieldPath(RepresentationSchema $schema, array $sourcePath, string $fieldName): string
	{
		foreach ($schema->getFields(public: false) as $field) {
			if ($field->getFieldName() === $fieldName && $field->getSourcePath() === $sourcePath) {
				return $field->getPath();
			}
		}

		self::fail(sprintf(
			'Expected implicit field "%s" for source path "%s".',
			$fieldName,
			implode('.', $sourcePath),
		));
	}

	/**
	 * @param list<RepresentationSource> $sources
	 * @param list<string> $sourcePath
	 */
	private function sourceAt(array $sources, array $sourcePath): RepresentationSource
	{
		foreach ($sources as $source) {
			if ($source->getPath() === $sourcePath) {
				return $source;
			}
		}

		self::fail(sprintf('Expected representation source for path "%s".', implode('.', $sourcePath)));
	}

	private function makeRegistry(): Registry
	{
		return $this->makeDefinitions()->build();
	}

	private function makeDefinitions(): Definitions
	{
		$definitions = new Definitions();

		$definitions->collection('users')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$definitions->collection('posts')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end()
			->field('user_id', 'int')->end();

		$definitions->collection('comments')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('body', 'string')->end()
			->field('post_id', 'int')->end();

		$users = $definitions->getCollection('users');
		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('user_id');

		$posts = $definitions->getCollection('posts');
		$posts->hasMany('comments', 'comments')->innerKey('id')->outerKey('post_id');

		return $definitions;
	}

	private function makeCompositePrimaryKeyRegistry(): Registry
	{
		$definitions = new Definitions();

		$definitions->collection('memberships')
			->primaryKey('tenant_id', 'user_id')
			->field('tenant_id', 'int')->end()
			->field('user_id', 'int')->end()
			->field('role', 'string')->end();

		return $definitions->build();
	}

	private function makeRegistryWithProfile(): Registry
	{
		$definitions = $this->makeDefinitions();

		$definitions->collection('profiles')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('label', 'string')->end()
			->field('user_id', 'int')->end();

		$users = $definitions->getCollection('users');
		$users->hasOne('profile', 'profiles')->innerKey('id')->outerKey('user_id');

		return $definitions->build();
	}

	private function makeRegistryWithManager(): Registry
	{
		$definitions = $this->makeDefinitions();

		$users = $definitions->getCollection('users');
		$users->field('manager_id', 'int')->end();
		$users->belongsTo('manager', 'users')->innerKey('manager_id')->outerKey('id');

		return $definitions->build();
	}

	private function makeRegistryWithCompany(): Registry
	{
		return $this->makeDefinitionsWithCompany()->build();
	}

	public function testGroupedDescendantAndLiteralDottedSelectionConflictInBothOrders(): void
	{
		$registry = $this->makeRegistry();
		$users = $registry->getCollection('users');

		// Duplicate top-level flat selection continues to deduplicate cleanly.
		$dedup = query($users, static fn (SelectQuery $query) => $query->select($query->all(), $query->name));
		$dedupSchema = $this->compiler->compile($dedup);
		self::assertTrue($dedupSchema->hasField('name'));

		foreach ([true, false] as $groupedFirst) {
			$query = query($users, static function (SelectQuery $query) use ($groupedFirst): void {
				$grouped = new ObjectSelection('details', 'name');
				$literal = AliasedExpression::label($query->name, 'details.name');
				$query->select(...($groupedFirst ? [$grouped, $literal] : [$literal, $grouped]));
			});

			try {
				$this->compiler->compile($query);
				self::fail('Expected grouped/literal dotted conflict to throw InvalidSchemaException.');
			} catch (InvalidSchemaException $error) {
				self::assertStringContainsString('details.name', $error->getMessage());
			}
		}

		$definitions = new Definitions();
		$dotted = $definitions->collection('dotted_users')->primaryKey('id');
		$dotted->field('id', 'int')->end();
		$dotted->field('details.name', 'string')->end();
		$dottedUsers = $definitions->build()->getCollection('dotted_users');

		foreach ([true, false] as $groupedFirst) {
			$query = query($dottedUsers, static function (SelectQuery $query) use ($groupedFirst): void {
				$grouped = $query->field('details.name')->as('details.name');
				$literal = $query->field('details.name');
				$query->select(...($groupedFirst ? [$grouped, $literal] : [$literal, $grouped]));
			});

			try {
				$this->compiler->compile($query);
				self::fail('Expected grouped/literal dotted field conflict to throw InvalidSchemaException.');
			} catch (InvalidSchemaException $error) {
				self::assertStringContainsString('details.name', $error->getMessage());
			}
		}
	}

	private function makeDefinitionsWithCompany(): Definitions
	{
		$definitions = $this->makeDefinitions();

		$definitions->collection('companies')
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('name', 'string')->end();

		$users = $definitions->getCollection('users');
		$users->field('company_id', 'int')->end();
		$users->belongsTo('company', 'companies')->innerKey('company_id')->outerKey('id');

		return $definitions;
	}
}
