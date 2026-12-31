<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\RegistryBehavior;
use ON\Data\Behavior\Slug;
use ON\Data\Behavior\SoftDeletes;
use ON\Data\Behavior\TenantResolverInterface;
use ON\Data\Behavior\TenantScoped;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\DataRuntime;
use ON\Data\Definition\Definitions;
use ON\Data\Definition\Registry;
use ON\Data\Operation\Action;
use ON\Data\Operation\OperationContext;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Query\Scope\Scope;
use ON\Data\Query\Scope\ScopeContext;
use PDO;
use PHPUnit\Framework\TestCase;

final class SlugTest extends TestCase
{
	public function testDefineSetsUpSchemaAndValidateChecksGeneratedForeignKeysAndBehaviorFields(): void
	{
		$defs = new Definitions();
		$defs->collection('categories')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end();

		// Notice category_id is NOT explicitly declared; BelongsToRelation::generate() creates it
		// AFTER Behavior::define() and BEFORE Behavior::validate()!
		$defs->collection('posts')
			->policy(AllowAllPolicy::class)
			->use(Slug::class, ['from' => ['title'], 'uniqueBy' => 'category_id'])
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->belongsTo('category', 'categories')->innerKey('category_id')->outerKey('id')->end();

		// Slug registered BEFORE TenantScoped with uniqueBy: tenant_id also validates cleanly after define().
		$defs->collection('articles')
			->policy(AllowAllPolicy::class)
			->use(Slug::class, ['uniqueBy' => 'tenant_id'])
			->use(TenantScoped::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$registry = $defs->build(BuiltinBehaviors::resolver());

		$posts = $registry->getCollection('posts');
		self::assertNotNull($posts);
		self::assertTrue($posts->hasField('category_id'));
		self::assertTrue($posts->hasField('slug'));
		self::assertSame(191, $posts->getField('slug')?->getMaxLength());
		self::assertSame(
			[['name' => null, 'fields' => ['category_id', 'slug'], 'unique' => true]],
			$posts->getIndexes(),
		);

		$articles = $registry->getCollection('articles');
		self::assertNotNull($articles);
		self::assertTrue($articles->hasField('tenant_id'));
		self::assertTrue($articles->hasField('slug'));
	}

	public function testValidateRejectsUnknownSourceOrGroupingFieldsAndInvalidOptions(): void
	{
		$unknownFrom = new Definitions();
		$unknownFrom->collection('posts')
			->use(Slug::class, ['from' => 'missing_title'])
			->primaryKey('id')
			->field('id', 'int')->end();

		try {
			$unknownFrom->build(BuiltinBehaviors::resolver());
			self::fail('Expected unknown slug source to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("Unknown slug source 'missing_title'", $error->getMessage());
		}

		$unknownGroup = new Definitions();
		$unknownGroup->collection('posts')
			->use(Slug::class, ['from' => 'title', 'uniqueBy' => 'missing_group'])
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end();

		try {
			$unknownGroup->build(BuiltinBehaviors::resolver());
			self::fail('Expected unknown slug grouping field to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString("Unknown slug grouping field 'missing_group'", $error->getMessage());
		}

		$sameField = new Definitions();
		$sameField->collection('posts')
			->use(Slug::class, ['field' => 'title', 'from' => 'title'])
			->primaryKey('id')
			->field('id', 'int')->end()
			->field('title', 'string')->end();

		try {
			$sameField->build(BuiltinBehaviors::resolver());
			self::fail('Expected destination colliding with source to fail.');
		} catch (InvalidArgumentException $error) {
			self::assertStringContainsString('distinct from its destination', $error->getMessage());
		}
	}

	public function testV2ReservesUnicodeSlugsByGeneratedParentAndClearsReservationsOnRetry(): void
	{
		[$runtime, $registry] = $this->categoryRuntime(['uniqueBy' => 'category_id']);
		$categories = $registry->getCollection('categories');
		self::assertNotNull($categories);
		$posts = $registry->getCollection('posts');
		self::assertNotNull($posts);
		$session = $runtime->session();
		$session->create(['name' => 'First', 'posts' => [
			['title' => 'Olá, Mundo!'], ['title' => 'Ola Mundo'],
		]], $categories);
		$session->create(['name' => 'Second', 'posts' => [['title' => 'Olá Mundo']]], $categories);
		self::assertFalse($session->flush(forceRollback: true));
		self::assertSame([], $runtime->query($posts)->fetchAll());
		self::assertTrue($session->flush());
		$query = $runtime->query($posts);
		self::assertSame(['ola-mundo', 'ola-mundo-2', 'ola-mundo'], array_column(
			$query->orderBy($query->field('id')->asc())->fetchAll(),
			'slug',
		));
	}

	public function testV2ProvidesTenantPartitionInReverseOrderAndIncludesSoftDeletedRows(): void
	{
		$pdo = new PDO('sqlite::memory:');
		$pdo->exec('CREATE TABLE articles (
			id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL,
			section TEXT NOT NULL, title TEXT NOT NULL, slug TEXT NOT NULL, deleted_at TEXT,
			UNIQUE (tenant_id, slug)
		)');
		$pdo->exec("INSERT INTO articles (tenant_id, section, title, slug, deleted_at)
			VALUES (7, 'news', 'Hello', 'news-hello', '2026-12-24 00:00:00')");
		$defs = new Definitions();
		$defs->collection('articles')
			->policy(AllowAllPolicy::class)
			->use(Slug::class, ['uniqueBy' => 'tenant_id', 'from' => ['section', 'title']])
			->use(TenantScoped::class)
			->use(SoftDeletes::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('section', 'string')->end()
			->field('title', 'string')->end();

		$services = BuiltinBehaviors::resolver(tenants: new class () implements TenantResolverInterface {
			public function resolve(mixed $user): int|string|null
			{
				return is_int($user) ? $user : null;
			}
		});
		$articles = $defs->build($services)->getCollection('articles');
		self::assertNotNull($articles);
		$runtime = (new SqlRuntimeFactory())->create($pdo)->withServices($services);
		$first = $runtime->forUser(7)->session();
		$first->create(['section' => 'news', 'title' => 'Hello'], $articles);
		$first->create(['section' => 'news', 'title' => 'Hello'], $articles);
		self::assertTrue($first->flush());
		$second = $runtime->forUser(8)->session();
		$second->create(['section' => 'news', 'title' => 'Hello'], $articles);
		self::assertTrue($second->flush());
		self::assertSame(
			['news-hello', 'news-hello-2', 'news-hello-3', 'news-hello'],
			$pdo->query('SELECT slug FROM articles ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)
		);

		$partial = $runtime->forUser(7)->session();
		$partial->update(['title' => 'Bye'], $articles)->identity(2);
		self::assertTrue($partial->flush());
		self::assertSame('news-bye', $pdo->query('SELECT slug FROM articles WHERE id = 2')->fetchColumn());

		$bulk = $runtime->forUser(7)->session();
		$bulk->bulk($articles)->all()->update(['title' => 'Incorrect']);
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Bulk updates cannot change slug');
		$bulk->flush();
	}

	/**
	 * @param array<string, mixed> $options
	 * @return array{DataRuntime, Registry}
	 */
	private function categoryRuntime(array $options): array
	{
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite driver is required.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT NOT NULL)');
		$pdo->exec('CREATE TABLE posts (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			category_id INTEGER NOT NULL,
			title TEXT NOT NULL,
			slug TEXT NOT NULL,
			UNIQUE (category_id, slug)
		)');

		$defs = new Definitions();
		$defs->collection('categories')
			->policy(AllowAllPolicy::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('name', 'string')->end()
			->hasMany('posts', 'posts')->innerKey('id')->outerKey('category_id')->end();

		$defs->collection('posts')
			->policy(AllowAllPolicy::class)
			->use(Slug::class, $options)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end()
			->belongsTo('category', 'categories')->innerKey('category_id')->outerKey('id')->nullable(false)->end();

		$runtime = (new SqlRuntimeFactory())->create($pdo);
		$services = BuiltinBehaviors::resolver();
		$registry = $defs->build($services);

		return [$runtime->withServices($services), $registry];
	}

	/** @param array<string, mixed> $data */
	private function create(DataRuntime $runtime, Registry $registry, string $collection, array $data): void
	{
		$session = $runtime->session($registry);
		$session->create($data, $registry->getCollection($collection));
		$session->flush();
	}

	/** @param array<string, mixed> $data */
	private function update(DataRuntime $runtime, Registry $registry, string $collection, int $id, array $data): void
	{
		$session = $runtime->session($registry);
		$target = $registry->getCollection($collection);
		self::assertNotNull($target);
		$session->update($data, $target)->identity($target->getKey($id));
		$session->flush();
	}

	public function testGeneratedKeyIsAvailableAsASlugSource(): void
	{
		[$runtime, $registry] = $this->categoryRuntime(['from' => ['category_id', 'title']]);
		$this->create($runtime->forUser(null), $registry, 'categories', ['name' => 'Tech', 'posts' => [['title' => 'New']]]);
		$query = $runtime->forUser(null)->query($registry->getCollection('posts'));
		self::assertSame('1-new', $query->select($query->field('slug'))->fetchOne(1)['slug']);
	}

	public function testUnicodeNormalizationTruncationFallbackAndPartitionsWithValueRef(): void
	{
		[$baseRuntime, $registry] = $this->categoryRuntime(['from' => 'title', 'uniqueBy' => 'category_id']);
		$runtime = $baseRuntime->forUser(null);
		$posts = $registry->getCollection('posts');
		self::assertNotNull($posts);

		// Nested create with uniqueBy = category_id (ValueRef to new category) handles same-draft collisions!
		$this->create($runtime, $registry, 'categories', [
			'name' => 'Tech',
			'posts' => [
				['title' => 'Café Über & Olá!'],
				['title' => 'Cafe Uber Ola'],
				['title' => 'Привет Мир'],
				['title' => '日本語 テスト'],
				['title' => '!!! 🔥🔥🔥 !!!'],
			],
		]);

		$listQuery = $runtime->query($posts);
		$listQuery->select($listQuery->field('slug'));
		self::assertEqualsCanonicalizing(
			['cafe-uber-ola', 'cafe-uber-ola-2', 'привет-мир', '日本語-テスト', 'item'],
			array_column($listQuery->fetchAll(), 'slug'),
		);

		// Long multibyte title truncates safely within 191 - 12 = 179 chars and still appends collision suffix.
		$longUnicode = str_repeat('é', 220);
		$this->create($runtime, $registry, 'posts', ['category_id' => 1, 'title' => $longUnicode]);
		$this->create($runtime, $registry, 'posts', ['category_id' => 1, 'title' => $longUnicode]);
		$q1 = $runtime->query($posts);
		$long1 = $q1->select($q1->field('slug'))->fetchOne(6)['slug'];
		$q2 = $runtime->query($posts);
		$long2 = $q2->select($q2->field('slug'))->fetchOne(7)['slug'];
		self::assertSame(str_repeat('e', 179), $long1);
		self::assertSame(str_repeat('e', 179) . '-2', $long2);

		// Separate partition allows reusing the same slug; moving a post between partitions regenerates slug cleanly.
		$this->create($runtime, $registry, 'categories', ['name' => 'News']);
		$this->create($runtime, $registry, 'posts', ['category_id' => 2, 'title' => 'Café Über & Olá!']);
		$q8 = $runtime->query($posts);
		self::assertSame('cafe-uber-ola', $q8->select($q8->field('slug'))->fetchOne(8)['slug']);

		// Move post 8 from category 2 into category 1 (where cafe-uber-ola and cafe-uber-ola-2 already exist).
		$this->update($runtime, $registry, 'posts', 8, ['category_id' => 1]);
		$q8b = $runtime->query($posts);
		self::assertSame('cafe-uber-ola-3', $q8b->select($q8b->field('slug'))->fetchOne(8)['slug']);

		// Updating post 8 with the same title in category 1 does not collide with itself.
		$this->update($runtime, $registry, 'posts', 8, ['title' => 'Cafe Uber Ola']);
		$q8c = $runtime->query($posts);
		self::assertSame('cafe-uber-ola-3', $q8c->select($q8c->field('slug'))->fetchOne(8)['slug']);

		// Forged slug rejected on create and update (including under withoutAuthorization()).
		foreach ([
			fn () => $this->create($runtime, $registry, 'posts', ['category_id' => 1, 'title' => 'A', 'slug' => 'custom']),
			fn () => $this->create($runtime->withoutAuthorization(), $registry, 'posts', ['category_id' => 1, 'title' => 'A', 'slug' => 'custom']),
			fn () => $this->update($runtime, $registry, 'posts', 1, ['slug' => 'custom']),
		] as $attempt) {
			try {
				$attempt();
				self::fail('Expected forged slug to be denied.');
			} catch (AccessDeniedException) {
				$this->addToAssertionCount(1);
			}
		}
	}

	public function testInternalSlugQueriesAvoidRecursiveBehaviorsAndStillSeeSoftDeletedRows(): void
	{
		if (! in_array('sqlite', PDO::getAvailableDrivers(), true)) {
			self::markTestSkipped('PDO SQLite driver is required.');
		}

		$pdo = new PDO('sqlite::memory:');
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec('CREATE TABLE articles (
			id INTEGER PRIMARY KEY AUTOINCREMENT,
			title TEXT NOT NULL,
			deleted_at TEXT NULL,
			slug TEXT NOT NULL UNIQUE
		)');

		$spy = new class () extends RegistryBehavior {
			public int $readScopeCalls = 0;

			public function operationScope(OperationContext $context, ScopeContext $scope, array $options): ?Scope
			{
				if (in_array($context->operation, [Action::Get, Action::List], true)) {
					$this->readScopeCalls++;
				}

				return null;
			}
		};

		$defs = new Definitions();
		$defs->use($spy::class);
		$defs->collection('articles')
			->policy(AllowAllPolicy::class)
			->use(SoftDeletes::class)
			->use(Slug::class)
			->primaryKey('id')
			->field('id', 'int')->autoIncrement(true)->end()
			->field('title', 'string')->end();

		$base = (new SqlRuntimeFactory())->create($pdo);
		$services = BuiltinBehaviors::resolver(
			services: [$spy::class => $spy],
		);
		$registry = $defs->build($services);
		$request = $base->withServices($services)->forUser(null);
		$articles = $registry->getCollection('articles');
		self::assertNotNull($articles);

		$this->create($request, $registry, 'articles', ['title' => 'Hello']);
		$deleteSession = $request->session($registry);
		$deleteSession->delete($deleteSession->identify($articles, 1));
		$deleteSession->flush();

		$spy->readScopeCalls = 0;
		$this->create($request, $registry, 'articles', ['title' => 'Hello']);
		self::assertSame(0, $spy->readScopeCalls);
		$q = $request->query($articles);
		self::assertSame('hello-2', $q->select($q->field('slug'))->fetchOne(2)['slug']);
		self::assertSame(1, $spy->readScopeCalls);
	}

	public function testCapabilityChecksFailDescriptivelyOnlyWhenSlugIsEnabledAndSupportPolyfills(): void
	{
		$projectRoot = dirname(__DIR__, 2);

		// 1. Subprocess with `php -n` (no ini, no ext-intl/ext-mbstring) and raw PSR-4 autoloader (no polyfills).
		$noExtScript = <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1];
spl_autoload_register(static function (string $class) use ($root): void {
	$prefix = 'ON\\Data\\';
	if (str_starts_with($class, $prefix)) {
		$path = $root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		if (is_file($path)) {
			require $path;
		}
	}
});
require $root . '/src/Query/functions.php';

use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\Slug;
use ON\Data\Behavior\Timestamps;
use ON\Data\Definition\Definitions;

$hasNative = class_exists('Normalizer') || function_exists('mb_strtolower');
if ($hasNative) {
	echo "SKIP_STATIC_EXTENSIONS\n";
	exit(0);
}

// Building without Slug MUST succeed without intl/mbstring!
$withoutSlug = new Definitions();
$withoutSlug->collection('plain')->use(Timestamps::class)->primaryKey('id')->field('id', 'int')->end();
$withoutSlug->build(BuiltinBehaviors::resolver());

// Building WITH Slug MUST fail with a descriptive RuntimeException!
$withSlug = new Definitions();
$withSlug->collection('posts')->use(Slug::class)->primaryKey('id')->field('id', 'int')->end()->field('title', 'string')->end();
try {
	$withSlug->build(BuiltinBehaviors::resolver());
	fwrite(STDERR, "Expected Slug build to fail without Normalizer and mbstring.\n");
	exit(2);
} catch (RuntimeException $e) {
	echo "ERR:" . $e->getMessage() . "\n";
	exit(0);
}
PHP;

		[$exitCode, $stdout, $stderr] = $this->runPhpSubprocess($noExtScript, ['-n'], [$projectRoot]);
		self::assertSame(0, $exitCode, "Subprocess failed:\nSTDOUT: {$stdout}\nSTDERR: {$stderr}");
		if (trim($stdout) !== 'SKIP_STATIC_EXTENSIONS') {
			self::assertStringContainsString('Normalizer', $stdout);
			self::assertStringContainsString('mb_strtolower', $stdout);
			self::assertStringContainsString('symfony/polyfill-intl-normalizer', $stdout);
			self::assertStringContainsString('symfony/polyfill-mbstring', $stdout);
		}

		// 2. Subprocess with `php -n` + Composer autoload (loads symfony/polyfill-intl-normalizer & polyfill-mbstring).
		$polyfillScript = <<<'PHP'
<?php
declare(strict_types=1);
$root = $argv[1];
require $root . '/vendor/autoload.php';

use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\Slug;
use ON\Data\Definition\Definitions;

$defs = new Definitions();
$defs->collection('posts')
	->use(Slug::class)
	->primaryKey('id')
	->field('id', 'int')->end()
	->field('title', 'string')->end();

$registry = $defs->build(BuiltinBehaviors::resolver());
echo $registry->getCollection('posts')->hasField('slug') ? "OK_POLYFILL\n" : "MISSING\n";
PHP;

		[$exitCode2, $stdout2, $stderr2] = $this->runPhpSubprocess($polyfillScript, ['-n'], [$projectRoot]);
		self::assertSame(0, $exitCode2, "Polyfill subprocess failed:\nSTDOUT: {$stdout2}\nSTDERR: {$stderr2}");
		self::assertSame('OK_POLYFILL', trim($stdout2));
	}

	/**
	 * @param list<string> $phpFlags
	 * @param list<string> $scriptArgs
	 * @return array{0: int, 1: string, 2: string}
	 */
	private function runPhpSubprocess(string $code, array $phpFlags, array $scriptArgs): array
	{
		$scriptFile = tempnam(sys_get_temp_dir(), 'ondata-slug-');
		self::assertNotFalse($scriptFile);
		file_put_contents($scriptFile, $code);

		try {
			$command = [PHP_BINARY, ...$phpFlags, $scriptFile, ...$scriptArgs];
			$descriptors = [
				1 => ['pipe', 'w'],
				2 => ['pipe', 'w'],
			];
			$process = proc_open($command, $descriptors, $pipes);
			self::assertIsResource($process);

			$stdout = stream_get_contents($pipes[1]);
			$stderr = stream_get_contents($pipes[2]);
			fclose($pipes[1]);
			fclose($pipes[2]);

			$exitCode = proc_close($process);

			return [$exitCode, $stdout === false ? '' : $stdout, $stderr === false ? '' : $stderr];
		} finally {
			@unlink($scriptFile);
		}
	}
}
