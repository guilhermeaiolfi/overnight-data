<?php

declare(strict_types=1);

namespace Tests\ON\Data\Query\Schema;

use ON\Data\Database\Query\SelectTranslator;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\Attribute\Hidden;
use ON\Data\Mapper\Attribute\MapCollection;
use ON\Data\Mapper\Attribute\MapFrom;
use ON\Data\Mapper\Attribute\MapTo;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\Metadata\ListItemTypeExtractorInterface;
use ON\Data\Mapper\Metadata\MapCollectionAttributeExtractor;
use ON\Data\Mapper\Metadata\PhpDocListItemTypeExtractor;
use ON\Data\Query\Exception\ObjectExportException;
use function ON\Data\Query\query;
use ON\Data\Query\Schema\ClassRepresentationSchemaCompiler;
use ON\Data\Record\RelationCoverage;
use ON\Data\Schema\Exception\InvalidSchemaException;
use ON\Data\Schema\FieldNode;
use ON\Data\Schema\RepresentationFieldRole;
use ON\Data\Schema\ValueNodeInterface;
use ON\Database\Database;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use stdClass;

final class DtoDrivenQueryProjectionTest extends TestCase
{
	public function testCompilerReturnsNullForStdClassAndPrivateOnlyClasses(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$compiler = new ClassRepresentationSchemaCompiler();

		self::assertNull($compiler->compile($users, stdClass::class));
		self::assertNull($compiler->compile($users, DtoPrivateOnlyUser::class));
	}

	public function testCompilerDerivesFieldsFlatPathsNestedRelationsAndImplicitKeys(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$schema = (new ClassRepresentationSchemaCompiler())->compile($users, DtoUserCard::class);

		self::assertNotNull($schema);
		self::assertSame(
			['id', 'name', 'companyName', 'countryCode'],
			array_keys(array_filter($schema->getNodes(), static fn ($node): bool => $node instanceof ValueNodeInterface)),
		);
		self::assertSame(
			['company.id', 'company.country.id'],
			array_map(static fn (FieldNode $f): string => $f->getPath(), $schema->getFields(RepresentationFieldRole::Implicit)),
		);

		$companyName = $schema->getField('companyName');
		self::assertSame('companies', $companyName->getCollectionName());
		self::assertSame('name', $companyName->getFieldName());
		self::assertSame(['company'], $companyName->getSourcePath());

		$countryCode = $schema->getField('countryCode');
		self::assertSame('countries', $countryCode->getCollectionName());
		self::assertSame('code', $countryCode->getFieldName());
		self::assertSame(['company', 'country'], $countryCode->getSourcePath());

		self::assertTrue($schema->hasRelation('posts'));
		$postsRelation = $schema->getRelation('posts');
		self::assertFalse($postsRelation->requiresQueryConstraints());
		self::assertSame(['id', 'title', 'authorName'], array_keys($postsRelation->getRelatedSchema()->getNodes()));
		self::assertSame(
			['author.id'],
			array_map(static fn (FieldNode $f): string => $f->getPath(), $postsRelation->getRelatedSchema()->getFields(RepresentationFieldRole::Implicit)),
		);

		self::assertFalse($schema->hasPath('internalTag'));
		self::assertFalse($schema->hasPath('selected'));
	}

	public function testDtoCompilerSealsEveryLevelIncludingUntypedRelations(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$schema = (new ClassRepresentationSchemaCompiler())->compile($users, DtoUserWithRawPosts::class);
		foreach ([$schema, $schema->getRelation('posts')->getRelatedSchema()] as $level) {
			try {
				$level->markReadOnly();
				self::fail('A compiled projection should be immutable.');
			} catch (InvalidSchemaException $e) {
				self::assertStringContainsString('immutable', $e->getMessage());
			}
		}
	}

