<?php

declare(strict_types=1);

namespace Tests\ON\Data\ORM\Foundation;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tests\ON\Data\Smoke\Support\SqliteMemoryHarness;

#[RequiresPhpExtension('pdo_sqlite')]
final class StdClassRepresentationTest extends TestCase
{
	public function testUntrackedStdClassRequiresAnExplicitWriteTarget(): void
	{
		$session = SqliteMemoryHarness::create()->database->session();

		$this->expectException(InvalidArgumentException::class);
		$this->expectExceptionMessage('Untracked DTO requires a collection or RepresentationSchema');

		$session->update(new stdClass());
	}
}
