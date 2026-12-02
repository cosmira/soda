# blade_view_naming

Report Blade view paths that depart from kebab-case. This rule belongs to the
opt-in [Laravel section](../LARAVEL.md).

## Why

Consistent file and directory names make it easier to find a view from a call to
`view('payment-methods.card-list')`. Use lowercase letters and digits, with single
hyphens between words. The rule checks each segment below `resources/views/`.
See [Naming conventions](https://mayahi.net/books/clean-code-in-laravel/naming-conventions#views).

## Examples

```text
Reported: resources/views/PaymentMethods/card_list.blade.php
Accepted: resources/views/payment-methods/card-list.blade.php
Accepted: resources/views/errors/404.blade.php
```

The rule accepts the leading lightning bolt character in Livewire names such as
`resources/views/components/⚡card-list.blade.php`. It skips published package
views under `resources/views/vendor/`. Sources include the
[Livewire file convention](https://livewire.laravel.com/docs/4.x/components#how-file-paths-map-to-component-names)
and [Laravel package overrides](https://laravel.com/docs/13.x/packages#overriding-package-views).

## Configuration

```php
<?php

use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Laravel\BladeViewNaming;

return Soda::configure()
    ->withPaths(['resources/views/'])
    ->with([new BladeViewNaming()]);
```

## Related rules

- [config_file_naming](config_file_naming.md) checks Laravel configuration filenames.
