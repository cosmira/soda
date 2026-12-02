# Laravel conventions

Use Soda's opt-in Laravel checks to keep names predictable across an application.

## Configure Soda

Add the Laravel checks and their paths to `soda.php` in your project root.

```php
<?php

use Cosmira\Soda\Config\RuleCatalog;
use Cosmira\Soda\Config\Soda;

return Soda::configure()
    ->withPaths(['app/', 'config/', 'database/migrations/', 'resources/views/'])
    ->with(RuleCatalog::checks('laravel'));
```

Run the check from the project root.

```bash
vendor/bin/soda quality
```

To run the standard PHP checks alongside Laravel checks, also call
`->with(RuleCatalog::standard())` in the configuration.

## Rules

| Rule | Convention | Example |
| --- | --- | --- |
| [Blade view naming](rules/blade_view_naming.md) | Kebab-case filenames and directories | `resources/views/payment-methods/card-list.blade.php` |
| [Config file naming](rules/config_file_naming.md) | Snake-case PHP filenames in `config/` | `config/payment_limits.php` |
| [Form request naming](rules/form_request_naming.md) | PascalCase class names ending in `Request` | `UpdateDeliveryWindowRequest` |
| [Migration file naming](rules/migration_file_naming.md) | Timestamp followed by a snake-case description for PHP files directly in `database/migrations/` | `database/migrations/2026_06_02_120000_add_delivery_window_to_orders.php` |

Soda checks Blade view paths without parsing the templates as PHP. The view rule
accepts numeric error views and Livewire's leading lightning bolt character.
It also skips published package views under `resources/views/vendor/`.

To select rules individually or exempt a path, see [Configuration](SODA_PHP_CONFIG.md#per-rule-exclusions).
The conventions draw on [Clean Code in Laravel](https://mayahi.net/books/clean-code-in-laravel/naming-conventions).
