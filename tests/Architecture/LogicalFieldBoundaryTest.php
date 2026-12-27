<?php

declare(strict_types=1);

namespace Tests\ON\Data\Architecture;

use ON\Data\Definition\Collection\CollectionInterface;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

final class LogicalFieldBoundaryTest extends TestCase
{
	public function testCollectionExposesDefinitionOwnedFieldAliasesWithoutRawMap(): void
	{
		self::assertTrue(method_exists(CollectionInterface::class, 'fieldAliases'));
		self::assertFalse(method_exists(CollectionInterface::class, 'getFieldAliases'));
	}

	public function testDomainCodeDoesNotTranslateStorageNames(): void
	{
		$root = dirname(__DIR__, 2) . '/src/';
		$forbidden = '/\b(?:getColumnValues|getColumn|getPrimaryKeyColumns|getUniqueKeyColumns|getFieldNameByColumn|mapRowFromColumns|hasColumn|collectionFieldColumn|commandColumn|recordColumns|mapFieldsToColumns)\s*\(/';
		foreach (['Record', 'Behavior', 'ORM/Planning', 'ORM/Sync', 'ORM/Relation', 'ORM/Reconciliation', 'ORM/Representation', 'ORM/Behavior', 'ORM/Write'] as $directory) {
			foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . $directory)) as $file) {
				if ($file->getExtension() !== 'php') {
					continue;
				}
				$source = file_get_contents($file->getPathname());
				self::assertDoesNotMatchRegularExpression($forbidden, $source, $file->getPathname());
			}
		}
	}
}
