<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use Cosmira\Soda\Rules\Laravel\BladeViewNaming;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class BladeViewNamingTest extends TestCase
{
    #[TestWith(['resources/views/billing-history/show.blade.php'])]
    #[TestWith(['resources/views/errors/404.blade.php'])]
    #[TestWith(['resources/views/vendor/mail/Shipping_Notice.blade.php'])]
    #[TestWith(['resources/views/components/⚡ship-order/panel.blade.php'])]
    #[TestWith(['resources/views/pages/⚡track-parcel.blade.php'])]
    #[TestWith(['C:\\work\\resources\\views\\billing-history\\show.blade.php'])]
    #[TestWith(['resources/views/Shipping_Notice.php'])]
    #[TestWith(['app/resources/not-views/Shipping_Notice.blade.php'])]
    public function testAcceptsConventionalOrOutOfScopeViews(string $path): void
    {
        self::assertSame([], iterator_to_array((new BladeViewNaming)->checkPath($path)));
    }

    #[TestWith(['/app/resources/views/billing-history/OrderDetails.blade.php'])]
    #[TestWith(['resources/views/billing_history/show.blade.php'])]
    #[TestWith(['resources/views/components/⚡ship_order.blade.php'])]
    #[TestWith(['C:\\work\\resources\\views\\BillingHistory\\show.blade.php'])]
    public function testReportsTheViewPathWhenNamesDoNotUseKebabCase(string $path): void
    {
        $violations = iterator_to_array((new BladeViewNaming)->checkPath($path));

        self::assertCount(1, $violations);
        self::assertSame('blade_view_naming', $violations[0]->rule);
        self::assertSame($path, $violations[0]->file);
        self::assertSame(1, $violations[0]->line);
    }
}
