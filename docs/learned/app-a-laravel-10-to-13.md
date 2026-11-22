# Learned from a real upgrade: app A, Laravel 10.48 → 13.43 and PHP 8.3 → 8.5 (2026-11-21)

A manual upgrade of a real app (171 routes, 269 feature tests, MariaDB), done to derive what the `upgrade` command must do. Each item ends with the rule for the tool.

## Before starting

1. **The working copy was 142 commits behind its remote.** Upgrading it would have wasted the work.
   Rule: `audit` checks `git rev-list HEAD..@{upstream}` (after a read-only `ls-remote` when no upstream is set) and warns.
2. **`composer.lock` was not committed.** A fresh clone resolves different versions than the developer runs.
   Rule: `audit` warns; `upgrade` refuses to start without a lock (or asks to commit it as the first upgrade commit).
3. **The app's tests run against the development database** (no `DB_*` in phpunit.xml, `DatabaseTransactions`). Safe here, destructive with `RefreshDatabase`.
   Rule: before running the app's tests, read phpunit.xml and the traits used; refuse to run `RefreshDatabase`/`DatabaseMigrations` tests against a database that is not a disposable copy.

## Composer

4. **Composer 2.9 blocks every Laravel 10.x and 11.x release** (security advisories, `block-insecure`). An intermediate major can no longer be installed safely.
   Rule: the planner merges an intermediate major that has no installable secure release into the next one (10 → 12 here). Code rules are still applied per major, one commit each, so a regression can be bisected. Never pass `--no-security-blocking` by default. Implemented: `SecureReleaseChecker` + planner merge; `audit --allow-insecure-intermediate` keeps every major as a step (sandbox only).
5. **`"*"` constraints**: the audit proposed spatie/laravel-permission 6 → 8. The current major (6.25) already supported Laravel 12.
   Rule: for loose constraints, prefer pinning to the current major when it supports the target; propose the new major only when it is required.
6. **Conflicts between two app packages were missed**: the audit said phpunit 10 was fine, but collision 8.6+ conflicts with phpunit 10.5.6x.
   Rule: check the `conflict` entries of every proposed package version against the other proposed versions, not only against the framework. Align dev tools with the target skeleton (Laravel 12: phpunit ^11.5.3, collision ^8.6).
7. Successful constraint set: `php ^8.2`, `laravel/framework ^12.0`, `laravel/sanctum ^4.0`, `laravel/tinker ^2.10.1`, `spatie/laravel-permission ^6.0`, `yajra/laravel-datatables-oracle ^12.0`, `nunomaduro/collision ^8.6`, `phpunit/phpunit ^11.5.3`. One `composer update -W`, no other changes needed to boot.

## Code

8. **Duplicate route names.** Each task list had two GET routes with the same name: `/x-list/{$type}` (a typo, `$` inside the braces) and `/x-list`. Laravel 10 resolved the name to the last route; Laravel 12 resolves it to the first, so `route('admin.pending-tasks.list')` started throwing `UrlGenerationException` (41 failing tests). The `{$type}` routes were never linked to.
   Rule: detect duplicate route names in `route:list` before upgrading; report them in the audit. Fix by removing the route the name did not resolve to on the old version (behavior-preserving), never by renaming parameters (that changes which route wins).
   Also: `{$name}` in a route URI is always a mistake; flag it.
9. **Carbon 3** (`diffIn*` returns signed floats). 8 `diffInDays()` calls; tests covered none of them. A negative interval would have been saved as `repeat_times` in one place.
   Rule: wrap every `diffIn*()` result in `(int) abs(...)` (exact Carbon 2 semantics) unless already inside `abs()`. Operate on whole PHP expressions (AST/Rector), not regex: a regex replacing `{$x}` broke a PHP string interpolation on the first attempt.
10. Sanctum 4 still reads the old `verify_csrf_token` config key: no config change needed.

## Verification

11. Tests on the old version first (here 1 pre-existing failure), then on the new one; compare by test name. Only new failures are blamed on the upgrade.
12. Baseline compare after the upgrade: everything explained. Noise found and fixed in the tool: Laravel's own error pages are restyled by each major; debug query logs gain fields (`readWriteType`). Baselines are now re-normalized on compare, so old baselines benefit from new noise rules.
13. Intentional removals (item 8) show up as errors. Rule: `upgrade` records the routes it removed on purpose and reports them as expected, not as breakage.

## Laravel 12 → 13

