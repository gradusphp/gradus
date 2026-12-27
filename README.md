# Gradus PHP

Audit and upgrade legacy Laravel applications **and** their PHP version, one safe step at a time, using the AI coding agent you already have (Claude Code, Codex, Gemini CLI, OpenCode).

> Status: early development (0.1.0). Tested end to end on real Laravel 8, 9, 10 and 12 apps, including four open-source ones (BookStack, Koel, Monica, Akaunting) taken from Laravel 8 to 13 and PHP 8.5. Apps that use packages without a rule may stop and need your agent or a manual fix.

![gradus upgrade on BookStack v21.12: from Laravel 8 on PHP 8.1 to Laravel 13 on PHP 8.5 in one run](docs/demo.gif)

<sub>BookStack v21.12 upgraded in one run: 19 minutes from `init` to the last step, 5 of them the AI agent's. Real output, waits cut. The whole recording, with pause, chapters and speed, is on the site's home page. BookStack is an open-source project by Dan Brown (MIT). Not affiliated with Gradus.</sub>

## Why

Old Laravel apps are a security problem: Laravel 10 lost security fixes in February 2025, and every major also needs a newer PHP. Upgrading means crossing several majors, raising PHP in the right order, and replacing packages, usually on apps with no real tests. gradus plans that path, checks every package against the target, lists known vulnerabilities, and runs each step with a behavioral check before moving on.

- **Runs locally.** Your code never leaves your machine, except what your own AI agent sends to its provider.
- **Bring your own agent.** AI work runs on your Claude, ChatGPT or Gemini plan or API key. Gradus never sees your credentials.
- **Deterministic first.** Composer, Packagist metadata and AST rules do the mechanical work; the agent handles what rules cannot, and its work is verified like any other change.

## Install

Requires PHP 8.3+ and git. Composer is not needed: Gradus runs its own, at the version it was tested with (`data/composer.json`, downloaded once and checked against its SHA-256), so every machine resolves dependencies the same way; `--composer=/path` uses another one. The app being upgraded can run on an older PHP: `gradus php:install` installs the versions and extensions its plan needs with your package manager (Homebrew, apt, dnf, winget), after showing the commands and asking, and Gradus finds the PHP binaries it needs (Homebrew and Valet, Herd, Debian/Ubuntu `php8.x` packages, or `--php-binary=8.1=/path/to/php`).

**One command (recommended).** It checks PHP 8.3+ and git (offering to install what is missing), downloads `gradus.phar` from the latest release, verifies its SHA-256 and its signature (releases are signed offline by a maintainer, with a key that never reaches GitHub) and puts `gradus` on your PATH, without sudo:

```bash
curl -fsSL https://github.com/gradusphp/gradus/releases/latest/download/install.sh | sh   # macOS, Linux
irm https://github.com/gradusphp/gradus/releases/latest/download/install.ps1 | iex        # Windows PowerShell (new; WSL 2 is the tested way)
```

The scripts are in [`install/`](install/), and each release carries them next to `gradus.phar`, so the script and the phar come from the same signed release and installing never depends on the website. By hand: download `gradus.phar`, `gradus.phar.sha256` and `gradus.phar.sig` from the [latest release](../../releases/latest), check the checksum (and the signature with `bin/release-key verify gradus.phar`), and put the file on your PATH as `gradus`. On first run it unpacks itself once into `~/.cache/gradus/`.

