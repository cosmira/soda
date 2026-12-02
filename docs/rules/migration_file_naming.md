# migration_file_naming

Report PHP files directly in `database/migrations/` whose names depart from
Laravel's generated naming format. This rule belongs to the opt-in
[Laravel section](../LARAVEL.md).

## Why

Laravel uses a timestamp in each migration filename to order migrations. Follow
the `YYYY_MM_DD_HHMMSS_` prefix with a snake-case description of the change.
See [Generating migrations](https://laravel.com/docs/13.x/migrations#generating-migrations).

## Examples

```text
Reported: database/migrations/addDeliveryWindow.php
Accepted: database/migrations/2026_06_02_120000_add_delivery_window_to_orders.php
```

## Configuration

```php
<?php

use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Laravel\MigrationFileNaming;

return Soda::configure()
    ->withPaths(['database/migrations/'])
    ->with([new MigrationFileNaming()]);
```
