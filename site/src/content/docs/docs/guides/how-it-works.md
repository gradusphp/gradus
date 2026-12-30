---
title: How an upgrade works
description: How the plan is built, what happens in every step, and the rules Gradus applies on its own.
sidebar:
  order: 1
---

## The plan

One Laravel major at a time. PHP is raised only when the next major requires it, to the highest version both majors support, so every intermediate state is a supported combination. At the end PHP goes to the newest version the target supports among those out for at least six months, or to `--target-php` if you choose one (it must still receive security fixes). Release dates come from [Supported versions](/docs/reference/versions/).

Intermediate majors that have no release free of known vulnerabilities are crossed in the same step as the next one, for example `Laravel 8 → 12 (via 9, 10, 11)`: Composer refuses to install them, and they would never be deployed anyway. Code changes are still applied one major at a time, one commit each, so a regression can be traced to its major. To verify every major on its own, in a sandbox, pass `--allow-insecure-intermediate`.

Package checks use each package's Packagist metadata: its `illuminate/*` and PHP constraints, its conflicts, and the dependencies it shares with the target framework release. Clashes that only appear when the whole tree resolves are caught by a Composer dry run. A package whose JavaScript half you install with npm stays at a major that JavaScript understands: with an Inertia 1 or 2 client, `inertia-laravel` goes to 2, not to 3, which would leave every page blank in the browser. A package that others extend, like Filament, goes to the lowest major that every plugin of the app reaches: not to the newest one when a plugin stops before it.

An app can also use a package it never required, because another package brought it. When an update would take that package away, the app requires it itself from then on, and the final report lists it for review.

## Every step

