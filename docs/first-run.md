# Your first upgrade

A first run on one of your apps, from nothing to a branch you can review. Plan an hour or two for a typical app; most of it is Gradus working on its own.

## What you need

| | Why | |
|---|---|---|
| **PHP 8.3+** | runs Gradus | required |
| **Each PHP version the upgrade goes through** (e.g. 8.1 → 8.3 → 8.5) | every step runs, and is verified, on its own PHP | required: `audit` shows the plan |
| **The PHP extensions the app needs, on each of them** (redis, gd, intl, imagick…) | without one, the app does not boot on that PHP | required |
| **git** | one commit per change (the project itself need not be in git: [see below](#a-project-without-git)). Composer is not needed: Gradus runs its own, at the version it was tested with | required |
| **The app's database server, locally** (MySQL/MariaDB, PostgreSQL, or SQLite) | the copy runs on its own copy of the database | required |
| `mysqldump` and `mysql` | `init --copy-database` on MySQL/MariaDB | for the database copy |
| Redis, if the app uses it | the app connects to it (the copy uses its own Redis databases) | if the app uses it |
| A coding agent CLI, signed in (Claude Code, Codex, Gemini CLI, OpenCode) | code fixes the rules cannot make | optional, recommended |
| Node/npm | rebuild front-end assets after the upgrade | optional |

**Not needed: Valet, Herd, Docker or a web server.** To record the baseline and check it after every step, Gradus serves the copy itself with PHP's built-in server (`php -S` on a free local port, with the step's PHP), one process at a time, stopped when the check ends. Tests run with `vendor/bin/phpunit`, on the step's PHP too. You only need Valet or similar to open the copy in a browser yourself.

Install Gradus with `curl -fsSL https://github.com/gradusphp/gradus/releases/latest/download/install.sh | sh` (Windows: `irm https://github.com/gradusphp/gradus/releases/latest/download/install.ps1 | iex`); update it later with `gradus self-update` (`--rollback` goes back). Missing PHP versions and extensions: `gradus php:install --for=~/code/myapp-upgrade` installs them with your package manager after showing the commands and asking (`init` and `doctor` offer it too); the commands for doing it by hand are in the documentation's Requirements page. Gradus finds Homebrew, Herd, Valet, Debian/Ubuntu and Remi binaries; elsewhere pass `--php-binary=8.3=/path/to/php`.

**Checking it all.** `init` checks git, Composer and the database tools before it starts. At the end it runs `doctor`, which checks, for **every PHP in the plan**: that the binary exists and has the extensions the app needs (those its packages require in `composer.lock`, the database driver, phpredis when Redis serves the cache, sessions or queues), plus Composer, the copy's `.env`, the database connection, the tests and the baseline. Run it again any time:

```bash
gradus doctor ~/code/myapp-upgrade --php=8.1
```

On a working copy with migrations not run yet, `doctor` offers to run them on the copy's database (`--migrate` without asking); `upgrade` then records the baseline again before changing anything.

## 1. Make the working copy

```bash
gradus init ~/code/myapp --copy-database --php=8.1
```

**`--php` is the PHP version that runs in production today** (`php -v` on the server: `8.1` for 8.1.27), not the one to reach: Gradus picks the target (`--target-php` to stop earlier). Optional but recommended: without it Gradus assumes the lowest version `composer.json` allows. Use the same value with `audit` and `upgrade`. From inside the project's folder the path can be left out (`cd ~/code/myapp && gradus init --copy-database --php=8.1`); the copy is still made next to it, in `~/code/myapp-upgrade`, and the next commands run on the copy (`init` ends with `cd` to it). Run from the project by mistake, they work on its copy and say so; `upgrade` refuses a folder that is not a copy made by `init`. `init` only **reads** `~/code/myapp`, and does this:

| Step | What happens |
|---|---|
| Copy | `git clone` into `~/code/myapp-upgrade` (`--into` to choose), on the branch the project is on. Pushing from the copy is disabled. `.env`, `sftp-config.json` and untracked files are **not** copied; `composer.lock` and the built front-end assets (`public/build`, `public/mix-manifest.json`) are, and so is the small file a web installer leaves (`storage/installed`, `storage/install.lock`), without which every page would redirect to the installer. A `vendor/` kept in git is taken out of git in the copy, in a commit of its own: after the merge, servers must run `composer install`. The same goes for Laravel's compiled caches (`bootstrap/cache`): servers that used them run `php artisan optimize`. A project without git: [its files are copied](#a-project-without-git).|
| `.env` | Written for the copy: its own database, `MAIL_MAILER=log`, `QUEUE_CONNECTION=sync`, Redis databases 14/15 with their own prefix, `APP_URL` on a local port. Keys, secrets and tokens of external services (Stripe, AWS, Pusher, Sentry…) are **blank**, so the copy cannot charge, send or sync anything. `JWT_SECRET` gets a new value of its own. `APP_KEY` is kept: encrypted data must still read. Plain numbers such as `PASSWORD_CONFIRM_TIMEOUT` are settings, not secrets, and are kept too. Values are never printed. |
| Passport keys | Apps with Laravel Passport get a new pair in `storage/oauth-*.key`, for the copy only and never committed. The project's private key is not copied, so access tokens it issued do not work in the copy. |
| Database | With `--copy-database`, the project's database is dumped and loaded into `<database>_upgrade` (`--db-database` to name it). The project's database is only read; an existing database is never overwritten. Without the option, pass `--db-database=<an existing copy>`: the copy never uses the project's own database. |
| Dependencies | `composer install` from the project's lock, with the PHP you gave (offered for installation first if it is missing). |
| Migrations | Migrations not run yet on the copied database: `init` offers to run them on the copy's database (`--migrate` without asking), so the pages that need those tables do not fail in the baseline. The project's database is not touched. |
| Baseline | The pages the app answers today, recorded to compare after every step. `init` finds the login page (`/login`, or `--login-url`), creates a **test user** (`gradus@sandbox.invalid`) as a copy of a privileged user of the copied database, with a random password kept in `.gradus/test-user.json`, and signs in with it. When only the app's code suggests which page is the login page and nobody can sign in there, the pages open to everybody are recorded, and `init` says so. Route parameters (`/contacts/{contact}`) take the first row of their table; pages it cannot fill are skipped. In an app where each person sees only their own data, add `--sign-in-as=<id, email or username>`: Gradus signs in as that user, on the copy only. |
| Checks | `doctor` runs: git, lock, PHP binaries, `.env`, database, tests, baseline. Fix what it marks ✗ before upgrading. |

If a step fails, `init` says why and keeps what it did; fix the cause and run it again into a new folder.

## 2. Look at the plan

```bash
gradus audit ~/code/myapp-upgrade --php=8.1
```

Read-only. It shows the steps (Laravel majors without secure releases are merged into the next one; PHP moves where the framework allows), the packages that block, known vulnerabilities, and the **decisions** it can already see (a package with no release for the target, for example). You can answer those now: the audit prints the `--decide` options.

## 3. Upgrade

```bash
gradus upgrade ~/code/myapp-upgrade --php=8.1 --agent=claude
```

`init` leaves the copy on the project's branch, with no new commits. `upgrade` makes a new branch, `gradus/laravel-<target>` (`<target>` is the Laravel major you reach, by default the latest; `--branch` to name it): **one branch for the whole run**, with the majors on the way as steps on it. One commit per change. For each step:

1. **Dependencies.** Composer, with packages moved to the major that supports the target, abandoned ones replaced by their successor, and packages that block a secure lock handled.
2. **Rules.** Deterministic code changes, each its own commit: Carbon 3, PHPUnit attributes, removed Laravel APIs, PHP deprecations with Rector, and more (the README lists them).
3. **Verification.** The tests, compared by name with the run before the upgrade, and the baseline, compared page by page.
4. **The agent**, only when something broke: one cause at a time, with the packages' own upgrade notes. An attempt that leaves fewer problems is committed; one that does not is taken back.

`--agent` is optional but recommended: most real apps have something specific no rule can know. Without it, the run stops where code needs changes and says what; you fix it and `--resume`.

While it works, a line at the bottom of the terminal says what runs, how long it has run and, when known, how far it is (tests, Composer, pages, packages). `-v` lists every program Gradus runs; `-vv` shows their output too (never the test user's password).

### When it pauses for a decision

Some choices are yours: a package with no release for the new Laravel (fork it locally, replace it, or remove it), a secure release that needs a newer PHP, a feature the agent cannot keep identical. Gradus explains what it found, lists the options with what each changes, and recommends one:

```bash
gradus upgrade ~/code/myapp-upgrade --resume --decide=intervention-image=upgrade
```

In a terminal it asks right there instead.

### When it stops

It says why, and every commit made so far stays on the branch. The common causes:

- **The agent ran out of attempts or of your plan's usage**: the progress is committed; `upgrade --resume` when it is available again.
- **Something Gradus cannot fix**: fix it by hand in the copy (committed or not), then `--resume`; your changes are verified as the fix.
- **A missing PHP binary or extension**: install it, `--resume`.

## 4. Review and bring it into your project

At the end, the summary lists the commits, then what to review before merging (in yellow): decisions you made, packages forked, agent commits, changes proposed but not applied, page differences (`.gradus/review/`), new migrations to run in production. Then **Good to know**: what Gradus did on its own and what to keep in mind later (deprecations left for the next PHP, when to raise `config.platform.php`), nothing that failed. Last, three steps: try it, keep it, clean up.

If your agent fixed something every app on those versions would need, it also wrote a **rule proposal** for Gradus, kept in the copy: `gradus propose-rule ~/code/myapp-upgrade` shows it with what looks private in it, and sends it as a GitHub issue only if you say yes. Once reviewed, it ships to everyone. See [Propose a rule](https://getgradus.dev/docs/guides/contributing-rules/).

**Until its branch is in your project, the upgrade exists only in the copy.** The copy is a clone of the project, so git moves the branch across, without copying files. From the project:

```bash
cd ~/code/myapp
git fetch ~/code/myapp-upgrade gradus/laravel-12:gradus/laravel-12   # adds the branch; your files and main are not touched
git log --oneline main..gradus/laravel-12                              # read it commit by commit, like a colleague's pull request
git merge gradus/laravel-12                                            # or push it and open a pull request
```

Write the branch name twice (`name:name`): without it git only keeps the commits until its next clean-up, and `cleanup` does not count them as saved. Then deploy the code, run the new migrations the summary lists (`php artisan migrate`), clear the compiled pages (`php artisan view:clear`: Blade does not notice that a package changed), and switch the servers' PHP with that deploy, as the summary says.

## 5. Clean up

```bash
gradus cleanup   # in the copy, or in the project: it finds the copy
```

It removes the copy's folder, the database `init` created for it (never the project's own, nor one you passed with `--db-database`; `--keep-database` keeps it) and the copy's entry in `~/.config/gradus/copies.json`. It lists all of it and asks first.

**It refuses** while the copy holds work the project does not have: a branch whose last commit is on no branch or tag of the project, changes not committed, a stash. It then prints the `git fetch` to run (for a project without git, `gradus export`) and removes nothing. To give up on an upgrade on purpose, `gradus cleanup --discard-upgrade` asks you to type the folder's name. With `-n` it never removes anything.

## A project without git

Old apps often were never put in git. **Putting the project in git first is the better way**: a minute's work, and from then on you have history, a branch to merge, and safe deploys. Check that `.gitignore` keeps out `.env`, database dumps and backups, then:

```bash
cd ~/code/myapp
git init && git add -A && git commit -m "Before the upgrade"
```

**Or let Gradus copy the files.** `init` says the project has no git, explains the above, and asks whether to copy the files and start git in the copy only (`--without-git` says yes in scripts):

```bash
gradus init ~/code/myapp --copy-database --php=7.4 --without-git
```

The project stays as it is. Left out of the copy, and listed after it: `vendor` and `node_modules`, `.env` files (templates like `.env.example` are kept), database dumps and SQLite files, archives and backups, keys and certificates, `storage/` (uploads, logs, caches: the folders are made again), editor and deployment settings (`.idea`, `.vscode`, `sftp-config.json`, `auth.json`), symbolic links and files over 50 MB. The full list is in the copy's `.gradus/left-out.txt`. From there everything works as with a cloned project: one commit per change, `--resume`, the same checks.

**At the end, export the upgrade** instead of fetching the branch:

```bash
gradus export   # in the copy, or in the project: it finds the copy
```

It writes the upgrade branch's files into `~/code/myapp-upgraded` (`--to` to choose; it never overwrites), without `vendor/` or `.env`, and next to it `myapp-upgraded.diff` (the full diff from the project as it was) and `myapp-upgraded.md`: the commits, and the files added, changed, renamed and **deleted**. Copying a folder over the server's does not delete anything, so remove those files there too, then run `composer install --no-dev` and the new migrations. `cleanup` then takes the export as kept; a commit made after it is not, until you export again. `export` also works on a copy of a project with git, for a deploy by upload.

## Trying the upgraded copy in a browser

Gradus serves the copy only while it records or verifies, on the address in its `APP_URL` (`http://127.0.0.1:<port>`, printed by `init`), then stops it: at other times that address does not answer. `init` and `upgrade` end with how to open the copy.

**Best: the way you run the app every day** (Valet, Herd, Docker…). The copy is a normal Laravel app in `~/code/myapp-upgrade`, e.g. `valet link myapp-upgrade && valet isolate php@8.5`. Set `APP_URL` in its `.env` for that address, together with any other host setting your app reads (a custom `APP_DOMAIN`, a session domain), and **put them back before running Gradus again**: the baseline was recorded with them, and links and redirects to another address would show up as differences.

**Or with PHP's own server**, on the address Gradus uses, with the PHP the copy is on now; stop it before `upgrade`, `baseline:compare` or `verify`, which serve the copy themselves:

```bash
cd ~/code/myapp-upgrade
php artisan serve --port=60330   # the port in the copy's APP_URL
```

**Differences that are not the upgrade's.** On any address: the outside service keys `init` blanked (maps, payments, push… listed by `init`) and mail going to the log. To try those pages, put a **test** key in the copy's `.env`, never one that charges or sends for real. On `127.0.0.1` also: http instead of https (services and browser features that require https are blocked), and settings of the app that are not standard Laravel, such as a domain read from a variable other than `APP_URL`. Gradus does not change those: check them before blaming the upgrade.

Built front-end assets are the project's; rebuild them (`npm run build`) if the upgrade moved front-end packages.
