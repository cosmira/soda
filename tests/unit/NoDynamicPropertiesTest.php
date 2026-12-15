<?php

declare(strict_types=1);

namespace Cosmira\Soda\Tests;

use PHPUnit\Framework\TestCase;

final class NoDynamicPropertiesTest extends TestCase
{
    use ParsesPhpSnippets;

    public function testOnlyTheNativeAttributeAllowsDynamicProperties(): void
    {
        $this->assertRulePipeline(
            'no_dynamic_properties',
            'namespace App; #[AllowDynamicProperties] class Record {}',
            'namespace App; use AllowDynamicProperties as Flexible; #[Flexible] class Record {}',
        );
        $this->assertRulePipeline(
            'no_dynamic_properties',
            'use Vendor\Metadata\{AllowDynamicProperties as Flexible}; #[Flexible] class Record {}',
            'namespace App; #[\ALLOWDYNAMICPROPERTIES] class Record {}',
        );
    }
}
