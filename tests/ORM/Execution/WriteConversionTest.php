<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use DateTimeImmutable;
use ON\Data\Database\DatabaseRepresentation;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Field\Generator\GenerationContext;
use ON\Data\Definition\Field\Generator\When;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\FieldTypeCodecInterface;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Representation\StorageRepresentation;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\Operation\OperationContext;
use ON\Data\ORM\Behavior\DependentFieldGeneratorInterface;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\RelationHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
use ON\Data\ORM\Write\RelationLink;
use ON\Data\ORM\Write\RelationMutationInterface;
use ON\Data\ORM\Write\RelationReplace;
use ON\Data\Policy\AbstractPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use ON\Data\Query\Scope\ScopeSet;
use ON\Data\Query\SelectQuery;
use ON\Database\Database;
use PDO;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Fixture\ContractDto;
use Tests\ON\Data\Fixture\PrependingContractWriter;
use Tests\ON\Data\Fixture\UserContract;
use UnexpectedValueException;

#[RequiresPhpExtension('pdo_sqlite')]
final class WriteConversionTest extends TestCase
{
	public function testInsertAndUpdateKeepDatabaseScalarsThroughReadback(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$database = Database::fromPdo($pdo);
		$pdo->exec("CREATE TABLE articles (
			id INTEGER PRIMARY KEY, published_at TEXT, metadata TEXT,
			created_at TEXT DEFAULT '2026-08-17 12:30:00'
		)");
		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->primaryKey('id');
		$articles->field('id', 'int');
		$articles->field('publishedAt', 'datetime')->column('published_at');
		$articles->field('meta', 'json')->column('metadata');
		$articles->field('createdAt', 'datetime')->column('created_at');
		$registry = $definitions->build();
		$articles = $registry->getCollection('articles');
		$session = new Session($database, $registry);
		$session->on(CommandHook::Enrich, static function (Command $command): void {
			$command->returning->add('createdAt');
		});
		$outcomes = [];
		$session->on(ReportHook::Committed, static function (array $committed) use (&$outcomes): void {
			array_push($outcomes, ...$committed);
		});

		$firstDate = new DateTimeImmutable('2026-06-18 13:45:12');
		$firstMeta = ['tags' => ['php']];
		$session->create(['id' => 1, 'publishedAt' => $firstDate, 'meta' => $firstMeta], $articles);
		self::assertTrue($session->flush());
		self::assertSame(
			['published_at' => '2026-06-18 13:45:12', 'metadata' => '{"tags":["php"]}'],
			$database->fetchOne('SELECT published_at, metadata FROM articles WHERE id = 1')
		);
		$record = $session->recordStore->find($articles->getKey(['id' => 1]));
		self::assertNotNull($record);
		self::assertSame('2026-06-18 13:45:12', $record->get('publishedAt'));
		self::assertSame('{"tags":["php"]}', $record->get('meta'));
		self::assertSame('2026-08-17 12:30:00', $record->get('createdAt'));
		self::assertInstanceOf(Outcome::class, $outcomes[0]);
		self::assertSame('2026-06-18 13:45:12', $outcomes[0]->getRows()[0]['publishedAt']);
		self::assertSame('{"tags":["php"]}', $outcomes[0]->getRows()[0]['meta']);
		self::assertSame($record->get('createdAt'), $outcomes[0]->getRows()[0]['createdAt']);

		$projection = $session->query($articles)->to(ArticleProjection::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(ArticleProjection::class, $projection);
		self::assertEquals($firstDate, $projection->publishedAt);
		self::assertSame($firstMeta, $projection->meta);
		self::assertEquals(new DateTimeImmutable('2026-08-17 12:30:00'), $projection->createdAt);

		$nextDate = new DateTimeImmutable('2026-07-15 09:30:00');
		$nextMeta = ['tags' => ['sqlite']];
		$session->on(CommandHook::BeforeExecute, static function (Command $command): void {
			self::assertSame('2026-07-15 09:30:00', $command->values->getAll()['publishedAt']);
			self::assertSame('{"tags":["sqlite"]}', $command->values->getAll()['meta']);
		});
		$projection->publishedAt = $nextDate;
		$projection->meta = $nextMeta;
		self::assertTrue($session->flush());
		self::assertSame(
			['published_at' => '2026-07-15 09:30:00', 'metadata' => '{"tags":["sqlite"]}'],
			$database->fetchOne('SELECT published_at, metadata FROM articles WHERE id = 1')
		);
		self::assertSame('2026-07-15 09:30:00', $session->recordStore->getCurrent($record)->get('publishedAt'));
		self::assertSame('{"tags":["sqlite"]}', $session->recordStore->getCurrent($record)->get('meta'));
		self::assertInstanceOf(Outcome::class, $outcomes[1]);
		self::assertSame('2026-08-17 12:30:00', $outcomes[1]->getRows()[0]['createdAt']);

		$writes = $database->fetchOne('SELECT total_changes() AS writes');
		self::assertTrue($session->flush());
		self::assertSame($writes, $database->fetchOne('SELECT total_changes() AS writes'));
		self::assertCount(2, $outcomes);
	}

	public function testDatabaseGeneratedValueIsAvailableToACommandReference(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$database = Database::fromPdo($pdo);
		$pdo->exec("CREATE TABLE articles (id INTEGER PRIMARY KEY, published_at TEXT DEFAULT '2026-08-17 12:30:00')");
		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->primaryKey('id');
		$articles->field('id', 'int');
		$articles->field('publishedAt', 'datetime')->column('published_at');
		$registry = $definitions->build();
		$articles = $registry->getCollection('articles');
		$session = new Session($database, $registry);
		$session->on(CommandHook::Enrich, static function (Command $command): void {
			$command->returning->add('publishedAt');
		});
		$original = $session->create(['id' => 1], $articles);
		$copy = $session->create(['id' => 2, 'publishedAt' => $original->getInternalRecord()->ref('publishedAt')], $articles);

		self::assertTrue($session->flush());
		self::assertSame('2026-08-17 12:30:00', $original->getInternalRecord()->get('publishedAt'));
		self::assertEquals($original->getInternalRecord()->get('publishedAt'), $copy->getInternalRecord()->get('publishedAt'));
		self::assertSame(
			['published_at' => '2026-08-17 12:30:00'],
			$database->fetchOne('SELECT published_at FROM articles WHERE id = 2')
		);
	}

	public function testTriggerChangedDateIsDecodedAndPublished(): void
	{
		$database = Database::sqliteMemory();
		$database->sql("CREATE TABLE articles (id INTEGER PRIMARY KEY, published_at TEXT)");
		$database->sql("INSERT INTO articles VALUES (1, '2026-06-18 00:00:00')");
		$database->sql("CREATE TRIGGER normalize_date AFTER UPDATE ON articles
			BEGIN UPDATE articles SET published_at = date(NEW.published_at) || ' 00:00:00' WHERE id = NEW.id; END");
		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->primaryKey('id');
		$articles->field('id', 'int');
		$articles->field('publishedAt', 'datetime')->column('published_at');
		$registry = $definitions->build();
		$articles = $registry->getCollection('articles');
		$session = new Session($database, $registry);
		$date = new DateTimeImmutable('2026-07-15 09:30:00');

		$session->update(['publishedAt' => $date], $articles)->identity(1);
		self::assertTrue($session->flush());
		self::assertEquals(
			'2026-07-15 00:00:00',
			$session->recordStore->find($articles->getKey(['id' => 1]))?->get('publishedAt'),
		);
	}

	public function testSessionGatewayIsSharedByWritesReadsBulkFiltersAndScope(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$database = Database::fromPdo($pdo);
		$pdo->exec('CREATE TABLE articles (article_key TEXT PRIMARY KEY, group_name TEXT, stored_title TEXT)');
		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->primaryKey('id');
		$articles->field('id', 'articleCode')->column('article_key');
		$articles->field('group', 'articleCode')->column('group_name');
		$articles->field('title', 'articleCode')->column('stored_title');
		$registry = $definitions->build();
		$articles = $registry->getCollection('articles');
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(ArticleCodeFieldType::class);
		$gateway->getMapperManager()->prepend(PrependingContractWriter::class);
		$scope = new Scope('group', static fn (SelectQuery $query) => $query->field('group')->eq('EDITORIAL'), required: true);
		$session = new Session($database, $registry, scopeContext: new ScopeContext(ScopeSet::empty()->with($articles, $scope)), gateway: $gateway);
		$session->create(['id' => 'a1', 'group' => 'EDITORIAL', 'title' => 'DRAFT'], $articles);
		self::assertTrue($session->flush());

		$query = $session->query($articles);
		$dto = $query->select($query->field('title')->as('specialized'))->to(UserContract::class)->fetchOne('a1');
		self::assertInstanceOf(ContractDto::class, $dto);
		self::assertSame('DRAFT', $dto->specialized);

		$projection = $session->query($articles)->to(stdClass::class)->writable($session)->fetchOne('a1');
		self::assertInstanceOf(stdClass::class, $projection);
		self::assertSame('DRAFT', $projection->title);
		$representation = $session->representations->getRepresentation($projection);
		$key = $representation->getRootRecord()->getKey();
		self::assertSame('db:a1', $key->getValue());
		self::assertSame('db:DRAFT', $session->recordStore->find($key)->get('title'));
		self::assertSame('a1', $representation->get('id'));
		self::assertSame('a1', $session->query($articles)->fetchOne($key)['id']);
		self::assertSame($key, $session->identify($articles, 'a1')->getKey());
		$filter = $session->query($articles);
		$filter->where($filter->field('title')->eq('DRAFT'));
		$session->bulk($filter)->update(['title' => 'PUBLISHED']);
		self::assertTrue($session->flush());
		self::assertSame('PUBLISHED', $projection->title);
		$projection->title = 'FINAL';
		self::assertTrue($session->flush());
		self::assertSame(
			['article_key' => 'db:a1', 'group_name' => 'db:EDITORIAL', 'stored_title' => 'db:FINAL'],
			$database->fetchOne('SELECT article_key, group_name, stored_title FROM articles')
		);
	}

	public function testPolicyAndDependentGeneratorUsePhpInputsWithStorageKeys(): void
	{
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE articles (id TEXT PRIMARY KEY, title TEXT, summary TEXT)');
		$database->sql("INSERT INTO articles VALUES ('db:a1', 'db:draft', NULL)");
		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->primaryKey('id')->policy(ArticlePolicy::class);
		$articles->field('id', 'articleCode');
		$articles->field('title', 'articleCode');
		$articles->field('summary', 'articleCode')->generator(ArticleSummary::class, null, When::UPDATE);
		$registry = $definitions->build();
		$articles = $registry->getCollection('articles');
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(ArticleCodeFieldType::class);
		$session = DataRuntime::fromDatabase($database, $gateway)->forUser('editor')->session($registry);
		$key = $articles->getKey('db:a1');
		$dto = $session->query($articles)->to(stdClass::class)->writable($session)->fetchOne($key);
		self::assertInstanceOf(stdClass::class, $dto);
		$dto->title = 'published';
		self::assertTrue($session->flush());
		self::assertSame('draft to published', $dto->summary);
		self::assertSame('db:draft to published', $session->recordStore->find($key)->get('summary'));
		self::assertSame(['summary' => 'db:draft to published'], $database->fetchOne('SELECT summary FROM articles'));
	}

	public function testDatabaseCodecOverridesStorageForRowsKeysAndRetry(): void
	{
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE articles (id TEXT PRIMARY KEY, title TEXT)');
		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->primaryKey('id');
		$articles->field('id', 'articleCode');
		$articles->field('title', 'articleCode');
		$registry = $definitions->build();
		$articles = $registry->getCollection('articles');
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(ArticleCodeFieldType::class);
		$gateway->getMapperManager()->register(ArticleStorageCodec::class);
		$gateway->getMapperManager()->register(ArticleDatabaseCodec::class);
		$session = new Session($database, $registry, gateway: $gateway);
		$session->create(['id' => 'a1', 'title' => 'draft'], $articles);
		self::assertTrue($session->flush());
		self::assertSame(['id' => 'sql:a1', 'title' => 'sql:draft'], $database->fetchOne('SELECT * FROM articles'));
		$key = $articles->getKey('stored:a1');
		$record = $session->recordStore->find($key);
		self::assertNotNull($record);
		self::assertSame('stored:draft', $record->get('title'));
		self::assertSame('a1', $session->query($articles)->fetchOne($key)['id']);
		$dto = $session->query($articles)->to(stdClass::class)->writable($session)->fetchOne('a1');
		self::assertInstanceOf(stdClass::class, $dto);
		self::assertSame('draft', $dto->title);
		$dto->title = 'published';
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame('stored:draft', $record->get('title'));
		self::assertSame('published', $dto->title);
		self::assertTrue($session->flush());
		self::assertSame('stored:published', $session->recordStore->getCurrent($record)->get('title'));
		self::assertSame(['title' => 'sql:published'], $database->fetchOne('SELECT title FROM articles'));
		$session->on(CommandHook::BeforeExecute, static function (): void {
			self::fail('The retried edit was already committed.');
		});
		self::assertTrue($session->flush());
	}

	#[TestWith(['db:'])]
	#[TestWith(['sql:'])]
	public function testRelationWriteMatchesAndPublishesUsingConvertedKeys(string $prefix): void
	{
		$pdo = new PDO('sqlite::memory:');
		$database = Database::fromPdo($pdo);
		$pdo->exec('CREATE TABLE articles (id TEXT PRIMARY KEY, parent TEXT)');
		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->primaryKey('id');
		$articles->field('id', 'articleCode');
		$articles->field('parent', 'articleCode')->nullable(true);
		$articles->hasMany('children', 'articles')->innerKey('id')->outerKey('parent')->exclusive(true);
		$registry = $definitions->build();
		$articles = $registry->getCollection('articles');
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(ArticleCodeFieldType::class);
		if ($prefix === 'sql:') {
			$gateway->getMapperManager()->register(ArticleDatabaseCodec::class);
		}
		$session = new Session($database, $registry, gateway: $gateway);
		$owner = $session->create(['id' => 'a1'], $articles);
		$child = $session->create(['id' => 'a2', 'parent' => 'a1'], $articles);
		$session->create(['id' => 'a3', 'parent' => 'a1'], $articles);
		$session->create(['id' => 'a4'], $articles);
		self::assertTrue($session->flush());

		$session->relation($owner, 'children')->detach($child);
		self::assertTrue($session->flush());
		self::assertSame([['id' => $prefix . 'a1'], ['id' => $prefix . 'a3'], ['id' => $prefix . 'a4']], $database->fetchAll('SELECT id FROM articles ORDER BY id'));
		self::assertNull($session->recordStore->find($articles->getKey(['id' => 'db:a2'])));

		self::assertNotNull($session->recordStore->find($articles->getKey(['id' => 'db:a3'])));
		$session->relation($owner, 'children')->replace([]);
		self::assertTrue($session->flush());
		self::assertSame([['id' => $prefix . 'a1'], ['id' => $prefix . 'a4']], $database->fetchAll('SELECT id FROM articles ORDER BY id'));
		self::assertNull($session->recordStore->find($articles->getKey(['id' => 'db:a3'])));
		self::assertNotNull($session->recordStore->find($articles->getKey(['id' => 'db:a4'])));
	}

	/** @return array{Database, Registry, ConversionGateway} */
	private function pivotDatabase(): array
	{
		$database = Database::sqliteMemory();
		$database->sql('CREATE TABLE articles (id TEXT PRIMARY KEY)');
		$database->sql('CREATE TABLE tags (id TEXT PRIMARY KEY)');
		$database->sql('CREATE TABLE article_tags (article TEXT, tag TEXT, note TEXT, PRIMARY KEY (article, tag))');
		$definitions = new Definitions();
		$articles = $definitions->collection('articles')->primaryKey('id');
		$articles->field('id', 'articleCode');
		$articles->manyToMany('tags', 'tags')->innerKey('id')->outerKey('id')
			->through('article_tags')->innerKey('article')->outerKey('tag');
		$definitions->collection('tags')->primaryKey('id')->field('id', 'articleCode');
		$pivot = $definitions->collection('article_tags')->primaryKey('article', 'tag');
		$pivot->field('article', 'articleCode');
		$pivot->field('tag', 'articleCode');
		$pivot->field('note', 'string')->nullable(true);
		$registry = $definitions->build();
		$gateway = ConversionGateway::createDefault();
		$gateway->getMapperManager()->register(ArticleCodeFieldType::class);

		return [$database, $registry, $gateway];
	}

	#[TestWith(['article_tags', 'tag'])]
	#[TestWith(['tags', 'id'])]
	public function testReplacementRequiresVisibilityOfBothMembershipCollections(string $collection, string $field): void
	{
		[$database, $registry, $gateway] = $this->pivotDatabase();
		$database->sql("INSERT INTO articles VALUES ('db:a1')");
		$database->sql("INSERT INTO tags VALUES ('db:t1')");
		$database->sql("INSERT INTO article_tags VALUES ('db:a1', 'db:t1', 'hidden')");
		$scope = new Scope('visible', static fn ($source) => $source->field($field)->eq('t2'));
		$context = ScopeContext::fromSet((new ScopeSet())->with($registry->getCollection($collection), $scope));
		$session = new Session($database, $registry, gateway: $gateway, scopeContext: $context);
		$session->relation($session->identify($registry->getCollection('articles'), 'a1'), 'tags')->replace([]);

		try {
			$session->flush();
			self::fail('A restricted target or pivot must prevent a whole-set replacement.');
		} catch (AccessDeniedException) {
			self::assertSame([['note' => 'hidden']], $database->fetchAll('SELECT note FROM article_tags'));
		}
	}

	public function testManyToManyReplacementReportsTheIndividualLinkTargets(): void
	{
		[$database, $registry, $gateway] = $this->pivotDatabase();
		$database->sql("INSERT INTO articles VALUES ('db:a1')");
		$database->sql("INSERT INTO tags VALUES ('db:t1'), ('db:t2')");
		$session = new Session($database, $registry, gateway: $gateway);
		$article = $session->identify($registry->getCollection('articles'), 'a1');
		$session->relation($article, 'tags')->replace(['t1', 't2']);
		$operations = [];
		$session->forCollection('articles')->on(RelationHook::Planned, static function (RelationMutationInterface $mutation) use (&$operations): void {
			$operations[] = [$mutation::class, array_map(static fn ($target) => $target->getKey()->getValue(), $mutation->getTargets())];
		});

		self::assertTrue($session->flush());
		self::assertSame([
			[RelationReplace::class, ['db:t1', 'db:t2']],
			[RelationLink::class, ['db:t1']],
			[RelationLink::class, ['db:t2']],
		], $operations);
	}

	public function testManyToManyReplacementKeepsTheExistingPivotWithAConvertedTargetKey(): void
	{
		[$database, $registry, $gateway] = $this->pivotDatabase();
		$session = new Session($database, $registry, gateway: $gateway);
		$article = $session->create(['id' => 'a1'], $registry->getCollection('articles'));
		$kept = $session->create(['id' => 't1'], $registry->getCollection('tags'));
		$session->create(['id' => 't2'], $registry->getCollection('tags'));
		$pivot = $registry->getCollection('article_tags');
		$session->create(['article' => 'a1', 'tag' => 't1', 'note' => 'kept intact'], $pivot);
		$session->create(['article' => 'a1', 'tag' => 't2'], $pivot);
		self::assertTrue($session->flush());

		$session->relation($article, 'tags')->replace([$kept]);
		self::assertTrue($session->flush());
		self::assertSame(
			[['article' => 'db:a1', 'tag' => 'db:t1', 'note' => 'kept intact']],
			$database->fetchAll('SELECT article, tag, note FROM article_tags')
		);
		self::assertNull($session->recordStore->find($pivot->getKey(['article' => 'db:a1', 'tag' => 'db:t2'])));

		$fresh = new Session($database, $registry, gateway: $gateway);
		$fresh->relation($fresh->identify($registry->getCollection('articles'), 'a1'), 'tags')->detach('t1');
		self::assertTrue($fresh->flush());
		self::assertSame([], $database->fetchAll('SELECT article, tag FROM article_tags'));
	}

	public function testDirectPivotInsertRespectsItsPositionRelativeToReplace(): void
	{
		[$database, $registry, $gateway] = $this->pivotDatabase();
		$database->sql("INSERT INTO articles VALUES ('db:a1')");
		$database->sql("INSERT INTO tags VALUES ('db:t1'), ('db:t2'), ('db:t3')");
		$database->sql("INSERT INTO article_tags VALUES ('db:a1', 'db:t1', 'kept')");
		$session = new Session($database, $registry, gateway: $gateway);
		$article = $session->identify($registry->getCollection('articles'), 'a1');
		$pivot = $registry->getCollection('article_tags');
		$session->create(['article' => 'a1', 'tag' => 't2', 'note' => 'before'], $pivot);
		$session->relation($article, 'tags')->replace(['t1']);
		$session->create(['article' => 'a1', 'tag' => 't3', 'note' => 'after'], $pivot);
		self::assertTrue($session->flush());
		self::assertSame([
			['tag' => 'db:t1', 'note' => 'kept'],
			['tag' => 'db:t3', 'note' => 'after'],
		], $database->fetchAll('SELECT tag, note FROM article_tags ORDER BY tag'));
		self::assertNull($session->recordStore->find($pivot->getKey(['article' => 'db:a1', 'tag' => 'db:t2'])));
		self::assertSame('after', $session->recordStore->find($pivot->getKey(['article' => 'db:a1', 'tag' => 'db:t3']))?->get('note'));
	}
}

final class ArticleProjection
{
	public int $id;
	public DateTimeImmutable $publishedAt;
	/** @var array<string, list<string>> */
	public array $meta;
	public DateTimeImmutable $createdAt;
}

final class ArticleCodeFieldType implements FieldTypeInterface
{
	public static function getNames(): array
	{
		return ['articleCode'];
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): string
	{
		if (! is_string($value) || ! str_starts_with($value, 'db:')) {
			throw new UnexpectedValueException('Expected a stored article code.');
		}

		return substr($value, 3);
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): string
	{
		if (! is_string($value) || str_starts_with($value, 'db:')) {
			throw new UnexpectedValueException('Expected a PHP article code.');
		}

		return 'db:' . $value;
	}
}

class ArticleStorageCodec implements FieldTypeCodecInterface
{
	protected const PREFIX = 'stored:';

	public static function getFieldType(): string
	{
		return ArticleCodeFieldType::class;
	}

	public static function getRepresentation(): string
	{
		return StorageRepresentation::class;
	}

	public static function toPhp(mixed $value, LeafNodeResolutionInterface $field): string
	{
		if (! is_string($value) || ! str_starts_with($value, static::PREFIX)) {
			throw new UnexpectedValueException('Unexpected code format.');
		}

		return substr($value, strlen(static::PREFIX));
	}

	public static function fromPhp(mixed $value, LeafNodeResolutionInterface $field): string
	{
		return static::PREFIX . $value;
	}
}

final class ArticleDatabaseCodec extends ArticleStorageCodec
{
	protected const PREFIX = 'sql:';

	public static function getRepresentation(): string
	{
		return DatabaseRepresentation::class;
	}
}

final class ArticlePolicy extends AbstractPolicy
{
	public function get(OperationContext $context): bool
	{
		return $context->key?->getValue() === 'a1';
	}

	public function update(OperationContext $context): bool
	{
		return $this->get($context) && $context->data['title'] === 'published';
	}
}

final class ArticleSummary implements DependentFieldGeneratorInterface
{
	public function dependencies(): array
	{
		return ['title'];
	}

	public function generate(GenerationContext $context): string
	{
		return $context->originalValues['title'] . ' to ' . $context->values['title'];
	}
}