**What it downloads and connects to.** Everything runs on your machine: no telemetry, your code and database are never uploaded. Gradus talks to Packagist (versions, compatibility, advisories), getcomposer.org (its own Composer, once), GitHub (only `self-update`, and `propose-rule` when you send a proposal) and your package manager (only `php:install`, after asking); Composer and Rector are kept in `~/.cache/gradus/`; your AI agent talks to its own provider under your account. The full list, for proxies and firewalls: [Requirements](https://getgradus.dev/docs/start/requirements/#what-gradus-downloads-and-what-it-connects-to).

**Updating.** `gradus self-update` installs the latest release (checksum and signature verified, the previous version kept); `--check` only tells whether there is one, `--rollback` goes back, `--to=0.2.0` picks a release. Gradus never checks for updates on its own.

**From source.**

```bash
git clone <repo> gradus && cd gradus
composer install
bin/gradus list                        # or build the phar: php -d phar.readonly=0 bin/build-phar
```

## Quick start

Gradus works on a **copy** of the app, never on the project you develop in or on a server. `init` makes that copy and only reads the project. Step by step, with what to expect: [docs/first-run.md](docs/first-run.md).

```bash
# 1. A working copy: git clone (pushing disabled), a .env with mail/queues/external services off,
#    a copy of the database, vendor/, a baseline of the pages signed in as a test user, and the checks
gradus init ~/code/myapp --copy-database --php=8.1   # --php: the PHP version production runs today; the path defaults to the current folder

# 2. What it takes: plan, incompatible packages, vulnerabilities, decisions ahead (read-only)
gradus audit ~/code/myapp-upgrade --php=8.1

# 3. Upgrade on a new branch, one commit per change, verified after every step
gradus upgrade ~/code/myapp-upgrade --php=8.1 --agent=claude   # --agent: optional, recommended

# 4. Paused for a decision, or stopped? Answer, or fix what it reports, then
gradus upgrade ~/code/myapp-upgrade --resume [--decide=<id>=<option>]

# 5. Bring the branch into the project (the upgrade exists only in the copy until then), review it, merge it
cd ~/code/myapp && git fetch ~/code/myapp-upgrade gradus/laravel-13:gradus/laravel-13

# 6. Remove the copy and the database init made for it (refuses while the copy holds work the project lacks)
gradus cleanup
```

**A project without git?** Putting it in git first is the better way (`git init && git add -A && git commit`, with `.env` and dumps in `.gitignore`). Otherwise `init --without-git` copies its files, leaving out packages, `.env` files, dumps, archives, keys, `storage/` and deployment settings (and lists them), and starts git in the copy only. At the end, `gradus export` writes the upgraded app into a new folder, with the full diff and the list of files added, changed and **deleted**; `cleanup` then takes the export as kept. Details: [first upgrade, a project without git](https://getgradus.dev/docs/start/first-upgrade/#a-project-without-git).

When it finishes, review the branch commit by commit (`.gradus/review/` has the page diffs to look at), merge it, deploy the code with the new migrations the summary lists, and only then switch the server's PHP. `cleanup` removes the copy only once every branch's last commit is on a branch or tag of the project, nothing is uncommitted and there is no stash; `--discard-upgrade` throws an upgrade away on purpose, after you type the folder name.

## Commands

```bash
# A working copy of a project, which is only read (see docs/first-run.md)
gradus init /path/to/app --copy-database --php=8.1
gradus init /path/to/app --copy-database --php=7.4 --without-git   # a project without git: its files are copied

# The upgraded app in a new folder, with the diff and the changed and deleted files (projects without git, deploys by upload)
gradus export /path/to/copy --to=/path/to/app-upgraded

# Rules your agent proposed for Gradus: read, edit, send as a GitHub issue (never without your yes)
gradus propose-rule /path/to/copy
gradus propose-rule /path/to/copy --new        # write one by hand

# Read-only audit: upgrade plan, package compatibility, vulnerabilities, risk scores
gradus audit /path/to/app --php=8.3            # --php = what production runs today
gradus audit /path/to/app --target=12           # stop at a given Laravel major
gradus audit /path/to/app --target-php=8.4        # end on a supported PHP that is not the newest
gradus audit /path/to/app -f markdown -o audit.md
gradus audit /path/to/app -f json               # for CI and agents

# Client report (PDF/HTML): plain language, technical appendix; --estimate adds the hours, --rate the amounts
gradus audit /path/to/app -f pdf --lang=it \
    --prepared-by="Your Agency" --client="Client Ltd" --logo=logo.png --rate=50

# Behavioral baseline, on a working copy served locally or on staging (never production)
gradus baseline:record /path/to/copy --url=http://myapp.test \
    --login-url=/login --login-user=test@example.com         # password asked, never saved
gradus baseline:record /path/to/copy --url=http://myapp.test \
    --login-url=/login --create-test-user                    # Gradus creates its own test user
gradus baseline:compare /path/to/copy           # exit code 1 if behavior broke
gradus test-user:remove /path/to/copy           # remove it (done automatically after upgrade)

# Is the copy ready to upgrade? Exit code 1 when something must be fixed first (--json for agents)
gradus doctor /path/to/copy --php=8.3 --agent=claude

# Verify a change made elsewhere (a Laravel Shift PR, a colleague's branch) against its base
gradus verify /path/to/copy --base=main -o verify.md

# One page of the copy as the test user: status now and before the upgrade, the errors it logged
gradus page /contacts/3 --path=/path/to/copy --php=/usr/bin/php8.5

# Install the PHP versions and extensions a copy's plan needs (shows the commands for this system, asks first)
gradus php:install --for=/path/to/copy

# AI agents found on this machine
gradus agents
gradus agents --test=claude

# Refresh Laravel/PHP release data from endoflife.date
gradus data:sync
```

The audit never modifies or executes the project: `composer audit` runs with `--no-plugins --no-scripts`. It contacts Packagist (package names and versions only).

## Upgrade

```bash
gradus upgrade /path/to/copy --php=8.3 --dry-run     # show the plan
gradus upgrade /path/to/copy --php=8.3               # apply it on a new branch
gradus upgrade /path/to/copy --php=8.3 -v            # also list every program it runs (-vv: their output)
gradus upgrade /path/to/copy --php=8.3 --target-php=8.4
```

Run it on a git working copy (a clone or a sandbox, never production) with a clean tree. It creates a local branch `gradus/laravel-<target>` (one for the whole run, with every major on the way as steps on it) and never pushes, pulls or touches remotes. Every change is its own commit:

1. **Before each Laravel step**, rules that need the old version (e.g. duplicate route names: the name keeps pointing to the route it resolves to today).
2. **Dependencies**: `laravel/framework`, the packages the audit found incompatible, and the skeleton's tool versions (`data/skeleton.json`, so `phpunit` and `collision` agree), then one `composer update -W`. Composer never runs with `--no-security-blocking`, except for an intermediate major you explicitly asked to stop on.
3. **Code rules** for each major crossed (Carbon 3 `diffIn*()`, PHPUnit 12 attributes, Laravel Excel 4 return types, PHP 8.5 `PDO::MYSQL_ATTR_*`). They edit the exact spots found through the PHP AST, so diffs stay minimal; what they find but cannot change safely is listed at the end.
4. **PHP steps** resolve the lock for the lowest PHP of the step (`config.platform.php`) and check it installs on both versions, so the code can be deployed before the server switches PHP. A package that refuses the new PHP is unblocked by moving the direct requirement that pulls it in.
5. **Verification after every step**: the app's tests, compared by name with the run before any change (only new failures count, and tests that silently stopped running are caught), and the baseline if one was recorded (Gradus serves the app with the step's PHP and signs in with `$GRADUS_LOGIN_PASSWORD`).

The run stops at the first regression and leaves the branch with every commit so far. Tests that wipe the database (`RefreshDatabase`) only run against an in-memory database or with `--test-db-is-disposable`.

Some package majors need code changes no version bump can make, such as Livewire 2 → 3 (`data/migrations.json`). Gradus also checks for code still using the removed API, which breaks even where the baseline cannot see it (Livewire actions sent by POST, for example), and the step fails while any remains.

### With your coding agent

```bash
gradus upgrade /path/to/copy --php=8.1 --agent=claude      # or codex, gemini, opencode
```

**Recommended.** Rules handle what is the same in every app; your agent fixes what is specific to yours, and most real apps have something. Without it, Gradus stops there and tells you what to fix.

With `--agent`, what rules cannot do goes to your own agent, through its official CLI, on your plan or API key:

- **Known migrations** the step crosses (Livewire 2 → 3): the agent gets the migration instructions and every place known to break.
- **Regressions after a step**: the agent gets what broke, the page diffs, the errors the app logged, the failing tests and the packages that moved.

Your AI agent only edits files; where its CLI lets Gradus allow single commands, it may also run the app's tests (with the step's PHP) to check its own work, and `gradus page /the/page` to see a page as the test user (its status now and before the upgrade, the errors it logged; the password stays with Gradus), besides the read-only commands it allows by itself. Anything it changes in `composer.json`, `composer.lock`, `.env`, `vendor/` or Gradus's folder is put back, and its commits are undone. Changes to tests and migrations are listed for review. Where the agent's CLI supports it, reading `.env` and Gradus's folder is denied too.

