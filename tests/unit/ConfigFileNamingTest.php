<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Rules\Laravel\ConfigFileNaming;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class ConfigFileNamingTest extends TestCase
{
    #[TestWith(['config/shipping_rates.php'])]
    #[TestWith(['C:\\work\\config\\broadcasting.php'])]
    #[TestWith(['app/Config/ShippingRates.php'])]
    #[TestWith(['config/translations/ShippingRates.php'])]
    #[TestWith(['config/ShippingRates.json'])]
    public function testAcceptsSnakeCaseAndIgnoresOtherFiles(string $path): void
    {
        self::assertSame([], iterator_to_array((new ConfigFileNaming)->checkPath($path)));
    }

    #[TestWith(['/app/config/ShippingRates.php'])]
    #[TestWith(['config/shipping-rates.php'])]
    public function testReportsConfigurationFilesWithNonConformingNames(string $path): void
    {
        $violations = iterator_to_array((new ConfigFileNaming)->checkPath($path));

        self::assertCount(1, $violations);
        self::assertSame('config_file_naming', $violations[0]->rule);
        self::assertSame($path, $violations[0]->file);
        self::assertSame(1, $violations[0]->line);
    }
}
