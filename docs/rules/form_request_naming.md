# form_request_naming

Report named classes that directly extend Laravel's `FormRequest` and depart
from PascalCase or the `Request` suffix. This rule belongs to the opt-in
[Laravel section](../LARAVEL.md).

## Why

Names such as `UpdateDeliveryWindowRequest` identify the operation and validation
boundary when you read a controller signature. The rule resolves aliases of
`Illuminate\Foundation\Http\FormRequest`, so a project's import style can stay
consistent with its other classes. See the [book convention](https://mayahi.net/books/clean-code-in-laravel/naming-conventions#form-requests)
and [Laravel form requests](https://laravel.com/docs/13.x/validation#creating-form-requests).

## Examples

```php
use Illuminate\Foundation\Http\FormRequest;

// Reported.
class DeliveryWindowInput extends FormRequest {}

// Accepted.
class UpdateDeliveryWindowRequest extends FormRequest {}
```

## Configuration

```php
<?php

use Cosmira\Soda\Config\Soda;
use Cosmira\Soda\Rules\Laravel\FormRequestNaming;

return Soda::configure()
    ->withPaths(['app/'])
    ->with([new FormRequestNaming()]);
```