14. Constraints from the official guide: `laravel/framework ^13.0`, `laravel/tinker ^3.0`, `phpunit/phpunit ^12.0` (the audit said phpunit 11 was enough: follow the guide's skeleton versions, not just "compatible"), plus `yajra/laravel-datatables-oracle ^13.0`, `php ^8.3`. One `composer update -W`.
15. **PHPUnit 12 ignores doc-comment metadata silently.** Three `@dataProvider` tests ran with no data (3 errors) and 9 data-set runs disappeared: 269 → 260 tests, with no warning about the missing ones.
    Rule: compare the test *count* before and after, not only failures. Convert `@test`, `@dataProvider`, `@depends`, `@group`… to attributes (`#[DataProvider('x')]` + `use PHPUnit\Framework\Attributes\DataProvider;`) before moving to PHPUnit 12. The PHPUnit 11 deprecation count ("PHPUnit Deprecations: 3") was the early signal.
16. Checked and not applicable here, but worth an automatic check: global helpers named `array_first`/`array_last` (PHP 8.5 and symfony/polyfill-php85 define them), `upsert()` with empty `uniqueBy`, objects stored in cache (`serializable_classes` defaults to false), `pagination::default` view names, `Js::from` output now unescaped Unicode, cache/Redis/session prefixes relying on framework fallbacks (here defined in the app's config: unchanged).
17. `Route::any()` now also accepts the HTTP `QUERY` method. The baseline reported every `any()` route as removed. Fixed in the tool: routes are paired by URI, gained methods are info, lost methods are errors.
18. yajra 13 quotes identifiers in its debug query log (`as \`aggregate\``). Fixed in the tool: backticks are dropped from logged SQL.

## PHP 8.3 → 8.5

19. **A package the audit never looked at blocked PHP 8.5**: `phpoffice/phpspreadsheet` 1.x (required by `maatwebsite/excel` 3.1) declares `php <8.5.0`. The only way forward was `maatwebsite/excel` 4 (released 4 days earlier).
    Rule (implemented): the audit reads the PHP constraint of every locked package, including indirect ones, and names the direct package that pulls it in.
20. **Resolving the lock under the new PHP made it unusable on the old one**: Composer on 8.5 picked Symfony 8 components (PHP ≥ 8.4). That forbids the safe rollout order (deploy the code on the current PHP, then switch PHP).
    Rule: during a PHP step, set `config.platform.php` to the lowest PHP the step must still run on (here 8.3.0) before `composer update`, then check `composer check-platform-reqs` under both PHP versions.
21. Laravel Excel 4: `collection(): \Illuminate\Support\Enumerable`, `styles(Worksheet $sheet): ?array` (return `null` when styling the sheet directly), `headings(): array` was already typed.
    **Binary exports are not covered by the baseline** (compared by content type only, and here both export routes already failed with id=1). Verified instead by rendering the export classes before and after and comparing cells, styles and column widths: identical on PHP 8.3 and 8.5.
    Rule: for apps with `maatwebsite/excel` or other file exports, the tool renders each export class with real ids before and after a step and compares the parsed content.
22. PHP 8.5 deprecation in the app: `PDO::MYSQL_ATTR_SSL_CA` in `config/database.php` → `(PHP_VERSION_ID >= 80500 ? \Pdo\Mysql::ATTR_SSL_CA : \PDO::MYSQL_ATTR_SSL_CA)` (as in the Laravel 13 skeleton, valid on both versions).

## Result

Laravel 10.48 / PHP 8.3, 80 known vulnerabilities → Laravel 13.43 / PHP 8.5, 0 vulnerabilities; audit urgency 100 → 0. 269 tests: the same single pre-existing failure before and after. Baseline: 94 responses unchanged except the 3 dead duplicate routes removed on purpose. 8 commits, one per concern.

## The `upgrade` command on the same app (end to end, from Laravel 10)

`bin/laravel-upgrader upgrade <copy> --php=8.3` redid the whole path unattended: 9 commits, tests (269) and baseline verified after every step, exit 0. What the first runs taught:

23. **A second duplicate route name**, missed by hand: two POST routes in `routes/api.php` named `admin.company.update-status`. On Laravel 10 the name led to `/api/billing/update-status`; on Laravel 12 it would lead to `/api/update-status`, another controller. Found by asking the booted app which route each name resolves to, instead of reading route files.
24. Removing `->name()` from the routes a name did not resolve to (instead of deleting them, as done by hand) keeps every URL reachable: the baseline shows 3 cosmetic changes (the sidebar highlights by route name) instead of 6 errors.
25. Matching a route to its definition by URI suffix needs the most specific match: `Route::get('/')` in a prefix group matches everything, `/update-status` is a suffix of `/billing/update-status`.
26. **Environment noise looks like a regression**: `style.css?time=<filemtime>` changed on all 64 pages of a fresh clone (new file times). Query strings on static files are now ignored. The run now also refuses to start when the baseline already differs before any change.
27. A rule that found nothing to change must say why: the first runs stopped later with 41 failing tests, and the reason (an ambiguous match) was only in the notes, which were not printed on failure. Notes and commits are now printed when the run stops.
