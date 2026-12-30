---
title: Known limits
description: What Gradus 0.1 does not do yet, where it needs your agent or you, and what it has been tested on.
sidebar:
  order: 4
---

Gradus 0.1 is a public preview. It never touches your project, only a copy of it, and it stops instead of guessing. These are the limits we know of, so you can tell before you start whether they matter for your app.

## Apps it upgrades

- **From Laravel 8 on.** An app on Laravel 5, 6 or 7 has to reach Laravel 8 first, following the [official upgrade guide](https://laravel.com/docs/8.x/upgrade). From there Gradus takes it to Laravel 13, and its PHP with it.
- **Laravel apps only.** Lumen, and projects that only use some `illuminate/*` components, are not upgraded.
- **Only the PHP side.** Front-end dependencies (npm, Laravel Mix, Vite) are not upgraded. The copy keeps the built assets it has, so pages look as they did. Moving from Mix to Vite is optional in Laravel and left to you.

## Where it needs your agent, or you

Rules handle what can be changed with the same behavior guaranteed: 38 of the 149 items in the official upgrade guides for Laravel 9 to 13, plus rector-laravel, Composer and data for most of the others ([the full table](/docs/reference/upgrade-guides/)). What no rule can change safely goes to [your AI agent](/docs/guides/agent/) with `--agent`, and the result is verified like any other change:

- **Doctrine DBAL removed in Laravel 11**: checks on tables, columns and indexes move to the `Schema` facade by themselves. Code that uses Doctrine's own objects (columns, types, foreign keys) must be rewritten.
- **Livewire 2 → 3**: fields (`wire:model`, `@entangle`) and the old defaults are converted by rules. So are events (`emit()`, `dispatchBrowserEvent()`, `Livewire.on()` in JavaScript), except where the code does not tell what they carry: those places are for your agent, which gets the migration instructions, or for you, and Gradus checks that no removed API is left.
- **Errors only your tests find**: anything a library changed that no rule covers yet. When your agent fixes one of them, Gradus offers to [propose it as a new rule](/docs/guides/contributing-rules/).

Without `--agent`, the run stops at the first of these, with every commit so far kept. You fix it in the copy and continue with `--resume`. All four public apps we test on (BookStack, Koel, Monica and Akaunting) stop at Laravel 8 → 12 without an agent.

Some things are **listed for review, never changed**:

- Forms opened between the cells of a table row, in apps whose tests submit forms: browsers cope, but on PHP 8.4 or later the tests no longer find their fields.
- Behavior Laravel changed on purpose, such as the HTTP client's default timeout or `->change()` migrations. These appear under "Review before merging".
- Optional parameters declared before required ones, which PHP 8 deprecates. Fixing them changes the order of the parameters, and so every call.

## What the checks see

- **Pages answered to GET requests.** The [baseline](/docs/guides/baseline/) compares every safe GET page, signed in as a test user. Forms that post, background jobs, scheduled commands and the mails they send are checked only by your tests.
- **Data that belongs to one user.** The test user has the permissions of the user it copies, not its records. In an app where each person sees only their own data (personal finance, a social network), pages about someone else's records answer 404 and lists are empty: they are compared, but they prove little. Pass `--sign-in-as=<id, email or username>` to `init` there.
- **Apps with a subdomain per customer.** Pages on a fixed domain (`admin.yourapp.com`) are opened, but pages that exist only on a customer's subdomain (`acme.yourapp.com`, as with stancl/tenancy) cannot be opened or compared. Record the others with `init --no-login`, and rely on the app's tests for the rest.
- **Outside services are off in the copy.** Mail goes to the log, queues run in the process, and keys for payments, maps and push services are blank. Pages that depend on them differ from production in the same way before and after the upgrade, so they are compared, but they are not proof that the integration works.
- **Tests that wipe the database** (`RefreshDatabase`) run only against an in-memory database, or with `--test-db-is-disposable` when the copy's database is one you can lose. Otherwise Gradus refuses to start (`doctor` warns about it first), so set up a test database in `phpunit.xml`.

## Not yet: cleanup and database settings

Gradus replaces abandoned packages and removes those Laravel absorbed, but it does not yet look for what an old app no longer uses.

These are the next things planned:
- **Broken routes and unused packages.** Routes pointing to code that no longer exists are listed, and unused packages are found conservatively. The packages are removed before the upgrade only if you ask, each one verified.
- **Database settings** that weaken safety or block a server upgrade are reported: strict mode off, `utf8` instead of `utf8mb4`, removed MySQL flags.
- **Later**, probably dead code is reported and removed only where you choose, and strict mode is tried on the copy.

The order may change with your feedback: [open an issue](https://github.com/gradusphp/gradus/issues) to tell us what you need.

## PHP 8.6

Upgrades end on **PHP 8.5** unless you ask for more. Gradus picks the newest PHP that has been out for at least six months, because many packages need that time to support it. PHP 8.6 came out in November 2026.

To go to PHP 8.6 now, pass `--target-php=8.6` to `audit`, `doctor` and `upgrade`. In December 2026 we tried it on the 13 test apps that finish without an agent: ten finished, and three were stopped by packages that were not ready (`ezyang/htmlpurifier`, `brianium/paratest` with the PHPUnit the app uses, `hoa/consistency`). When a package stops it, Gradus names it, and the commits up to PHP 8.5 are done.


## Databases

`init --copy-database` copies MySQL, MariaDB and SQLite databases. For PostgreSQL and SQL Server, copy the database yourself and pass it with `--db-database`. The test apps run on MySQL and SQLite: PostgreSQL is supported, but it has not been tried on a real app yet.

## Platforms

- **macOS and Linux** are the tested platforms. The nine test apps are upgraded on macOS, and BookStack and Koel on Linux every week, in CI.
- **On Windows, Gradus runs in [WSL 2](https://learn.microsoft.com/windows/wsl/install)**, which is Linux inside Windows, with the same install command. We test it on Ubuntu, not inside WSL itself. Running directly on Windows (PowerShell) is not supported yet: most rules read paths the Unix way and would miss code.

## What it has been tested on

Before every release, Gradus upgrades nine real apps with the release build itself (the `.phar` you install). Five of them are private apps, and four are public: BookStack, Koel, Monica and Akaunting. They start on Laravel 8 to 12 and PHP 7.4 to 8.5. Your app is different from all of them. If Gradus stops where it should not, or changes something it should not, please [open an issue](https://github.com/gradusphp/gradus/issues): that is how this list gets shorter.

Before 0.1.0 we also ran it, with rules alone, on hundreds of public apps from GitHub: [every result](/docs/reference/tested-apps/), including where it stopped and what the figures do not prove.