	public function testCompilerSupportsUntypedRelationDefaultVisibleFields(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$schema = (new ClassRepresentationSchemaCompiler())->compile($users, DtoUserWithRawPosts::class);

		self::assertNotNull($schema);
		self::assertSame(
			['id'],
			array_keys(array_filter($schema->getNodes(), static fn ($node): bool => $node instanceof ValueNodeInterface)),
		);
		self::assertSame(
			['id', 'userId', 'title', 'published'],
			array_keys($schema->getRelation('posts')->getRelatedSchema()->getNodes()),
		);
	}

	public function testCompilerRejectsRequiredUnmappedProperty(): void
	{
		$users = $this->makeRegistry()->getCollection('users');

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage("does not match any field or relation on collection 'users'");

		(new ClassRepresentationSchemaCompiler())->compile($users, DtoTypoUser::class);
	}

	public function testCompilerRejectsInvalidExplicitMapFromEvenWithDefault(): void
	{
		$users = $this->makeRegistry()->getCollection('users');

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage("references unknown field 'missingField' on collection 'companies'");

		(new ClassRepresentationSchemaCompiler())->compile($users, DtoInvalidMapFromUser::class);
	}

	public function testCompilerRejectsAliasedRelationProperty(): void
	{
		$users = $this->makeRegistry()->getCollection('users');

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage("cannot alias relation 'posts' as 'articles'");

		(new ClassRepresentationSchemaCompiler())->compile($users, DtoAliasedRelationUser::class);
	}

	public function testCompilerRejectsCyclicDtoRelations(): void
	{
		$users = $this->makeRegistry()->getCollection('users');

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage('Cyclic DTO relation projection detected');

		(new ClassRepresentationSchemaCompiler())->compile($users, DtoCyclicUser::class);
	}