The agent's word is never taken: the step is verified again (tests, baseline, code left to migrate) after every attempt.

- **One cause at a time.** Hundreds of broken tests usually come from a handful of causes. Gradus groups the problems by cause (same error, numbers and paths left out) and gives the agent the biggest one first, with the others listed for context.
- **The packages' own upgrade notes.** For every package the step moved across a major, the sections of its `UPGRADE.md` between the old and the new major go with the task, so the agent follows the authors' list of breaking changes instead of guessing.
- **Progress, not a fixed number of tries.** An attempt that leaves fewer problems and no new one is kept and committed ("progress: 140 → 60 problems left"), so a later attempt cannot spoil it. An attempt that does not is taken back, and the next one works on another cause. The run stops after `--agent-patience` attempts in a row without progress (default 2), or `--agent-attempts` in all (default 10). `--resume` picks up from the last progress.
- **Quick checks.** After an attempt, the tests that failed run first; when none of them passes yet, the whole suite and the baseline are not run again for nothing.
- **Lean on your plan.** Each attempt is one session of your agent, on your plan or API key, so Gradus keeps it small: the task holds only the cause to fix and a line per other problem; the full report and the packages' notes are reference files (`.gradus-brief/`) the agent opens only when it needs them. The agent runs without your MCP servers, plugins, hooks and slash commands where its CLI allows it (they more than doubled the context of every turn, measured), keeping the model you set. Every attempt prints its time and tokens, and the run ends with the total.
- The model is your agent's own setting (Claude Code's `model`, Codex's config): Gradus never chooses one.
- Only the final, fully verified state ends the step, as a commit of its own. Tasks and answers are kept in `.gradus/agent/`.

### Verify a change made elsewhere

```bash
git checkout shift-12345            # a Laravel Shift pull request, a colleague's upgrade branch, a manual composer update
gradus verify . --base=main -o verify.md
```

`verify` checks a change Gradus did not make, with the same checks as `upgrade`: it installs the base's lock and runs the tests there, then installs the change's lock and compares the tests by name (new failures, tests that stopped running), the baseline (recorded on the base; pages that already differ on the base are not blamed on the change), code still using an API the change's packages removed, and errors the app logged. It also catches a lock that does not install on the PHP the change claims to support. Nothing is committed; the copy ends on the branch it was on. `-o` writes the report as Markdown, ready to paste into the pull request.

### Resume after a stop

```bash
gradus upgrade /path/to/copy --resume --agent=claude   # your AI agent gets the reported files, fixes them, and Gradus goes on
gradus upgrade /path/to/copy --resume                  # or: after fixing them yourself, committed or not
```

