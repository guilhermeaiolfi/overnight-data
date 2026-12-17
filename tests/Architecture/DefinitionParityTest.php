<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class DefinitionParityTest extends TestCase
{
	public function testEverySourceDefinitionFileHasAMigratedTargetFile(): void
	{
		$sourceRoot = dirname(__DIR__, 2) . '/.cache/overnight/src/ORM/Definition';
		$targetRoot = dirname(__DIR__, 2) . '/src/Definition';

		if (! is_dir($sourceRoot)) {
			self::markTestSkipped('Overnight source cache is not available.');
		}

		$sourceFiles = [];
		$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($sourceRoot));
		foreach ($iterator as $file) {
			/** @var SplFileInfo $file */
			if (! $file->isFile() || $file->getExtension() !== 'php') {
				continue;
			}

			$sourceFiles[] = str_replace('\\', '/', $file->getPathname());
		}

		$expected = [];
		foreach ($sourceFiles as $sourceFile) {
			$relative = substr($sourceFile, strlen(str_replace('\\', '/', $sourceRoot)) + 1);
			if (in_array($relative, ['Collection/PrimaryKeyDefinition.php', 'Collection/PrimaryKeyValue.php', 'Metadata/MetadataMap.php', 'Schema/SchemaInterface.php'], true)) {
				continue;
			}
			$mapped = match (true) {
				$relative === 'Display/DateTimeDisplay.php' => 'Display/DatetimeDisplay.php',
				$relative === 'Interface/AbstractInterface.php' => 'Widget/AbstractWidget.php',
				$relative === 'Interface/InterfaceInterface.php' => 'Widget/WidgetInterface.php',
				$relative === 'Interface/InterfaceTrait.php' => 'Widget/WidgetTrait.php',
				$relative === 'Interface/WYSIWYGInterface.php' => 'Widget/Wysiwyg.php',
				str_starts_with($relative, 'Interface/') && str_ends_with($relative, 'Interface.php') => 'Widget/' . substr($relative, strlen('Interface/'), -strlen('Interface.php')) . '.php',
				default => $relative,
			};
			$expected[] = str_replace('\\', '/', $targetRoot) . '/' . $mapped;
		}

		$expected[] = str_replace('\\', '/', $targetRoot) . '/Internal/MetadataPath.php';
		$expected[] = str_replace('\\', '/', $targetRoot) . '/Plugin/UiPlugin.php';
		$expected[] = str_replace('\\', '/', $targetRoot) . '/Plugin/CyclePlugin.php';

		foreach ($expected as $targetFile) {
			self::assertFileExists($targetFile);
		}
	}
}