	public function testCompilerRejectsDtoWithNoMatchingProperties(): void
	{
		$users = $this->makeRegistry()->getCollection('users');

		$this->expectException(InvalidSchemaException::class);
		$this->expectExceptionMessage("has no properties matching any field or relation on collection 'users'");

		(new ClassRepresentationSchemaCompiler())->compile($users, DtoOnlyDefaultedExtra::class);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testToDtoSelectsOnlyDtoColumnsAndStaysOnFastPathForOwnScalars(): void
	{
		$users = $this->makeRegistry()->getCollection('users');
		$query = query($users)->to(DtoUserSummary::class);

		self::assertFalse($query->needsRowAssemble());

		[$builder] = (new SelectTranslator(Database::sqliteMemory(), ConversionGateway::createDefault()))->translate($query);
		$sql = $builder->toSql()->sql();

		self::assertStringContainsString('"id"', $sql);
		self::assertStringContainsString('"name"', $sql);
		self::assertStringNotContainsString('"bio"', $sql);
		self::assertStringNotContainsString('"email"', $sql);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testToDtoHydratesFlatsAndNestedRelationsEndToEnd(): void
	{
		$database = $this->makeSqliteDatabase();
		$runtime = SqlRuntimeFactory::fromDatabase($database);
		$users = $this->makeRegistry()->getCollection('users');

		$query = $runtime->query($users);
		$cards = $query
			->to(DtoUserCard::class)
			->orderBy($query->id->asc())
			->fetchAll();

		self::assertCount(2, $cards);
		self::assertInstanceOf(DtoUserCard::class, $cards[0]);
		self::assertSame(1, $cards[0]->id);
		self::assertSame('Ada', $cards[0]->name);
		self::assertSame('Analytical Inc', $cards[0]->companyName);
		self::assertSame('UK', $cards[0]->countryCode);
		self::assertSame('local', $cards[0]->internalTag);
		self::assertFalse($cards[0]->selected);

		self::assertCount(2, $cards[0]->posts);
		self::assertInstanceOf(DtoPostRow::class, $cards[0]->posts[0]);
		self::assertSame(10, $cards[0]->posts[0]->id);
		self::assertSame('Engine', $cards[0]->posts[0]->title);
		self::assertSame('Ada', $cards[0]->posts[0]->authorName);

		self::assertInstanceOf(DtoUserCard::class, $cards[1]);
		self::assertSame(2, $cards[1]->id);
		self::assertNull($cards[1]->companyName);
		self::assertNull($cards[1]->countryCode);
		self::assertCount(1, $cards[1]->posts);
		self::assertSame('Compiler', $cards[1]->posts[0]->title);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testMapCollectionProjectsAndHydratesRelationWithoutDocblocks(): void
	{
		$database = $this->makeSqliteDatabase();
		$runtime = SqlRuntimeFactory::fromDatabase($database);
		$definitions = $this->makeDefinitions();
		$definitions->getCollection('posts')?->hasMany('authors', 'users')->innerKey('userId')->outerKey('id');
		$posts = $definitions->build()->getCollection('posts');
		$query = $runtime->query($posts);
		$rows = $query->to(DtoPostWithAuthors::class)->orderBy($query->id->asc())->fetchAll();

		self::assertSame(['id', 'name'], array_keys($query->getRepresentationSchema()->getRelation('authors')->getRelatedSchema()->getNodes()));
		self::assertCount(3, $rows);
		self::assertInstanceOf(DtoPostWithAuthors::class, $rows[0]);
		self::assertCount(1, $rows[0]->authors);
		self::assertInstanceOf(DtoUserSummary::class, $rows[0]->authors[0]);
		self::assertSame('Ada', $rows[0]->authors[0]->name);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testCollectionItemTypeProjectsAndHydratesAnArrayInAStdClassUnion(): void
	{
		$database = $this->makeSqliteDatabase();
		$runtime = SqlRuntimeFactory::fromDatabase($database);
		$definitions = $this->makeDefinitions();
		$definitions->getCollection('posts')?->hasMany('authors', 'users')->innerKey('userId')->outerKey('id');
		$posts = $definitions->build()->getCollection('posts');
		$query = $runtime->query($posts)->to(DtoPostWithUnionAuthors::class);

		self::assertSame(['id', 'name'], array_keys($query->getRepresentationSchema()->getRelation('authors')->getRelatedSchema()->getNodes()));
		$post = $query->fetchOne(10);
		self::assertInstanceOf(DtoPostWithUnionAuthors::class, $post);
		self::assertIsArray($post->authors);
		self::assertInstanceOf(DtoUserSummary::class, $post->authors[0]);
		self::assertSame('Ada', $post->authors[0]->name);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testGatewayExtractorSuppliesItemTypeForBothProjectionAndHydration(): void
	{
		$database = $this->makeSqliteDatabase();
		$users = $this->makeRegistry()->getCollection('users');
		$extractor = $this->createMock(ListItemTypeExtractorInterface::class);
		$extractor->expects(self::exactly(2))->method('extract')->willReturnCallback(
			static fn (ReflectionProperty $property): ?string => $property->getName() === 'posts' ? DtoPostRow::class : null,
		);
		$gateway = ConversionGateway::createDefault(listItemTypeExtractors: [$extractor]);
		$runtime = SqlRuntimeFactory::fromDatabase($database, gateway: $gateway);
		$query = $runtime->query($users)->to(DtoUserWithUntypedPosts::class);

		self::assertSame(['id', 'title', 'authorName'], array_keys($query->getRepresentationSchema()->getRelation('posts')->getRelatedSchema()->getNodes()));
		$user = $query->fetchOne(1);
		self::assertInstanceOf(DtoUserWithUntypedPosts::class, $user);
		self::assertInstanceOf(DtoPostRow::class, $user->posts[0]);
		self::assertSame('Ada', $user->posts[0]->authorName);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testPhpDocRelationListRequiresOptInExtractor(): void
	{
		$database = $this->makeSqliteDatabase();
		$runtime = SqlRuntimeFactory::fromDatabase($database);
		$users = $this->makeRegistry()->getCollection('users');

		$defaultQuery = $runtime->query($users)->to(DtoUserWithPhpDocPosts::class);
		self::assertSame(
			['id', 'userId', 'title', 'published'],
			array_keys($defaultQuery->getRepresentationSchema()->getRelation('posts')->getRelatedSchema()->getNodes()),
		);
		$defaultUser = $defaultQuery->fetchOne(1);
		self::assertInstanceOf(DtoUserWithPhpDocPosts::class, $defaultUser);
		self::assertIsArray($defaultUser->posts[0]);

		$optInGateway = ConversionGateway::createDefault(listItemTypeExtractors: [
			new MapCollectionAttributeExtractor(),
			new PhpDocListItemTypeExtractor(),
		]);
		$optInDatabase = SqlRuntimeFactory::fromDatabase($database, gateway: $optInGateway);
		$optInQuery = $optInDatabase->query($users)->to(DtoUserWithPhpDocPosts::class);
		self::assertSame(
			['id', 'title', 'authorName'],
			array_keys($optInQuery->getRepresentationSchema()->getRelation('posts')->getRelatedSchema()->getNodes()),
		);
		$optInUser = $optInQuery->fetchOne(1);
		self::assertInstanceOf(DtoUserWithPhpDocPosts::class, $optInUser);
		self::assertInstanceOf(DtoPostRow::class, $optInUser->posts[0]);
		self::assertSame('Ada', $optInUser->posts[0]->authorName);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testToDtoSupportsWritableRootFlatAndNestedUpdates(): void
	{
		$database = $this->makeSqliteDatabase();
		$runtime = SqlRuntimeFactory::fromDatabase($database);
		$users = $this->makeRegistry()->getCollection('users');
		$session = $runtime->session();

		$card = $runtime->query($users)
			->to(DtoUserCard::class)
			->writable($session)
			->fetchOne(1);

		self::assertInstanceOf(DtoUserCard::class, $card);

		$card->name = 'Ada Lovelace';
		$card->companyName = 'Babbage Labs';
		$card->countryCode = 'GB';
		$card->posts[0]->title = 'Analytical Notes';
		$card->internalTag = 'changed-locally';
		$card->selected = true;

		$session->update($card);
		$session->flush();

		self::assertSame(
			['name' => 'Ada Lovelace', 'bio' => 'Original bio'],
			$database->connection()->fetchOne('SELECT name, bio FROM users WHERE id = 1'),
		);
		self::assertSame(
			['name' => 'Babbage Labs'],
			$database->connection()->fetchOne('SELECT name FROM companies WHERE id = 100'),
		);
		self::assertSame(
			['code' => 'GB'],
			$database->connection()->fetchOne('SELECT code FROM countries WHERE id = 1000'),
		);
		self::assertSame(
			['title' => 'Analytical Notes'],
			$database->connection()->fetchOne('SELECT title FROM posts WHERE id = 10'),
		);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testToDtoSupportsNullableToOneNestedDtoAndReadonlyConstructorPromotion(): void
	{
		$database = $this->makeSqliteDatabase();
		$runtime = SqlRuntimeFactory::fromDatabase($database);
		$users = $this->makeRegistry()->getCollection('users');
		$session = $runtime->session();

		$query = $runtime->query($users);
		$cards = $query
			->to(DtoReadonlyPromotedUser::class)
			->orderBy($query->id->asc())
			->fetchAll();

		self::assertCount(2, $cards);
		self::assertInstanceOf(DtoReadonlyPromotedUser::class, $cards[0]);
		self::assertSame(1, $cards[0]->id);
		self::assertSame('Analytical Inc', $cards[0]->companyName);
		self::assertInstanceOf(DtoCompanyCard::class, $cards[0]->company);
		self::assertSame('Analytical Inc', $cards[0]->company->name);
		self::assertCount(2, $cards[0]->posts);
		self::assertInstanceOf(DtoPostRow::class, $cards[0]->posts[0]);
		self::assertSame('default-note', $cards[0]->note);

		self::assertNull($cards[1]->company);
		self::assertNull($cards[1]->companyName);

		$this->expectException(ObjectExportException::class);
		$this->expectExceptionMessage('Writable query export does not support readonly classes or readonly public properties');

		$runtime->query($users)
			->to(DtoReadonlyPromotedUser::class)
			->writable($session);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testRelationConstraintsAfterToDtoRefineDerivedRelation(): void
	{
		$database = $this->makeSqliteDatabase();
		$runtime = SqlRuntimeFactory::fromDatabase($database);
		$users = $this->makeRegistry()->getCollection('users');

		$query = $runtime->query($users)->to(DtoUserCard::class);
		$query->posts->where($query->posts->published->eq(true));

		$card = $query->fetchOne(1);

		self::assertInstanceOf(DtoUserCard::class, $card);
		self::assertCount(1, $card->posts);
		self::assertSame('Engine', $card->posts[0]->title);
		self::assertSame(RelationCoverage::Partial, $query->posts->getCoverage());
	}

	public function testDirectSelectionsAlongsideTheDefaultPreventDtoInference(): void
	{
		$query = query($this->makeRegistry()->getCollection('users'));
		$query->getSelections()->add($query->name->as('display'));
		$query->to(DtoUserSummary::class);
		self::assertTrue($query->getRepresentationSchema()->hasField('display'));
		self::assertTrue($query->getRepresentationSchema()->hasField('email'));
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testExplicitSelectTakesPrecedenceOverToDtoProjection(): void
	{
		$database = $this->makeSqliteDatabase();
		$runtime = SqlRuntimeFactory::fromDatabase($database);
		$users = $this->makeRegistry()->getCollection('users');

		$query = $runtime->query($users);
		$user = $query
			->select($query->id, $query->name)
			->to(DtoUserWithOptionalCompany::class)
			->fetchOne(1);

		self::assertInstanceOf(DtoUserWithOptionalCompany::class, $user);
		self::assertSame(1, $user->id);
		self::assertSame('Ada', $user->name);
		self::assertNull($user->company);
		self::assertFalse($query->hasSelectedRelations());
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testSymmetricMapFromAndMapToRoundTrip(): void
	{
		$database = $this->makeSqliteDatabase();
		$connection = $database->connection();
		$connection->execute('CREATE TABLE user_updates (name TEXT NOT NULL)');
		$connection->execute(
			'CREATE TRIGGER log_user_update AFTER UPDATE ON users '
			. 'BEGIN INSERT INTO user_updates (name) VALUES (NEW.name); END',
		);
		$runtime = SqlRuntimeFactory::fromDatabase($database);
		$users = $this->makeRegistry()->getCollection('users');
		$session = $runtime->session();

		$query = $runtime->query($users)
			->to(DtoSymmetricRenamedUser::class)
			->writable($session);
		$user = $query->fetchOne(1);
		$otherView = $query->fetchOne(1);

		self::assertInstanceOf(DtoSymmetricRenamedUser::class, $user);
		self::assertInstanceOf(DtoSymmetricRenamedUser::class, $otherView);
		self::assertNotSame($user, $otherView);
		self::assertSame(1, $user->id);
		self::assertSame('Ada', $user->displayName);
		self::assertSame(100, $user->employerId);

		$user->displayName = 'Augusta Ada';
		$user->employerId = null;
		$session->update($user);
		$session->flush();

		self::assertSame(
			['name' => 'Augusta Ada'],
			$connection->fetchOne('SELECT name FROM users WHERE id = 1'),
		);
		self::assertSame('Augusta Ada', $otherView->displayName);
		self::assertSame(
			['company_id' => null],
			$connection->fetchOne('SELECT company_id FROM users WHERE id = 1'),
		);
		self::assertNull($otherView->employerId);

		$otherView->displayName = 'Ada Lovelace';
		$session->update($otherView);
		$session->flush();

		self::assertSame(
			['name' => 'Ada Lovelace'],
			$connection->fetchOne('SELECT name FROM users WHERE id = 1'),
		);
		self::assertSame('Ada Lovelace', $user->displayName);

		$session->flush();

		self::assertSame(
			[['name' => 'Augusta Ada'], ['name' => 'Ada Lovelace']],
			$connection->fetchAll('SELECT name FROM user_updates ORDER BY rowid'),
		);
	}

	#[RequiresPhpExtension('pdo_sqlite')]
	public function testScalarDtoSupportsIterateCountAndProjectionForManualSessionUpdate(): void
	{
		$database = $this->makeSqliteDatabase();
		$runtime = SqlRuntimeFactory::fromDatabase($database);
		$users = $this->makeRegistry()->getCollection('users');
		$session = $runtime->session();

		$query = $runtime->query($users)->to(DtoUserSummary::class);
		self::assertSame(2, $query->count());

		$iterated = iterator_to_array($query->orderBy($query->id->asc())->iterate(), false);
		self::assertCount(2, $iterated);
		self::assertInstanceOf(DtoUserSummary::class, $iterated[0]);
		self::assertSame('Ada', $iterated[0]->name);

		$schema = $query->getRepresentationSchema();
		self::assertSame(['id', 'name'], array_keys($schema->getNodes()));
		self::assertSame(RepresentationFieldRole::Public, $schema->getField('id')->getRole());

		$patch = new DtoUserSummary();
		$patch->id = 2;
		$patch->name = 'Grace Hopper';
		$session->update($patch, $schema);
		$session->flush();

		self::assertSame(
			['name' => 'Grace Hopper'],
			$database->connection()->fetchOne('SELECT name FROM users WHERE id = 2'),
		);
	}

	private function makeRegistry(): Registry
	{
		return $this->makeDefinitions()->build();
	}

	private function makeDefinitions(): Definitions
	{
		$definitions = new Definitions();

		$countries = $definitions->collection('countries');
		$countries->primaryKey('id');
		$countries->field('id', 'int')->end();
		$countries->field('code', 'string')->end();

		$companies = $definitions->collection('companies');
		$companies->primaryKey('id');
		$companies->field('id', 'int')->end();
		$companies->field('name', 'string')->end();
		$companies->field('countryId', 'int')->column('country_id')->nullable(true)->end();
		$companies->belongsTo('country', 'countries')->innerKey('countryId')->outerKey('id');

		$users = $definitions->collection('users');
		$users->primaryKey('id');
		$users->field('id', 'int')->end();
		$users->field('name', 'string')->end();
		$users->field('email', 'string')->end();
		$users->field('bio', 'string')->nullable(true)->end();
		$users->field('companyId', 'int')->column('company_id')->nullable(true)->end();
		$users->belongsTo('company', 'companies')->innerKey('companyId')->outerKey('id');

		$posts = $definitions->collection('posts');
		$posts->primaryKey('id');
		$posts->field('id', 'int')->end();
		$posts->field('userId', 'int')->column('user_id')->end();
		$posts->field('title', 'string')->end();
		$posts->field('published', 'bool')->end();

		$users->hasMany('posts', 'posts')->innerKey('id')->outerKey('userId');
		$posts->belongsTo('author', 'users')->innerKey('userId')->outerKey('id');

		return $definitions;
	}

	private function makeSqliteDatabase(): Database
	{
		$database = Database::sqliteMemory();
		$connection = $database->connection();
		$connection->execute('CREATE TABLE countries (id INTEGER PRIMARY KEY, code TEXT NOT NULL)');
		$connection->execute('CREATE TABLE companies (id INTEGER PRIMARY KEY, name TEXT NOT NULL, country_id INTEGER NULL)');
		$connection->execute('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT NOT NULL, email TEXT NOT NULL, bio TEXT NULL, company_id INTEGER NULL)');
		$connection->execute('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER NOT NULL, title TEXT NOT NULL, published INTEGER NOT NULL)');

		$connection->execute("INSERT INTO countries (id, code) VALUES (1000, 'UK')");
		$connection->execute("INSERT INTO companies (id, name, country_id) VALUES (100, 'Analytical Inc', 1000)");
		$connection->execute("INSERT INTO users (id, name, email, bio, company_id) VALUES (1, 'Ada', 'ada@example.test', 'Original bio', 100), (2, 'Grace', 'grace@example.test', 'Navy bio', NULL)");
		$connection->execute("INSERT INTO posts (id, user_id, title, published) VALUES (10, 1, 'Engine', 1), (11, 1, 'Draft', 0), (12, 2, 'Compiler', 1)");

		return $database;
	}
}

final class DtoUserSummary
{
	public int $id;

	public string $name;
}

final class DtoCompanyCard
{
	public int $id;

	public string $name;
}

final class DtoPostRow
{
	public int $id;

	public string $title;

	#[MapFrom('author.name')]
	public string $authorName;
}

final readonly class DtoPostWithAuthors
{
	public function __construct(
		public int $id,
		#[MapCollection(DtoUserSummary::class)]
		public array $authors,
	) {
	}
}

final readonly class DtoPostWithUnionAuthors
{
	public function __construct(
		public int $id,
		#[MapCollection(DtoUserSummary::class)]
		public array|stdClass $authors,
	) {
	}
}

final class DtoUserCard
{
	public int $id;

	public string $name;

	#[MapFrom('company.name')]
	public ?string $companyName = null;

	#[MapFrom('company.country.code')]
	public ?string $countryCode = null;

	#[MapCollection(DtoPostRow::class)]
	public array $posts = [];

	#[Hidden]
	public string $internalTag = 'local';

	public bool $selected = false;
}

final readonly class DtoReadonlyPromotedUser
{
	public function __construct(
		public int $id,
		public string $name,
		#[MapFrom('company.name')]
		public ?string $companyName,
		public ?DtoCompanyCard $company,
		#[MapCollection(DtoPostRow::class)]
		public array $posts,
		public string $note = 'default-note',
	) {
	}
}

final class DtoUserWithOptionalCompany
{
	public int $id;

	public string $name;

	public ?DtoCompanyCard $company = null;
}

final class DtoUserWithRawPosts
{
	public int $id;

	#[MapCollection(stdClass::class)]
	public array $posts = [];
}

final class DtoUserWithPhpDocPosts
{
	public int $id;

	/** @var list<DtoPostRow> */
	public array $posts = [];
}

final class DtoUserWithUntypedPosts
{
	public int $id;

	public array $posts = [];
}

final class DtoSymmetricRenamedUser
{
	public int $id;

	public function __construct(
		#[MapFrom('name'), MapTo('name')]
		public string $displayName,
	) {
	}

	#[MapFrom('companyId')]
	#[MapTo('companyId')]
	public ?int $employerId;
}

final class DtoPrivateOnlyUser
{
	public function __construct(
		private int $id,
		private string $name,
	) {
	}

	public function getId(): int
	{
		return $this->id;
	}

	public function getName(): string
	{
		return $this->name;
	}
}

final class DtoTypoUser
{
	public int $id;

	public string $nmae;
}

final class DtoInvalidMapFromUser
{
	public int $id;

	#[MapFrom('company.missingField')]
	public ?string $companyName = null;
}

final class DtoAliasedRelationUser
{
	public int $id;

	#[MapCollection(DtoPostRow::class)]
	#[MapFrom('posts')]
	public array $articles = [];
}

final class DtoCyclicUser
{
	public int $id;

	#[MapCollection(DtoCyclicPost::class)]
	public array $posts = [];
}

final class DtoCyclicPost
{
	public int $id;

	public DtoCyclicUser $author;
}

final class DtoOnlyDefaultedExtra
{
	public string $unrelated = 'x';
}
