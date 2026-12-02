# config_file_naming

Report PHP files directly under `config/` whose names depart from snake_case.
This rule belongs to the opt-in [Laravel section](../LARAVEL.md).

## Why

Laravel uses the filename as the first segment of a configuration key. Match
names such as `payment_limits.php` with calls to `config('payment_limits.daily')`.
See [Naming conventions](https://mayahi.net/books/clean-code-in-laravel/naming-conventions#config-files).

## Examples

```text
Reported: config/paymentLimits.php
Accepted: config/payment_limits.php
```

## Configuration

```php
<?php

use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Laravel\ConfigFileNaming;

return Soda::configure()
    ->withPaths(['config/'])
    ->with([new ConfigFileNaming()]);
```

## Related rules

- [blade_view_naming](blade_view_naming.md) checks Blade view paths.
