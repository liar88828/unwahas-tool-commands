# unwahas/tool-commands

A modern PHP library with Laravel Artisan code quality, architecture, and Inertia/Blade/DTO scanner commands (Laravel 10, 11, 12, and 13).


## Requirements

- PHP 8.1+
- Laravel 10.x / 11.x / 12.x / 13.x
- Composer

## Installation

```bash
composer require unwahas/tool
```

Laravel will automatically discover `Unwahas\Tool\ToolServiceProvider` and the `Tool` facade, and register all Artisan commands.

### Publish Configuration (Optional)

```bash
php artisan vendor:publish --tag="unwahas-tool-config"
```

By default, commands invoked with `--result` write output files to `storage/app/tool-results` in the host application. You can override this in `config/unwahas-tool-config.php` (`result_path`) or via the `UNWAHAS_TOOL_RESULT_PATH` environment variable.

## Available Artisan Commands

| Command | Description |
| :--- | :--- |
| `php artisan find:blade-class` | Scan Blade files for referenced classes/routes in leading comments |
| `php artisan find:file-lines` | List PHP files exceeding a maximum line count |
| `php artisan find:fun` | Find snake_case Eloquent relation methods in `app/Models` and their usages |
| `php artisan find:data-doc` | Report `Collection`/array promoted props without `@param` (`--fix` supported) |
| `php artisan find:dto` | Verify Inertia pages, generated TypeScript DTOs, backend `->through()` transforms, and Spatie Data classes |
| `php artisan find:dto-ts` | Find Spatie Data DTOs missing `#[TypeScript]` or `#[LiteralTypeScriptType]` / `#[TypeScriptType]` |
| `php artisan find:enum-filter` | Check that controllers using `requestFilter()` use `FilterKey` enums and optionally have unit tests covering them |
| `php artisan find:enum-sort` | Check that controllers using `requestFilter()` use `SortColumn`/`FilterKey` enums and optionally have unit tests for allowed sorts and filters |
| `php artisan find:helper` | Find non-component helper functions and inline transformation helpers inside view/page files |
| `php artisan find:layout` | Find Inertia pages without a valid `Page.layout` breadcrumb definition |
| `php artisan find:log` | Report models that do not use the `LogsActivity` trait |
| `php artisan find:logging` | Find leftover JS `console.*` logs and PHP `Log::*` calls outside catch blocks |
| `php artisan find:model-optimize` | Find static `Model::with(...)` eager loads without column select |
| `php artisan find:optimize` | Find `->with()` / `->load()` / `->loadMissing()` eager loads without column select |
| `php artisan find:response` | Scan controllers for non-standard JSON responses |
| `php artisan find:sort` | Check sortable headers (`<x-sort-th>` / Inertia `<TH field>`) against `allowedSorts` and tests |
| `php artisan find:table` | Find Inertia list props whose table has no `.length === 0` empty-state |
| `php artisan find:test` | Find unit/feature test methods calling a given method or scan Controllers/Services for coverage |
| `php artisan find:text` | Find Tailwind text sizes smaller than N (`px` or `rem`) |
| `php artisan find:tryCatch` | Report methods that have no `try/catch` block |
| `php artisan find:inertia-props` | Scan and update Inertia React `Props` types |

### Preview Mode (`--preview`)

Commands that modify files or write `--result` output support `--preview` (via `HandlesPreview`) to inspect `file:line` locations without making any changes on disk:

```bash
php artisan find:fun --preview
php artisan find:data-doc --fix --preview
php artisan find:dto-ts --preview
php artisan find:inertia-props --preview
php artisan find:sort --test-fix --preview
php artisan find:test --test:check --preview
php artisan find:helper --result --preview
```

## Usage

### Standalone PHP

```php
<?php

use Unwahas\Tool\Example;

$example = new Example();
echo $example->greet('World'); // Hello, World!
```

### In Laravel (Facade)

```php
<?php

use Unwahas\Tool\Facades\Tool;

echo Tool::greet('Laravel'); // Hello, Laravel!
```

## Development

Install development dependencies:

```bash
composer install
```

Run all quality checks (code style, static analysis, tests):

```bash
composer check
```

Run tests with PCOV code coverage (requires `ext-pcov`):

```bash
composer test:coverage
```

## License

MIT. See [LICENSE](LICENSE) for details.
