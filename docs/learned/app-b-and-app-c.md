# Learned from two more apps: app B (Laravel 10) and app C (Laravel 9) — 2026-11-21

Both are typical freelance apps: no real tests (two skeleton example tests each), so the baseline is the only safety net. Both run on a copy of their local MySQL database in the sandbox, with mail and outgoing services disabled.

## Recording a baseline

1. **GET routes that sign the user out.** App B's `RegisterController` constructor calls `Auth::logout()` on `/register` and `/completeSignup`, and `/completeResetPassword` does the same: everything recorded after them was a login redirect. `baseline:record` now finds the page that ended the session (signs in again, visits each suspect, checks the session) and says which one to exclude. Sign-up, invitation, email-confirmation and reset-password pages are excluded by default.
2. **GET routes that switch the user**: `impersonate/take/{id}` (lab404/laravel-impersonate). Excluded by default.
3. **Password fields without `type="password"`**: Breeze-style forms with a show-password toggle set the type from Alpine (`:type="show ? 'password' : 'text'"`). The login now also recognizes bound types and fields named `password`.
4. **Noise found**: CSRF tokens in inline JS on pages without the csrf meta tag; Livewire component ids (also inside `Livewire.find('…')` and `wire-end` comments), checksums and `htmlHash`; `uniqid()` values in `wire:key` and Alpine event names (recognized by their time prefix); own absolute URLs inside JSON.
5. A page whose content changes over time can differ before any change: the upgrade now compares twice before starting and only stops for pages that differ both times.

## Upgrading

6. **App B**: Laravel 10 → 13, PHP 8.3 → 8.5, unattended. `composer.lock` was not committed (again). Three duplicate route names (`home`: `/` and `/home`; `manageText` and `manageEmail`: with and without `{page}`).
7. **Removing a duplicate route's name changes pages**: App B's `/manageEmail` lost its active menu entry and its language links, built from `Route::currentRouteName()`. The rule now moves the definition the name resolves to before the others (only when safe), so every route keeps its name.
8. **App C**: Laravel 9 / PHP 8.1 → stops at Laravel 12 with 4 pages in error. Cause: Livewire 2 → 3 (10 components, `$this->emit()` ×23, `wire:model.lazy/.defer/.bounce` ×88). A real migration, not a version bump: the tool detects it and stops; this is what the agent loop is for (Livewire ships `php artisan livewire:upgrade` for part of it).
9. **Smallest jump**: the first run proposed Livewire 4 for Laravel 12; now the lowest major that supports the target is chosen (3), with fewer breaking changes per step.
10. **PHP steps must not churn**: a full `composer update` in the PHP 8.1 → 8.2 step moved 266 package versions and republished Livewire assets. Now nothing moves if the lock already installs on the new PHP; otherwise only the blocking packages.

## Audit checks these apps suggest (roadmap)

- API keys read with `env()` outside `config/`: once `php artisan config:cache` runs, `env()` returns null there, so every key comparison fails.
- Routes pointing to controller methods that do not exist, and views that are referenced but missing.
- Database dumps (`*.sql`) in the project root, downloadable when the web root is not `public/`; debug and test routes left in production code.

## Regression caught by rerunning the other apps

11. "Lowest major that supports the target" picked `yajra/laravel-datatables-oracle` **1.5** for app A: an ancient release with no `illuminate/*` requirement looks compatible with everything. Four DataTables endpoints returned 500. The smallest jump is now searched only among majors above the installed one. Rule for the project: every change to the planner or the rules is rerun on all sandbox apps (apps A, B and C) before it is kept; these runs become the fixture CI of roadmap item 7.

## Agent loop: App C Livewire 2 → 3 (2026-11-21)

12. **The agent migrated Livewire 2 → 3 unattended.** `upgrade --agent=claude` crossed Livewire 3 in the Laravel 9 → 12 step and found 168 places using the removed API (`data/migrations.json`). Claude Code changed 67 files in three attempts, and only then did tests, baseline and the residue check pass. The tool committed that as one commit of its own. The result: `emit()` and `dispatchBrowserEvent()` became `dispatch()` with named arguments; `wire:model` became `.live` (the v2 behavior), `.defer` was dropped, `.lazy` became `.blur`; the second Alpine start in `resources/js/app.js` was removed; `config/livewire.php` was left alone, since namespace and layout already matched.
13. **Residue checks catch what the baseline cannot**: Livewire actions arrive by POST, so the recorded GET pages never call them. Code still using a removed API is reported as broken in the step itself.
14. **An agent will game the check if allowed**: to bring back `/livewire/livewire.js.map`, a Livewire 2 asset URL, it added a route to `routes/web.php`. Two fixes: pages of package routes that the new major no longer registers are not blamed on the app, and the task forbids adding routes only to make a recorded URL answer. A package's own pages that change (its JavaScript) are info, not changes to review.
15. **Livewire's own markup changes on every page with each major** (`wire:initial-data` → `wire:snapshot`/`wire:effects`, the `@livewireStyles`/`@livewireScripts` blocks, v3's `<!--[if BLOCK]>` markers and the indentation they shift). It is normalized away, as is `autocomplete="off"`, which Laravel 11+ adds to `@csrf`. What remains is the real change (e.g. `wire:model.lazy` → `.blur`).
16. **A PHP step can have no lock valid on both ends**: PhpSpreadsheet 1.x refuses PHP 8.5, and Laravel Excel 4 needs 8.3. PHP 8.2 → 8.5 is split into 8.2 → 8.3 → 8.5 automatically, based on the PHP the wanted release requires.
17. **A Laravel step after a PHP step must keep the lock's PHP floor**: it used to set `config.platform.php` to the new PHP (8.5), so the final lock no longer installed on 8.3. It now keeps the lower end of the last PHP step, unless the new major needs more.
18. **Resume works across a stop**: the run stopped in dependencies (item 16), was fixed in the tool, and `upgrade --resume` continued from that step on the same branch. The test user was removed at the end.
19. **The baseline ages**: a baseline recorded with a test user that was later removed shows that user's id in user lists, and "since N days" counters move. The run now checks the current version before creating the branch, so a stale baseline leaves nothing behind. A new test user takes the id of the previous one when it is free.
20. Changed pages are listed once, at the step where they first changed; their diffs are saved per step in `.laravel-upgrader/review/`.
