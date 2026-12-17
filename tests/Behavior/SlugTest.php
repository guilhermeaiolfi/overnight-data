<?php

declare(strict_types=1);

namespace Tests\ON\Data\Behavior;

use InvalidArgumentException;
use ON\Data\Behavior\BuiltinBehaviors;
use ON\Data\Behavior\Slug;
use ON\Data\Behavior\TenantScoped;
use ON\Data\Database\SqlRuntimeFactory;
use ON\Data\Definition\Definitions;
use ON\Data\Policy\AllowAllPolicy;
use ON\Data\Policy\Exception\AccessDeniedException;
use ON\Data\Repository\RepositoryManager;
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

	/** @param array<string, mixed> $options */
	private function categoryRepository(array $options): RepositoryManager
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
		$services = BuiltinBehaviors::resolver(runtime: $runtime);
		$registry = $defs->build($services);

		return RepositoryManager::fromRuntime($registry, $runtime, $services);
	}

	public function testUnresolvedGeneratedKeyCannotSilentlyDisappearFromSlugText(): void
	{
		$repo = $this->categoryRepository(['from' => ['category_id', 'title']]);
		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage("Slug source 'category_id'");
		$repo->create('categories', ['name' => 'Tech', 'posts' => [['title' => 'New']]]);
	}

	public function testUnicodeNormalizationTruncationFallbackAndPartitionsWithValueRef(): void
	{
		$repo = $this->categoryRepository(['from' => 'title', 'uniqueBy' => 'category_id']);

		// Nested create with uniqueBy = category_id (ValueRef to new category) handles same-draft collisions!
		$repo->create('categories', [
			'name' => 'Tech',
			'posts' => [
				['title' => 'Café Über & Olá!'],
				['title' => 'Cafe Uber Ola'],
				['title' => 'Привет Мир'],
				['title' => '日本語 テスト'],
				['title' => '!!! 🔥🔥🔥 !!!'],
			],
		]);

		self::assertEqualsCanonicalizing(
			['cafe-uber-ola', 'cafe-uber-ola-2', 'привет-мир', '日本語-テスト', 'item'],
			array_column($repo->list('posts', ['slug']), 'slug'),
		);

		// Long multibyte title truncates safely within 191 - 12 = 179 chars and still appends collision suffix.
		$longUnicode = str_repeat('é', 220);
		$repo->create('posts', ['category_id' => 1, 'title' => $longUnicode]);
		$repo->create('posts', ['category_id' => 1, 'title' => $longUnicode]);
		$long1 = $repo->get('posts', 6, ['slug'])['slug'];
		$long2 = $repo->get('posts', 7, ['slug'])['slug'];
		self::assertSame(str_repeat('e', 179), $long1);
		self::assertSame(str_repeat('e', 179) . '-2', $long2);

		// Separate partition allows reusing the same slug; moving a post between partitions regenerates slug cleanly.
		$repo->create('categories', ['name' => 'News']);
		$repo->create('posts', ['category_id' => 2, 'title' => 'Café Über & Olá!']);
		self::assertSame('cafe-uber-ola', $repo->get('posts', 8, ['slug'])['slug']);

		// Move post 8 from category 2 into category 1 (where cafe-uber-ola and cafe-uber-ola-2 already exist).
		$repo->update('posts', 8, ['category_id' => 1]);
		self::assertSame('cafe-uber-ola-3', $repo->get('posts', 8, ['slug'])['slug']);

		// Updating post 8 with the same title in category 1 does not collide with itself.
		$repo->update('posts', 8, ['title' => 'Cafe Uber Ola']);
		self::assertSame('cafe-uber-ola-3', $repo->get('posts', 8, ['slug'])['slug']);

		// Forged slug rejected on create and update (including under withoutAuthorization()).
		foreach ([
			fn () => $repo->create('posts', ['category_id' => 1, 'title' => 'A', 'slug' => 'custom']),
			fn () => $repo->withoutAuthorization()->create('posts', ['category_id' => 1, 'title' => 'A', 'slug' => 'custom']),
			fn () => $repo->update('posts', 1, ['slug' => 'custom']),
		] as $attempt) {
			try {
				$attempt();
				self::fail('Expected forged slug to be denied.');
			} catch (AccessDeniedException) {
				$this->addToAssertionCount(1);
			}
		}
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
