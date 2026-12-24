<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use FilesystemIterator;
use PhpToken;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class ExecutionArchitectureTest extends TestCase
{
	public function testExecutionLayersStayIndependentOfDatabaseDrivers(): void
	{
		$root = dirname(__DIR__, 2) . '/src';
		// A query function exposes the platform enum to extensions. Selecting a
		// concrete family or dialect here would move SQL decisions out of ON\Database.
		$forbidden = '/\b(?:PDO(?:Connection|Exception|Statement)?|(?:MySql|MariaDb|Postgres(?:ql)?|Sqlite|SqlServer)(?:Dialect)?|SqliteExecutor)\b/i';
		$nameTokens = [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NAME_RELATIVE];
		$violations = [];

		foreach (['ORM', 'Database/Query'] as $directory) {
			$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $directory, FilesystemIterator::SKIP_DOTS));
			foreach ($files as $file) {
				/** @var SplFileInfo $file */
				if (! $file->isFile() || $file->getExtension() !== 'php') {
					continue;
				}

				foreach (PhpToken::tokenize((string) file_get_contents($file->getPathname())) as $token) {
					if (! $token->is($nameTokens)) {
						continue;
					}
					if (preg_match($forbidden, $token->text) === 1
						|| ($directory === 'ORM' && preg_match('/\bDatabaseFamily\b/i', $token->text) === 1)
					) {
						$violations[] = sprintf('%s:%d uses %s', $file->getPathname(), $token->line, $token->text);
					}
				}
			}
		}

		self::assertSame([], $violations);
	}
}
