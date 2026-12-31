<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use FilesystemIterator;
use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class DependencyTest extends TestCase
{
	/** Inspect PHP identifiers only. Documentation, error messages and formatting are irrelevant. */
	public function testModuleDependencies(): void
	{
		$root = dirname(__DIR__, 2) . '/src/';
		$violations = [];
		$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
		foreach ($files as $file) {
			/** @var SplFileInfo $file */
			if (! $file->isFile() || $file->getExtension() !== 'php') {
				continue;
			}

			$path = str_replace('\\', '/', substr($file->getPathname(), strlen($root)));
			$rules = self::forbiddenDependencies($path);
			foreach (PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
				if (! $token->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE])) {
					continue;
				}
				$name = str_replace('\\', '/', ltrim($token->text, '\\'));
				foreach ($rules as $reason => $pattern) {
					if (preg_match($pattern, $name) === 1) {
						$violations[] = "{$path}:{$token->line} uses {$token->text} ({$reason})";
					}
				}
			}
		}

		self::assertSame([], $violations);
	}

	/** @return array<string, string> */
	private static function forbiddenDependencies(string $path): array
	{
		$module = explode('/', $path)[0];
		$rules = [
			'Keep the library standalone' => '~^(Cycle|Doctrine|Clockwork|Overnight|Symfony/Component/Console|Psr/Http|ON/(DB|ORM|RestApi|Application|Container|Auth|Validation|Storage|DataIntegration|GraphQL))(/|$)~i',
		];

		if (in_array($module, ['Query', 'Schema', 'Definition', 'Record', 'Mapper'], true)) {
			$rules['Persistence belongs in ORM'] = '~^ON/Data/ORM(/|$)~i';
		}
		if (in_array($module, ['Schema', 'Definition', 'Record', 'Mapper'], true)) {
			$rules['Keep runtime containers outside shared models'] = '~^(Psr/Container|ON/Data/Support/SimpleContainer)(/|$)~i';
			$rules['Query execution stays outside shared models'] = '~^ON/Data/Query(/|$)~i';
		}
		if ($module === 'Hook') {
			$rules['Hooks run independently of persistence'] = '~^ON/Data/ORM(/|$)~i';
		}
		if ($module === 'Support') {
			$rules['Support stays free of domain modules'] = '~^ON/Data/(Definition|Mapper|Schema|Record|Query|ORM|Database|Behavior|Operation|Policy)(/|$)~i';
		}
		if ($module === 'Record') {
			$rules['Record stays independent of Schema and Mapper'] = '~^ON/Data/(Schema|Mapper)(/|$)~i';
		}
		if ($module === 'Schema') {
			$rules['Schema describes meaning independently of mapping'] = '~^ON/Data/Mapper(/|$)~i';
			$rules['Schema describes representation shape independently of Record'] = '~^ON/Data/Record(/|$)~i';
		}
		if (in_array($module, ['Schema', 'Database', 'Mapper'], true)) {
			$rules['Operations own policy and behavior dispatch'] = '~^ON/Data/(Policy|Behavior|Operation)(/|$)~i';
		}
		if (in_array($module, ['Query', 'ORM'], true) || str_starts_with($path, 'Database/Query/')) {
			$rules['ON Database owns driver selection'] = '~(^|/)(PDO(Connection|Exception|Statement)?|(MySql|MariaDb|Postgres(ql)?|Sqlite|SqlServer)(Dialect)?|SqliteExecutor)$~i';
		}
		if ($module === 'ORM') {
			$rules['ORM must not choose a database family'] = '~(^|/)DatabaseFamily$~i';
		}
		if ($path !== 'ORM/Write/FieldRef.php' && preg_match('~^(Record|Behavior|ORM/(Planning|Sync|Relation|Reconciliation|Representation|Behavior|Write|Support))/~', $path)) {
			$rules['Domain code uses logical fields'] = '~(^|/)(getColumnValues|getColumn|getPrimaryKeyColumns|getUniqueKeyColumns|getFieldNameByColumn|mapRowFromColumns|hasColumn|collectionFieldColumn|commandColumn|recordColumns|mapFieldsToColumns)$~i';
		}

		$builtIns = '(Auditable|Blameable|BuiltinBehaviors|FieldGenerators|InverseRelations|Slug|SoftDeletePermission|SoftDeletes|TenantScoped|Timestamps)';
		if (in_array($module, ['Definition', 'Operation', 'Policy', 'Support'], true)) {
			$rules['Core code depends on behavior contracts'] = "~^ON/Data/Behavior/{$builtIns}$~i";
		}
		if ($module === 'Behavior' && $path !== 'Behavior/DefaultBehaviors.php' && ! preg_match("~^Behavior/{$builtIns}\.php$~", $path)) {
			$rules['Behavior infrastructure is independent of built-ins'] = "~(^|/){$builtIns}$~i";
		}

		// Built-in defaults are registered alongside the loader and planner resolvers.
		if ($module !== 'Definition' && ! str_starts_with($path, 'Query/Relation/Loader/')
			&& ! str_starts_with($path, 'ORM/Relation/Planning/') && $path !== 'ORM/Relation/RelationMetadataResolver.php') {
			$rules['Concrete relations belong in definitions, loaders and planners'] = '~(^|/)((HasOne|HasMany|BelongsTo|M2M|ManyToMany|FirstOfMany|MorphTo)(Relation|Loader|Planner)|M2MThrough|PivotEndpoint)$~i';
		}
		if (in_array($module, ['Query', 'Database'], true) && ! str_starts_with($path, 'Query/Relation/Loader/')) {
			$rules['Loaders interpret relation configuration'] = '~^(getThrough|getInnerKeys|getOuterKeys|getWhere|getOrderBy|isJunction)$~i';
		}

		return $rules;
	}
}