1. **Rules that need the old version**, before anything moves (duplicate route names keep pointing to the route they resolve to today).
2. **Dependencies.** `laravel/framework`, the packages found incompatible, and the skeleton's tool versions, then one `composer update -W`. Composer never runs with `--no-security-blocking`.
3. **Code rules** for each major crossed. They edit the exact spots found through the PHP syntax tree, so diffs stay minimal; what they find but cannot change safely is listed for review.
4. **PHP steps** resolve the lock for the lowest PHP of the step and check that it installs on both versions, so the code can be deployed before the servers switch PHP. When no set of packages covers both ends (each release of `openspout/openspout` or `lcobucci/clock` runs on a few PHP versions only), the step is split: PHP 8.2 → 8.5 becomes 8.2 → 8.3 → 8.5.
5. **Verification**: migrations the step brought (a package's, or one your agent wrote) run first on the copy's database only, and the summary lists them to run in production with the deploy; then every class of the app is loaded (one that no longer loads is reported even when no page or test uses it; a test class is only listed to review), tests by name, baseline page by page, code still on a removed API, errors the app logged.
6. **Your AI agent**, if something broke and `--agent` is set. See [Your AI agent](/docs/guides/agent/).

The run stops at the first regression it cannot fix and leaves the branch with every commit so far. Tests that wipe the database (`RefreshDatabase`) only run against an in-memory database or with `--test-db-is-disposable`.

## What Gradus changes on its own

Rules make deterministic, behavior-preserving edits, each one its own commit. Every rule was found on a real app. They read Laravel's folders and the ones `composer.json` autoloads: modules in `packages/`, `Modules/` or elsewhere are the app's code too. The same goes for an app split into local packages (`path` repositories, such as `packages/*` or `app-modules/*`): what each of them requires moves in its own `composer.json` (also the module files Composer's merge plugin adds, as with nwidart/laravel-modules), and Gradus never proposes to remove them.

- **PHP deprecations with [Rector](https://getrector.com)**, compatibility rules only: implicitly nullable parameters (8.4), `"${var}"` (8.2), `utf8_encode()` (8.2), backticks (8.5)… Each fix is valid on the PHP the servers leave too. Rules that can change behavior are only proposed, as a diff.
- **Removed Laravel APIs with [rector-laravel](https://github.com/driftingly/rector-laravel)**, curated: Swift → Symfony mail (9), `$dates` → `$casts` (10), `$routeMiddleware` → `$middlewareAliases` (10), spatial columns (11)… Its `dispatch_now()` → `dispatch_sync()` is left out on purpose: `dispatch_sync()` serializes queued jobs, Gradus's own rule keeps them in the process.
- **Carbon 3**: `diffIn*()` now returns signed floats; calls are wrapped to keep Carbon 2's results. Amounts read from `config()` or `env()` (`addMinutes(config('x'))`) get an `(int)`: Carbon 3 refuses strings.
- **PHPUnit 12**: doc-comment annotations become attributes, without duplicating the ones already there.
- **PHP 8.5**: `PDO::MYSQL_ATTR_*` → `Pdo\Mysql::ATTR_*`, valid on older PHP too.
- **PHP 8.6**: `is_integer()`, `is_long()`, `is_double()` and `doubleval()`, now deprecated, → `is_int()`, `is_float()` and `floatval()`, which are the same functions. Listed for you to look at: a function of the app named like PHP's new `clamp()` (declaring it again stops the app), session handlers without `create_sid()` and `validateId()`, and the other deprecations found in the app's code.
- **Laravel 9**: `fideloper/proxy` and `fruitcake/laravel-cors` replaced by the framework's middleware; `facade/ignition` → `spatie/laravel-ignition`; the `password` validation rule → `current_password`; Vue events such as `@selected="…"` escaped from the new Blade directives; Postgres `schema` → `search_path`.
- **Sanctum 4, Cashier 15, Cashier Paddle 2, Telescope 5**: `ignoreMigrations()` goes, and an app that ran their migrations from `vendor/` gets its own copies.
- **Livewire 3**: the old defaults kept in `config/livewire.php` (components in `App\Http\Livewire`), `wire:model` → `wire:model.live`, `.defer` dropped, `@entangle` likewise, so fields keep updating; `emit()` and `dispatchBrowserEvent()` → `dispatch()`, with the listeners in JavaScript that now get their arguments in one list. What the code does not tell (data that may not be an array) is for the agent.
- **Jetstream 3**: the `<x-jet-…>` components the app uses become files of its own, as they were.
- **Passport 11**: `Passport::routes()` goes, the package registers its routes itself. **Passport 13**: the scope middleware have new names, the app's own middleware sets headers in a way that works on Passport's new responses, client secrets must be hashed, and encryption keys that other users can read are refused; Gradus fixes the copy's and lists the command for your servers.
- **Laravel 10**: `DB::raw()` passed to connection calls gets the SQL string; a `'path.public'` binding → `usePublicPath()`; `ulid()` keeps its column name; `Redirect::home()` → `route('home')`; the app's own log formatters and handlers take Monolog 3's `LogRecord`.
- **Laravel 11**: duplicate route names, Passport's migrations, `unsignedDecimal()` and friends → `decimal()->unsigned()`, `getDoctrineSchemaManager()` → the `Schema` facade (index, column and table checks, table names; `registerDoctrineTypeMapping()` removed), code that uses Doctrine's own objects found for the agent.
- **Laravel 12**: models keep ordered UUIDv4 keys (`HasVersion4Uuids as HasUuids`); `route('name', '')`, now an error, gives the same address as before.
- **Laravel 12 and 13**: an anchor passed to `route()` as a parameter (`route('jobs.show', [$job, '#tasks'])`) goes after the address. Laravel has encoded it since November 2026, so the link would open the page at its top, without any error. Redirects, `link_to_route()` and queries passed the same way (`'page=2'`) are covered too.
- **Filament 3, 4 and 5**: the changes of Filament's own upgrade script (`filament/upgrade`, at pinned versions and from your cache: nothing is added to the app), on the files that use Filament. The defaults it changed are listed to review. For Filament 3 Gradus also writes the panel provider from `config/filament.php`, with the plugins the app had, renames `canAccessFilament()` to `canAccessPanel()`, updates route names, texts and notifications in the app's own code, and declares the Create, Edit, View and Delete buttons Filament 2 added by itself; the views of Filament 2 the app had customized are listed; a theme of your own is left to you or your AI agent.
- **Property types**: a property an app class declares again gets the type its library parent now has (Filament 4's `$navigationIcon`), because PHP demands the same one. These signature rules, and Filament's own, also run on the local forks Gradus made, which are then installed again.
- **Jetstream 2 and later**: `navigation-dropdown` becomes `navigation-menu`, and the auth pages it now names come from its own stubs.
- **Cashier 13 and 15**: a migration renames the columns as their guides say (`stripe_plan` → `stripe_price`, `name` → `type`), only where the old ones are still there.
- **Carbon 3**: `formatLocalized('%d %B')` becomes `translatedFormat('d F')`, or `format()` where the app never calls `setlocale()`.
- **Laravel 11**: `AuthenticationException::redirectTo()` gets the request, in exception handlers that copied Laravel 10's `unauthenticated()`.
- **laravel-permission 5, 6, 7**: the permissions it keeps in the cache, in the old version's shape, are emptied on the copy, and the report says to run `permission:cache-reset` on the servers.
- **Laravel 13**: `array_first()`/`array_last()` helpers → `Arr::first()`/`Arr::last()` (also for PHP 8.5); the Bootstrap 3 pagination views' new names, published copies kept; observers a model registers in its `boot()` are registered right after it (`whenBooted()`), because Laravel 13 refuses a model created while its class boots; of the disks served at one address only the one Laravel 12 served keeps `'serve' => true`; `'image'` stays Intervention Image's, where Laravel's new image service would take its place and break `Image::make()`.
- **Contracts**: methods Laravel 9, 11 and 13 added to its interfaces are added to the app's own implementations, with the installed signature: an empty `rehashPasswordIfRequired()` for its user providers (no rehash, as before), the password column for `getAuthPasswordName()`.
- **Framework strings** reworded by a major keep the app's translation.
- **Return types** that libraries now declare are added to the app's overrides, or the class no longer loads; a method the library made public is made public too.
- **Constants in `config/`** that a package no longer has are replaced by the value they had.
- **Flysystem 3** (Laravel 9): `getMimetype()`, `getTimestamp()` and `getSize()` on a Storage disk become `mimeType()`, `lastModified()` and `size()`, `getDriver()->getAdapter()` becomes `getAdapter()`, and `Util::normalizePath()` becomes `WhitespacePathNormalizer`. **Laravel 10**: translation loaders extending `FileLoader` call `loadPaths()`. **Packages and tests**: laravel-dompdf's `Facade` becomes `Facade\Pdf`, and test selectors like `[checked=checked]` become `[checked]` for DomCrawler's HTML5 parser. These rules were first proposed by an agent, during an upgrade of BookStack.
- **Parameters** that libraries add to a method the app overrides (`createTestResponse($response, $request)` in Laravel 11, `validated($key, $default)`, `touch($attribute)`…) are added to the override, optional: its code ignores them, as before, and every existing call keeps working.
- **Packages** renamed or abandoned are replaced by their successor, unless the app uses them and the successor has another API: then they stay at a compatible release, or you decide. An abandoned package that still has a release for the new Laravel stays, and is listed for review. `laravelcollective/html` becomes `konekt/html`, the same code kept up to date, also when it came through another package. Composer plugins the lock uses are allowed.
- **Livewire 2 → 3**: for what the rules leave, instructions to your agent, and a check that no removed API is left.
- **A safety net**: if a rule would leave a PHP file that no longer parses, the file goes back as it was and is listed for review.

The full, generated list is in [Rules and data](/docs/reference/rules/). Every item of the official Laravel 9–13 upgrade guides, and who covers it, is in [Laravel upgrade guides](/docs/reference/upgrade-guides/): what no rule can change safely (a behavior that changed, an API used in a way no rule can rewrite) is looked for in your code after each step and listed for review, without stopping the upgrade. New rules come from upgrades like yours: when your agent fixes something every app would need, [you can propose it](/docs/guides/contributing-rules/).

## At the end

Deprecated code left for the final PHP is found with `php -l` (nothing of the app runs): it works today and breaks on the next major PHP. The test user is removed. The summary lists everything to review.