In a terminal Gradus asks whether your agent should fix it and go on, so a yes is enough; the commands are for later, or for where nobody can answer. The stop names the files to change and, under each one, the pages and actions that use it (from the app's routes), with the ones the baseline does not check.

The run's position is kept in `.gradus/upgrade-state.json`. If the stop was in verification, the uncommitted changes are verified as the fix, committed, and the run continues with the next step. If it was in dependencies, the step starts again.

### Decisions: Gradus never guesses on your product's choices

Some upgrades have no single right answer: a package with no release for the new Laravel, two packages that need different majors of a third one, a secure release that needs a newer PHP than the step runs on. Gradus does not pick for you. It pauses, explains what it found, lists the options with what each one changes for the app, its users and its security, and recommends one, saying why:

```
Decision needed: intervention/image 2 (no release since May 2022) or its current major

The packages for the new Laravel (laravolt/avatar) need intervention/image ^4.0; the app is on 2.x …

Options:
  * upgrade: Move to intervention/image ^4.0 and adapt the code that uses it
      · The app's Image:: calls are rewritten for the new API (by the coding agent, verified by tests and baseline)
      · Generated images (resized photos, avatars) can differ in bytes: the baseline will show those pages
  - stay: Stay on intervention/image 2: the packages that need a newer one are kept as local forks
      · intervention/image 2 gets no more fixes, and it decodes the images users upload

Recommended: upgrade — security first: intervention/image 2 no longer gets fixes and it decodes files users upload.
Choose with: gradus upgrade --resume --decide=intervention-image=upgrade (or another option).
```

- In a terminal the question is asked right there, the recommended option as default. With `-n`, in CI or from an agent, the run pauses and writes the same decision to `.gradus/decision.json`; answer with `--decide=<id>=<option>` (several at once when a step has several).
- `audit` lists the decisions it can foresee, so you can answer them before the run starts.
- Every answer is kept for `--resume`, written in the step's commit ("Decided by the owner") and in the final report, next to what was recommended.
- Recommendations follow one order: security first (no unmaintained code that handles user input), then packages maintained by their authors over forks, then fewer changes users can see, then less code to change.
- What the options can do: keep a package as a local fork (`packages/`, its Laravel and Symfony constraints widened), remove it, replace it with its successor, require a new major, run the step on a newer PHP (the servers switch with that deploy), keep a package none of whose releases is free of known vulnerabilities (the advisories are written in `composer.json` as accepted, and listed to review), wait for the fix of a security advisory published in the last 30 days (or accept it knowingly: Gradus never proposes to remove a package for one), and hand guidance to the coding agent for the code. Known cases live in `data/decisions.json`; `--fork-unmaintained` answers "fork" for every package without a release.

## What it knows how to upgrade

Rules make deterministic, behavior-preserving edits, each one its own commit; known migrations go to your agent with instructions and a check of what is left. Every rule was found on a real app.

| When | What Gradus does |
|---|---|
| Laravel 9 | `fideloper/proxy` and `fruitcake/laravel-cors` removed: `TrustProxies` and the HTTP kernel point to the framework's middleware, `HEADER_X_FORWARDED_ALL` becomes the skeleton's header list |
| Any step | `intervention/imagecache` (abandoned) removed: `Image::cache(function ($image) { … })` becomes a direct `intervention/image` call returning the same image data |
| Any step | A dev package that holds PHPUnit below what the new major's dev tools need (`dms/phpunit-arraysubset-asserts` vs Collision 8) is removed; the tests that used it are fixed like any failing test |
| PHP steps | Deprecated code fixed with [Rector](https://getrector.com), compatibility rules only (`data/rector.json`): implicitly nullable parameters (8.4), `"${var}"` (8.2), `utf8_encode()` (8.2), `get_class()` without arguments (8.3), backticks and `case …;` (8.5)… Each fix is valid on the PHP the servers leave too. Rules that can change behavior (`ldap_connect()` with a port, `null` to string functions) are only proposed, as a diff to review. Rector is installed on first use into `~/.cache/gradus`, never into the app, at the exact versions of `data/rector/composer.lock` (CI runs every rule on them; Dependabot proposes updates) |
| Laravel steps | Removed and renamed Laravel APIs fixed with [rector-laravel](https://github.com/driftingly/rector-laravel), curated (`data/rector.json`): Swift → Symfony mail methods (9), `assertDeleted()` (9), `$dates` → `$casts` (10), `$routeMiddleware` → `$middlewareAliases` (10), `expectsJobs()`/`withoutEvents()` → fakes (10), spatial columns (11), `VerifyCsrfToken` → `PreventRequestForgery` (13). Its optional modernizations are left out, and so is its `dispatch_now()` → `dispatch_sync()`: `dispatch_sync()` serializes queued jobs, Gradus's own rule keeps them in the process. `Request::get()` → `input()` is only proposed (`input()` also reads JSON bodies) |
| End of the upgrade | Deprecated code left for the final PHP, found with `php -l` (nothing of the app runs): it works today and breaks on the next major PHP |
| Laravel 11 | Doctrine DBAL removed: code that uses Doctrine's own objects (columns, types, foreign keys) is found and migrated to the `Schema` facade (by the agent, with the instructions) |
| Laravel 11 | `getDoctrineSchemaManager()` → the `Schema` facade, also through variables: index, column and table checks, table names; `registerDoctrineTypeMapping()` removed |
| Sanctum 4, Cashier 15, Cashier Paddle 2, Telescope 5 | `ignoreMigrations()` removed; an app that ran their migrations from `vendor/` gets them copied under the same names |
| Carbon 3 | `addMinutes(config('x'))` → `addMinutes((int) config('x'))`: Carbon 3 refuses the numeric strings `.env` gives |
| Passport 11 | `Passport::routes()` removed: Passport registers its routes itself; a call with arguments is listed |
| intervention/image 3 | Its Laravel provider and facade by their names in `intervention/image-laravel` |
| spatie/laravel-activitylog 5 | Its classes' new namespaces, the renamed methods, and the migration for its new column (the changes already logged move there) |
| spatie/laravel-permission 6 | `Spatie\Permission\Middlewares` → `Spatie\Permission\Middleware` |
| Livewire 3 | Livewire 2's defaults (components in `App\Http\Livewire`, layout, model binding) kept in `config/livewire.php` |
| Livewire 3 | `wire:model` → `wire:model.live`, `.defer` dropped, `@entangle` likewise: fields keep updating as with Livewire 2 |
| Livewire 3 | `emit()`, `dispatchBrowserEvent()`, `$emit()` and `Livewire.emit()` → `dispatch()`; `Livewire.on()` listeners take their arguments from one list; `livewire:load` → `livewire:initialized` |
| Jetstream 3 | The `<x-jet-…>` components the app uses, copied into `resources/views/components` as they were |
| Laravel 12 | `route('name', '')`, now an error, gives the same address as before |
| Laravel 10 | Monolog 3: the app's own log formatters, handlers and processors take a `LogRecord` instead of an array |
| Laravel 10 | A line break next to `as` in `@foreach` ("Malformed @foreach statement") becomes a space |
| Any step | Constants in `config/` that a package no longer has → the value they had; overrides of methods a library made public become public |
| Any step | A PHP file that a rule would leave unreadable goes back as it was, and is listed for review |
| spatie/laravel-permission 5, 6, 7 | Its cached permissions, kept in the old version's shape, are emptied on the copy; the report says to run `permission:cache-reset` on the servers |
| Filament 3 | The admin panel's provider, written from `config/filament.php` and registered; `canAccessFilament()` → `canAccessPanel()`; forms for Filament tables outside the panel; the plugins of the packages the app already required |
| Filament 3 | The Create, Edit, View and Delete buttons Filament 2 added by itself, declared: without them they vanish without an error |
| Filament 3 | In the app's own code: route names with the panel's id, the panel's texts and widgets, `notify()`, page addresses; the views published from Filament 2 that nothing uses any more, or that would break the new components, are removed; those the app had customized are listed |
| Filament 3 | Its scripts and styles on the app's own pages that use its forms, tables or notifications (`@filamentStyles`, `@filamentScripts`), without the Filament 2 files the assets imported; `filament:upgrade` after every `composer install` |
| Filament 3, 4, 5 | The changes of Filament's own upgrade script (`filament/upgrade`, pinned versions, run from your cache: nothing is added to the app), on the files that use Filament; the defaults it changed are listed to review |
| Any step | Properties an app class declares again get the type its library parent now has (Filament 4's `$navigationIcon`): PHP demands the same one |
| Jetstream 2+ | `navigation-dropdown` → `navigation-menu`; the auth pages it now names, copied from its own stubs |
| Cashier 13, 15 | The migration their guides give for the renamed columns (`stripe_plan` → `stripe_price`, `name` → `type`), only where the old columns are still there |
| Laravel 12 (Carbon 3) | `formatLocalized('%d %B')` → `translatedFormat('d F')` (`format()` where the app never calls `setlocale()`) |
| Laravel 11 | `AuthenticationException::redirectTo()` gets the request, in handlers that copied Laravel 10's `unauthenticated()` |
| Laravel 13 | Of the disks served at the same address, only the one Laravel 12 served keeps `'serve' => true` |
| Laravel 13 | `static::observe()` in a model's `boot()` → `static::whenBooted()`: Laravel 13 refuses a model created while its class boots |
| Laravel 13 | Guests still go to the login page in apps with the older `bootstrap/app.php` (Laravel 13 answers an empty 401) |
| Passport 13 | Middleware that calls `header()` or `cookie()` on the response (hand-written CORS) works on Passport's answers too, tokens included |
| Passport 13 | The user model implements `OAuthenticatable`; the authorization page (the app's, or Passport 12's copied into the app) is named with `Passport::authorizationView()` |
| Passport 13 | Scope middleware renamed (`CheckScopes` → `CheckToken`); `passport:hash` is listed when client secrets are stored in plain text; encryption keys readable by others (as Passport up to 11 created them) make every API call fail: fixed in the copy, and the command for the servers is listed |
| Laravel 11 (Passport 12) | `Passport::ignoreMigrations()` removed; an app that ran Passport's migrations from `vendor/` gets them copied under the same names |
| Laravel 10 | `DB::statement(DB::raw(…))`, `$db->select($db->raw(…))` and other connection calls get the SQL string (expressions no longer cast to strings); the query builder's `select(DB::raw(…))` is left alone |
| Any step | `--fork-unmaintained`: a package with no release for the new major (only its Laravel constraint is old) becomes a local `path` fork in `packages/`, its `illuminate/*` constraint widened, verified by tests and baseline. Packages from the app's own `path`/`package` repositories are not judged on Packagist |
| Baseline | Rate-limited pages (429) are asked again after `Retry-After`; `laravel-debugbar` data is ignored |
| Laravel 9 | `facade/ignition` → `spatie/laravel-ignition` |
| Any step | Overrides of library methods get the native return type the library now declares (Symfony 6 under Laravel 9, Laravel 10's contracts): without it the class no longer loads |
| Laravel 9 | Flysystem 3: `getMimetype()`, `getTimestamp()`, `getSize()` on a Storage disk → `mimeType()`, `lastModified()`, `size()` (in Laravel 8 these only called the old methods); `getDriver()->getAdapter()` → `getAdapter()`; `League\Flysystem\Util::normalizePath()` → `WhitespacePathNormalizer` (the same code) |
| Laravel 10 | Translation loaders extending `FileLoader`: `loadPath($x)` → `loadPaths([$x])`, `$this->path` → `$this->paths` (same files, same result) |
| Any step | `barryvdh/laravel-dompdf` 2: `Barryvdh\DomPDF\Facade` → `Facade\Pdf`, the same facade; tests on `symfony/dom-crawler` 6+: selectors like `[checked=checked]` → `[checked]` (the HTML5 parser gives bare boolean attributes an empty value) |
| Any step | Overrides of library methods get the parameters the library added (`createTestResponse($response, $request)` in Laravel 11, `validated($key, $default)` and `touch($attribute)` in 9, `Enumerable::dump(...$args)` in 11), as optional parameters their code ignores: the class loads again and behaves as before |
| Any step | A direct requirement whose smaller compatible major does not resolve (a conflict with the new major, or only releases blocked for vulnerabilities) moves to its newest compatible major (`barryvdh/laravel-dompdf` 2 → 3, `doctrine/dbal` 2 → 4) |
| PHP steps | `config.platform.php` is the newest patch of the minor; `roave/security-advisories`, which refuses every PHP patch with known vulnerabilities, is removed for the upgrade (Composer blocks vulnerable releases itself) and listed to require again |
| Any step | Renamed or abandoned packages replaced by their successor: `nunomaduro/larastan` → `larastan/larastan`, `fzaninotto/faker` → `fakerphp/faker` (`data/replacements.json`) |
| Laravel 11 | Duplicate route names: the name keeps pointing to the route it resolves to today (Laravel 11 resolves them the other way round) |
| Laravel 9, 11, 13 | Methods Laravel added to its contracts (`data/contract-methods.json`) are added to the app's own implementations, with the installed signature: an empty `rehashPasswordIfRequired()` for its user providers (no rehash, as before), the password column for `getAuthPasswordName()`, an exception where nothing could call the method before |
| Laravel 9 | The `password` validation rule → `current_password`; Vue events like `@selected="…"` escaped as `@@selected` from the new Blade directives; Postgres `schema` → `search_path` |
| Laravel 10 | A `'path.public'` binding → `usePublicPath()` (same folder); `$table->ulid()` → `ulid('uuid')` (its old column name); `Redirect::home()` → `route('home')` |
| Laravel 11 | `unsignedDecimal/Double/Float()` → `decimal/double/float()->unsigned()`; `spatie/once` removed (Laravel has `once()`) |
| Laravel 12 | `HasUuids` → `HasVersion4Uuids as HasUuids`: new records keep ordered UUIDv4 keys |
| Laravel 13 / PHP 8.5 | `array_first()`/`array_last()` helpers → `Arr::first()`/`Arr::last()` (the native functions take no callback); `pagination::default` → `bootstrap-3`, published copies kept |
| Laravel 11 (Carbon 3) | `diffIn*()` returns signed floats: wrapped to keep Carbon 2 results |
| Laravel 11–13 | Framework strings reworded by a major ("Reset Password Notification" → "Reset your password" in 13) keep the app's translation; new strings to translate are listed (`data/translation-keys.json`) |
| PHPUnit 12 | Doc-comment annotations (`@test`, `@dataProvider`, `@depends`, `@group`) → attributes, without duplicating the ones already there |
| Laravel Excel 4 | Return types of the export concerns |
| PHP 8.5 | `PDO::MYSQL_ATTR_*` → `Pdo\Mysql::ATTR_*`, valid on older PHP too |
| Livewire 2 → 3 | For what the rules leave: a check that no removed API is left, and with `--agent` the migration instructions to your agent (`data/migrations.json`) |
| Any step | Abandoned packages whose authors name a successor on Packagist are replaced by it, when it has the same namespaces or the app's code does not use the package; otherwise the package stays at a release for the new Laravel, or it is a decision (Akaunting: 10 packages, `dingo/api` → `api-ecosystem-for-laravel/dingo-api`…); listed for review |
| Any step | A package the app uses without requiring it, because another package brought it (Laravel Excel through Yajra's buttons), is required by the app itself when an update would take it away; listed for review |
| Any step | The service provider of a package that left goes from `config/app.php` and `bootstrap/providers.php`: with it, nothing starts |
| Any step | Extensions that come with PHP and are tied to the old one (`ext-curl: ^7.4`) accept any version: they follow PHP |
| Any step | Composer plugins the lock already uses are allowed in `config.allow-plugins` (Composer 2.2+ blocks them), as their own commit |
| Before a PHP step | `laravel/framework` moves to the newest release of its major: early releases do not run newer PHP (Laravel 8.25 on PHP 8.1) |
| Laravel 8 apps | Laravel 9, 10 and 11 have no release free of known vulnerabilities: crossed in one step (8 → 12), with the PHP upgrade in the same deploy when no PHP runs both ends |
| PHPUnit | A dev package that only runs an older PHPUnit the framework accepts keeps that PHPUnit instead of the skeleton's |
| Every step | Packages moved to the smallest compatible major, dev tools aligned with the target skeleton, PHP raised only when needed, locks valid on both PHP versions of a step |

**Every item of the official Laravel 9–13 upgrade guides** (149) is listed in `data/upgrade-guides.json` with who covers it: a Gradus rule, rector-laravel, Composer, your agent, or a review check. What no rule can change safely (a behavior that changed) is looked for in the app's code after each step and listed under "Review before merging", never blocking. `bin/sync-upgrade-guides` compares the list with the guides; the weekly data-sync job opens an issue when a guide adds an item or a new major appears. The page: [Laravel upgrade guides](https://getgradus.dev/docs/reference/upgrade-guides/).

The rules written in code are described one by one in `data/code-rules.json` (a test fails when one is missing), and the site's [Rules and data](https://getgradus.dev/docs/reference/rules/) page is generated from it.

**Propose a rule.** Every rule was found on a real app, and yours find them too. When your agent fixes something every app on those versions would need, it writes a short proposal, in general terms and without your code; Gradus keeps it in the copy and says so at the end of the upgrade. `gradus propose-rule <copy>` shows each one with what looks private in it (addresses, hosts, tokens, your namespaces, paths), lets you edit it, and sends it as a public GitHub issue only when you say yes (with the GitHub CLI, or the issue form in your browser, filled in). `--new` writes one by hand. Once reviewed, a rule ships to everyone with the next release. Details: [Propose a rule](https://getgradus.dev/docs/guides/contributing-rules/).

## How the plan is built

One Laravel major at a time. PHP is raised only when the next major requires it, to the highest version both majors support, so every intermediate state is a supported combination. At the end PHP goes to the newest version the target supports. Release data lives in `data/versions.json` and is refreshed with `data:sync`.

Intermediate majors that no longer have any release free of known vulnerabilities (checked against Packagist's security advisories) are crossed in the same step as the next major, e.g. `Laravel 10 → 12 (via 11)`: Composer refuses to install them, and they would never be deployed anyway. Code changes are still applied one major at a time, one commit each, so a regression can be traced to its major. On a large app where you want to verify every major on its own, pass `--allow-insecure-intermediate`: the plan keeps each major as a step and tells you which ones need `composer update --no-security-blocking`. Do that only in a sandbox copy, and never deploy an intermediate state.

By default PHP ends on the newest version the target Laravel supports. `--target-php=8.4` ends on another one instead, as long as the target supports it and it still receives security fixes: useful when hosting only offers some versions, or when a package (e.g. PhpSpreadsheet 1.x) is not ready for the newest PHP yet. PHP steps along the way never go past the chosen version.

Package checks use each package's Packagist metadata: its `illuminate/*` and PHP constraints, its conflicts, and the dependencies it shares with the target `laravel/framework` release (e.g. `symfony/console`). Clashes that only appear when resolving the whole tree are caught later by a Composer dry run.

## Client report and estimate

`-f pdf` (or `-f html`) writes a report for non-technical readers: urgency in plain words, why it matters, the proposed steps and, only when asked for, the effort estimate: `--estimate` adds a range of hours per phase, `--rate` also the amounts (it turns the estimate on by itself, as does `--estimate-config`). Off by default, since a report is often shown before a quote is agreed; in `-f json`, `estimate` is `null` without it. Vulnerability counts in the summary only include packages that are deployed (dev-only tools are listed separately in the appendix). The effort coefficients live in `data/estimate.json`; tune a copy to your team's history and pass it with `--estimate-config`. The estimate is a starting point for a quote, to be reviewed by a person.

## Behavioral baseline

`baseline:record` lists routes with `artisan route:list` (this boots the app, so run it on the working copy), requests every GET route that is safe to call, and stores normalized responses in `<path>/.gradus/baseline` (add it to `.gitignore`). CSRF tokens, nonces and asset hashes are stripped so that identical behavior compares as identical. Logout, delete and debug routes are skipped by default; routes with required parameters need `--param=name=value` (`init` finds the values by itself, for each Filament resource's `{record}` too). The login page is recorded a second time as a guest, `/login?gradus-guest`. What most pages showed before and none shows after (a logo, a link, a text) is listed at the end of `upgrade`. Pages that answer on one domain only (`Route::domain()`, a Filament panel with `domain()`) are asked for by that name, from the copy's own server. In an app that shows nothing until a company or team is chosen, give the session that choice: `--session=company_id=1`. To cover pages behind login, sign in with a **test user** on a local or staging database: `--login-url=/login --login-user=test@example.com`. Gradus finds the form with a password field (custom login pages work too), submits it with its CSRF token and keeps the session. The password is asked in a hidden prompt or read from `$GRADUS_LOGIN_PASSWORD`, and is never written to disk; `baseline:compare` signs in again the same way. With a user of yours (`--login-user`), captchas and two-factor authentication are not supported; with Gradus's test user they are (below).

**Test user created by Gradus** (`--create-test-user`): Gradus copies an existing active user with the most permissions (Spatie roles, admin flags or levels; or the one given with `--test-user-like=<id>`), so the copy inherits whatever columns, flags and roles the app relies on. It gets a standard identity, `gradus@sandbox.invalid` / username `gradus` (`gradus-test-user@` the domain when the app's `canAccessPanel()` lets in only emails of one), a **random** password (never a fixed one: a published default password would be an open admin login wherever a test user survived), no personal data and no two-factor secret. Candidates are tried until signing in actually works. The password is stored in `.gradus/test-user.json` (mode 0600; the folder is added to `.git/info/exclude`), so `baseline:compare` and `upgrade` sign in without asking. The user and every row pointing to it are removed when `upgrade` completes, kept when it stops (to verify again), and removable any time with `test-user:remove`. It refuses to run when `APP_ENV=production`. When the login form cannot be passed by a program (a captcha, a second factor, a Livewire form), the app signs the test user in itself, on the copy only (with `--create-test-user` or `--sign-in-as`). `--sign-in-as=<id, email or username>` uses a user who exists instead, for apps where each person sees only their own data; its email and password are given back at the end.

The baseline is only as good as the data behind it: if many routes already fail when recording, the local database probably does not match the app (tables created outside migrations, MySQL-only SQL on SQLite). Use a copy of the development database. Pending migrations in that copy are another common cause: run them on the copy before recording.

When fewer than half of the recorded pages showed their content (the others redirected, were not found or failed), `doctor` warns that the baseline proves little and why, and `upgrade` says at the end that the result is barely verified if the app's tests did not run either.

**With real data, the copy can reach real people.** Recording visits every safe GET page, and old apps sometimes send mail or call APIs from GET routes. Before recording, point the copy's mail settings to nowhere (e.g. `MAIL_MAILER=log`, and `MAIL_HOST=sandbox.invalid` if the app uses PHPMailer or SMTP directly) and disable outgoing integrations.

Spreadsheet exports (`.xlsx`) are recorded as their cell values, sheet by sheet, so an export that returns different data after a step is reported; other files (PDFs, images) are only checked for their type, because they embed their creation time.

Pages that print today's date (headings, date pickers, `min` dates) or day counters ("since 402 days") do not make an older baseline fail: the recording day and today are treated as the same day, and counters followed by a word for days may grow by the days elapsed. Any other difference still counts.

`upgrade` creates Gradus's test user again when the baseline signs in with it and it was removed after the last run.

`baseline:compare` re-requests the same paths and reports removed routes, lost middleware, new server errors and status changes as errors, and changed bodies or redirects as changes to review, with a line diff.

### What the baseline compares

By default (`--baseline=full`) every recorded page must show what it showed before: status code, redirect and content, with what changes on its own left out (CSRF tokens, clocks, relative times, dates derived from today, pages that differ between two reads). That is what finds the silent breakage tests miss: a number Carbon 3 now computes differently, a mail text Laravel reworded, JSON escaped another way.

Before the first step, the baseline is recorded again on the current version: the same pages, as the same test user, a minute before anything changes. A baseline recorded days earlier differs today wherever the date or the data moved (this week's agenda, a list the query does not sort), without any change to the code; this one cannot. The earlier recording is kept in `<baseline dir>-recorded`; `--recorded-baseline` compares with it instead. `--resume` keeps the baseline of the run it continues.

`--baseline=status` compares status codes, redirects and errors only. Less noise for apps full of content that moves on its own, but those silent changes go unseen: use it when the full comparison cannot be made stable.

## Regression suite (developers)

Unit tests run in CI on PHP 8.3–8.5 (`.github/workflows/tests.yml`). Real apps catch what unit tests do not, but they are private, so they run locally: `bin/regression <config.json> [app ...] [--parallel] [--with-agent]` upgrades each sandbox copy from scratch, on branch `gradus/regression`, and checks that it finishes, or stops at the step it is expected to stop at. The config lives next to the copies, outside the repository; its format is described at the top of `bin/regression`. Each copy needs a recorded baseline and no git remote (sandbox copies only); it goes back to its own branch afterwards, and the test user created for the run is removed. `--with-agent` also lets your coding agent fix what the rules cannot (it spends your agent plan).

Public apps run in CI too, from scratch on a fresh Ubuntu, every week (`.github/workflows/public-apps.yml`): each app of `tests/e2e/public-apps.json` (an old public release, from its Laravel 8 days) is set up as a developer would have it, then Gradus is installed with `install.sh` and runs `init`, `php:install`, `doctor` and `upgrade` without an agent. It passes when the upgrade stops where the spec expects and the project was only read. `tests/e2e/public-app.php <app>` runs the same in a container; it refuses to run elsewhere, since it installs packages and creates databases.

## Known limits

Gradus 0.1 is a public preview. In short:
- it upgrades from Laravel 8 on (an older app has to reach 8 first);
- it upgrades the PHP side only, not npm, Mix or Vite;
- the baseline compares GET pages, while forms, jobs and mails are checked by your tests;
- `init --copy-database` copies MySQL, MariaDB and SQLite databases;
- Windows native is in preview (WSL 2 recommended);
- code that uses Doctrine DBAL's own objects (Laravel 11) and what the rules cannot tell in Livewire 2 → 3 need your agent or you;
- unused packages, broken routes and database settings come in 0.2.0, dead code in 0.3.0 (see the roadmap).

The full list: [Known limits](https://getgradus.dev/docs/start/known-limits/). Every public app we tried, also where Gradus stopped: [Tested apps](https://getgradus.dev/docs/reference/tested-apps/).

## Roadmap

1. ~~Audit, upgrade plan, package compatibility, vulnerabilities~~
2. ~~Client PDF report with effort estimate~~
3. ~~Behavioral baseline: record HTTP responses before upgrading, compare after each step~~
4. ~~Upgrade steps: Composer resolution, own AST rules, verification after every step~~ (more rules: ongoing)
5. ~~Agent loop for what rules cannot fix, bounded retries, stop and report when stuck; resume after a stop~~
6. ~~Single-file release (`.phar`) and install guide; `doctor` command that checks a copy is ready~~
7. ~~Projects without git (`init --without-git`, `export`)~~
8. ~~Rules from the community: the agent writes rule proposals, `propose-rule` sends them after you read them; rules documented from `data/code-rules.json`~~
   ~~Every item of the Laravel 9–13 upgrade guides mapped to who covers it (`data/upgrade-guides.json`), 10 new rules from them, review checks; a weekly job reports new guide items~~
9. ~~Unit tests in CI; local regression suite on real sandbox apps; Rector at locked versions, tested in CI; Dependabot; weekly release-data sync~~; public apps upgraded in CI every week (BookStack, Koel; Monica and Akaunting in the local suite)
10. **0.1.0, public preview**: Windows native in preview (WSL 2 recommended), tested in CI on `windows-latest`
11. **0.2.0, a smaller and safer app**:
    - **Broken routes**: routes pointing to controllers or methods that no longer exist, listed (never removed: they may be a feature to fix).
    - **Unused packages**, found conservatively. A package that works through its auto-discovered provider, or is chosen by a config string (`predis`, the S3 adapter, mail drivers), is never called unused. `upgrade --remove-unused-packages` removes them before the first step, one verified commit each, so fewer packages need moving, forking or a decision.
    - **Database settings**, report only:
      - in the app's config, which sets the session's `sql_mode` itself: `strict` off, modes that turn protections off, `utf8` instead of `utf8mb4`, MyISAM, SSL without certificate checks;
      - in the server's variables, from a read-only query you run on production yourself (Gradus never connects to it): removed flags that block a MySQL upgrade (`NO_AUTO_CREATE_USER`, query cache), `mysql_native_password`, `local_infile`, a server version out of support or below what the target Laravel needs.
12. **0.3.0**:
    - **Probably dead code**, by static analysis plus coverage from the tests and the baseline, with how sure Gradus is; removed item by item only where you choose.
    - **Strict mode tried on the copy**, verified with tests and baseline: it can be switched on safely, or these pages break and why.
13. MCP server so any agent can drive Gradus (read and verify tools; changes still go through the upgrade runner)
14. Audit: `env()` outside config, database dumps and debug routes in the code (pending migrations, lock not committed and a copy behind its remote are checked by `doctor`)

## Contributing and security

Rule proposals, bug reports, documentation and code are welcome: see [CONTRIBUTING.md](CONTRIBUTING.md). Pull requests are accepted under the [Contributor License Agreement](CLA.md). Report a vulnerability privately, never in a public issue: [SECURITY.md](SECURITY.md) (GitHub's private reporting, or security@getgradus.dev). Changes by version: [CHANGELOG.md](CHANGELOG.md).

## License

[Functional Source License 1.1, Apache 2.0 Future License](LICENSE.md) (FSL-1.1-ALv2). Free for any use, including commercial use and paid upgrade work for your clients, except offering a competing product or service. Each version becomes Apache 2.0 two years after release. A paid Enterprise edition is planned, and later versions may need a paid licence for companies; versions already released stay free.
