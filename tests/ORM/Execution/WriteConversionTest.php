<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Execution;

use DateTimeImmutable;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Mapper\ConversionGateway;
use ON\Data\Mapper\FieldTypeInterface;
use ON\Data\Mapper\Resolution\LeafNodeResolutionInterface;
use ON\Data\ORM\Execution\Outcome;
use ON\Data\ORM\Hook\BeforeExecution;
use ON\Data\ORM\Hook\CommandHook;
use ON\Data\ORM\Hook\ReportHook;
use ON\Data\ORM\Persistence\Session;
use ON\Data\ORM\Planning\Command;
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
	public function testInsertAndUpdateKeepPhpValuesOutsideSqlExecution(): void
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
		$record = $session->records()->find($articles->getKey(['id' => 1]));
		self::assertNotNull($record);
		self::assertSame($firstDate, $record->get('publishedAt'));
		self::assertSame($firstMeta, $record->get('meta'));
		self::assertEquals(new DateTimeImmutable('2026-08-17 12:30:00'), $record->get('createdAt'));
		self::assertInstanceOf(Outcome::class, $outcomes[0]);
		self::assertSame($firstDate, $outcomes[0]->rows[0]['published_at']);
		self::assertSame($firstMeta, $outcomes[0]->rows[0]['metadata']);
		self::assertSame($record->get('createdAt'), $outcomes[0]->rows[0]['created_at']);

		$projection = $session->query($articles)->to(ArticleProjection::class)->writable($session)->fetchOne(1);
		self::assertInstanceOf(ArticleProjection::class, $projection);
		self::assertEquals($firstDate, $projection->publishedAt);
		self::assertSame($firstMeta, $projection->meta);
		self::assertEquals($record->get('createdAt'), $projection->createdAt);

		$nextDate = new DateTimeImmutable('2026-07-15 09:30:00');
		$nextMeta = ['tags' => ['sqlite']];
		$session->on(CommandHook::BeforeExecute, static function (Command $command, BeforeExecution $before) use ($nextDate, $nextMeta): void {
			self::assertSame($nextDate, $command->values->all()['published_at']);
			self::assertSame($nextMeta, $command->values->all()['metadata']);
			self::assertSame(
				[['id' => 1, 'publishedAt' => '2026-06-18 13:45:12', 'meta' => '{"tags":["php"]}']],
				$before->previousRows('publishedAt', 'meta')
			);
		});
		$projection->publishedAt = $nextDate;
		$projection->meta = $nextMeta;
		self::assertTrue($session->flush());
		self::assertSame(
			['published_at' => '2026-07-15 09:30:00', 'metadata' => '{"tags":["sqlite"]}'],
			$database->fetchOne('SELECT published_at, metadata FROM articles WHERE id = 1')
		);
		self::assertSame($nextDate, $record->get('publishedAt'));
		self::assertSame($nextMeta, $record->get('meta'));
		self::assertInstanceOf(Outcome::class, $outcomes[1]);
		self::assertInstanceOf(DateTimeImmutable::class, $outcomes[1]->rows[0]['created_at']);

		$writes = $database->fetchOne('SELECT total_changes() AS writes');
		self::assertTrue($session->flush());
		self::assertSame($writes, $database->fetchOne('SELECT total_changes() AS writes'));
		self::assertCount(2, $outcomes);
	}

	public function testDatabaseGeneratedValueIsAvailableToACommandReferenceInPhp(): void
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
		$original = $session->create(['id' => 1], $articles)->internalRecord();
		$copy = $session->create(['id' => 2, 'publishedAt' => $original->ref('publishedAt')], $articles)->internalRecord();

		self::assertTrue($session->flush());
		self::assertEquals(new DateTimeImmutable('2026-08-17 12:30:00'), $original->get('publishedAt'));
		self::assertEquals($original->get('publishedAt'), $copy->get('publishedAt'));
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
			new DateTimeImmutable('2026-07-15 00:00:00'),
			$session->records()->find($articles->getKey(['id' => 1]))?->get('publishedAt'),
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

	public function testRelationWriteMatchesAndPublishesUsingConvertedKeys(): void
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
		$session = new Session($database, $registry, gateway: $gateway);
		$owner = $session->create(['id' => 'a1'], $articles);
		$child = $session->create(['id' => 'a2', 'parent' => 'a1'], $articles);
		$session->create(['id' => 'a3', 'parent' => 'a1'], $articles);
		$session->create(['id' => 'a4'], $articles);
		self::assertTrue($session->flush());

		$session->relation($owner, 'children')->detach($child);
		self::assertTrue($session->flush());
		self::assertSame([['id' => 'db:a1'], ['id' => 'db:a3'], ['id' => 'db:a4']], $database->fetchAll('SELECT id FROM articles ORDER BY id'));
		self::assertNull($session->records()->find($articles->getKey(['id' => 'a2'])));

		self::assertNotNull($session->records()->find($articles->getKey(['id' => 'a3'])));
		$session->relation($owner, 'children')->replace([]);
		self::assertTrue($session->flush());
		self::assertSame([['id' => 'db:a1'], ['id' => 'db:a4']], $database->fetchAll('SELECT id FROM articles ORDER BY id'));
		self::assertNull($session->records()->find($articles->getKey(['id' => 'a3'])));
		self::assertNotNull($session->records()->find($articles->getKey(['id' => 'a4'])));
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
		self::assertNull($session->records()->find($pivot->getKey(['article' => 'a1', 'tag' => 't2'])));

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
		self::assertNull($session->records()->find($pivot->getKey(['article' => 'a1', 'tag' => 't2'])));
		self::assertSame('after', $session->records()->find($pivot->getKey(['article' => 'a1', 'tag' => 't3']))?->get('note'));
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
