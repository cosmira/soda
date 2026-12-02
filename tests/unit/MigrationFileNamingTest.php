<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Rules\Laravel\MigrationFileNaming;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class MigrationFileNamingTest extends TestCase
{
    #[TestWith(['database/migrations/0001_01_01_000000_create_tables.php'])]
    #[TestWith(['C:\\work\\database\\migrations\\2026_05_01_123456_add_country_code.php'])]
    #[TestWith(['database/seeders/CreateParcelTable.php'])]
    #[TestWith(['database/migrations/archive/CreateParcelTable.php'])]
    #[TestWith(['database/migrations/README.md'])]
    public function testAcceptsLaravelTimestampsAndIgnoresOtherFiles(string $path): void
    {
        self::assertSame([], iterator_to_array((new MigrationFileNaming)->checkPath($path)));
    }

    #[TestWith(['/app/database/migrations/prepare_parcels.php'])]
    #[TestWith(['database/migrations/2026_05_01_1234_prepare_parcels.php'])]
    #[TestWith(['database/migrations/2026_05_01_123456_PrepareParcels.php'])]
    public function testReportsMissingTimestampOrNonSnakeCaseDescription(string $path): void
    {
        $violations = iterator_to_array((new MigrationFileNaming)->checkPath($path));

        self::assertCount(1, $violations);
        self::assertSame('migration_file_naming', $violations[0]->rule);
        self::assertSame($path, $violations[0]->file);
        self::assertSame(1, $violations[0]->line);
    }
}
