<?php

declare(strict_types=1);

namespace Cosmira\Soda;

use Cosmira\Soda\Analysis\Runner;
use Cosmira\Soda\Reporting\Violation;
use Cosmira\Soda\Rules\Laravel\FormRequestNaming;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FormRequestNamingTest extends TestCase
{
    #[DataProvider('declarations')]
    public function testFormRequestNaming(string $code, array $expected): void
    {
        $path = tempnam(sys_get_temp_dir(), 'soda-form-request-');
        file_put_contents($path, "<?php\n".$code);

        try {
            $violations = (new Runner)->check([$path], [new FormRequestNaming])->violations->all();
            $findings = array_map(static fn (Violation $finding): array => [$finding->rule, $finding->class, $finding->line], $violations);

            self::assertSame($expected, $findings);
        } finally {
            unlink($path);
        }
    }

    public static function declarations(): iterable
    {
        yield 'aliased direct parent' => [<<<'PHP'
            namespace Billing;

            use Illuminate\Foundation\Http\FormRequest as BillingInput;

            final class ExtendTrialInput extends BillingInput {}
            PHP, [['form_request_naming', 'Billing\ExtendTrialInput', 6]]];

        yield 'qualified direct parent' => [
            'class extend_trialRequest extends \Illuminate\Foundation\Http\FormRequest {}',
            [['form_request_naming', 'extend_trialRequest', 2]],
        ];

        yield 'valid descriptive suffix' => [<<<'PHP'
            namespace Billing;

            use Illuminate\Foundation\Http\FormRequest;

            final class ExtendTrialRequest extends FormRequest {}
            PHP, []];

        yield 'unrelated form request name' => [<<<'PHP'
            use OtherFramework\FormRequest;

            final class ExtendTrialInput extends FormRequest {}
            interface PaymentInput {}
            PHP, []];

        yield 'indirect parent' => [<<<'PHP'
            use Illuminate\Foundation\Http\FormRequest;

            class BillingRequest extends FormRequest {}
            final class ExtendTrialInput extends BillingRequest {}
            PHP, []];

        yield 'anonymous direct subclass' => [
            'return new class extends \Illuminate\Foundation\Http\FormRequest {};',
            [],
        ];
    }
}
